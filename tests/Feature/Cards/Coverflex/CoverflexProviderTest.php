<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Coverflex\CoverflexAuthService;
use App\Cards\Providers\Coverflex\CoverflexMovementService;
use App\Cards\Providers\Coverflex\CoverflexProvider;
use App\Cards\Session;
use App\Cards\State\FileStateStore;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.coverflex.base_url', 'https://menhir-api.coverflex.com/api');

    $this->parent = sys_get_temp_dir().'/extrato-coverflex-'.bin2hex(random_bytes(6));
    $this->stateDir = $this->parent.'/state';
    $this->state = new FileStateStore($this->stateDir);
    $this->credentials = new Credentials('user@example.com', 'secret');
    $this->coverflex = fn (?StateStore $state = null): Provider => app(ProviderRegistry::class)->make('coverflex', $state ?? $this->state);

    $this->session = new Session('coverflex', ['token' => 'jwt-session']);
    $this->meal = new Account('pocket-meal', 'Meal');
    $this->range = new DateRange(CarbonImmutable::parse('2026-07-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-08-31', 'Europe/Lisbon'));

    /**
     * Serves the list as Coverflex's movements answer and returns what the
     * provider makes of it for the meal pocket.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<Movement>
     */
    $this->movementsOf = function (array $list): array {
        Http::fake(['https://menhir-api.coverflex.com/api/employee/movements*' => Http::response(['movements' => ['list' => $list]], 200)]);

        return ($this->coverflex)()->movements($this->session, $this->meal, $this->range)->movements;
    };
});

afterEach(function () {
    File::deleteDirectory($this->parent);
});

/**
 * One movement as Coverflex lists it: a confirmed meal-pocket debit of 8.50.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function coverflexMovement(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 'f0b1c7de-0000-4000-8000-000000000001',
        'executed_at' => '2026-07-31T23:30:00.000000Z',
        'status' => 'confirmed',
        'pocket_id' => 'pocket-meal',
        'amount' => ['amount' => 850, 'currency' => 'EUR'],
        'is_debit' => true,
        'merchant_name' => 'Cantina Sintética',
        'description' => 'Card payment',
        'subcategory' => 'meal',
    ], $overrides);
}

/**
 * The bodies of the login requests sent so far, in order.
 *
 * @return list<array<array-key, mixed>>
 */
function coverflexLoginsSent(): array
{
    return Http::recorded(fn (Request $request): bool => $request->url() === 'https://menhir-api.coverflex.com/api/employee/sessions')
        ->map(fn (array $pair): array => $pair[0]->data())
        ->values()
        ->all();
}

it('asks for a code until the device is remembered and has no known history limit', function () {
    expect(($this->coverflex)()->info())->toEqual(new ProviderInfo('coverflex', 'Coverflex', CodePolicy::UntilDeviceRemembered, null));
});

it('is registered right after unibanco', function () {
    expect(array_slice(app(ProviderRegistry::class)->names(), 0, 3))->toBe(['demo', 'unibanco', 'coverflex']);
});

it('logs in without a code when the device is remembered', function () {
    $this->state->put('coverflex.user_agent_token', 'device-token-1');

    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
    ]);

    $session = ($this->coverflex)()->login($this->credentials);

    expect($session)->toEqual(new Session('coverflex', ['token' => 'jwt-login']));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://menhir-api.coverflex.com/api/employee/sessions'
        && $request->data() === ['email' => 'user@example.com', 'password' => 'secret', 'user_agent_token' => 'device-token-1']);
});

it('asks for a code when no device is remembered', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['otp_channel' => 'sms'], 202),
    ]);

    $login = ($this->coverflex)()->login($this->credentials);

    expect($login)->toEqual(new PendingLogin('coverflex', []))
        ->and(coverflexLoginsSent())->toBe([['email' => 'user@example.com', 'password' => 'secret']]);
});

it('asks for a code when Coverflex no longer accepts the remembered device', function () {
    $this->state->put('coverflex.user_agent_token', 'device-token-old');

    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['otp_channel' => 'sms'], 202),
    ]);

    expect(($this->coverflex)()->login($this->credentials))->toEqual(new PendingLogin('coverflex', []));
});

it('completes the login with the code and remembers the device in the state folder', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
    ]);

    $session = ($this->coverflex)()->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456');

    expect($session)->toEqual(new Session('coverflex', ['token' => 'jwt-trusted']))
        ->and(coverflexLoginsSent())->toBe([['email' => 'user@example.com', 'password' => 'secret', 'otp' => '123456']])
        ->and((new FileStateStore($this->stateDir))->get('coverflex.user_agent_token'))->toBe('device-token-2')
        ->and(array_values(array_diff(scandir($this->stateDir), ['.', '..'])))->toBe(['coverflex.user_agent_token']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent'
        && $request->hasHeader('Authorization', 'Bearer jwt-login'));
});

it('replaces a remembered device token after a code', function () {
    $this->state->put('coverflex.user_agent_token', 'device-token-old');

    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
    ]);

    ($this->coverflex)()->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456');

    expect($this->state->get('coverflex.user_agent_token'))->toBe('device-token-2');
});

it('keeps nothing between logins with a null state store', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::sequence()
            ->push(['token' => 'jwt-login'], 200)
            ->push(['otp_channel' => 'sms'], 202),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
    ]);

    $coverflex = ($this->coverflex)(new NullStateStore);
    $coverflex->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456');

    expect($coverflex->login($this->credentials))->toEqual(new PendingLogin('coverflex', []))
        ->and(coverflexLoginsSent()[1])->toBe(['email' => 'user@example.com', 'password' => 'secret']);
});

it('logs in with the code alone when Coverflex will not remember the device', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response([], 500),
    ]);

    $session = ($this->coverflex)()->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456');

    expect($session)->toEqual(new Session('coverflex', ['token' => 'jwt-login']))
        ->and($this->state->get('coverflex.user_agent_token'))->toBeNull();
});

it('logs in all the same, with a warning naming the folder, when the device token cannot be kept', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
    ]);
    $folder = readOnlyFolder("{$this->parent}/read-only");
    $coverflex = ($this->coverflex)(new FileStateStore($folder));

    $session = $coverflex->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456');

    expect($session->data)->toBe(['token' => 'jwt-trusted'])
        ->and($session->warnings)->toBe(["the device could not be remembered, so the next run asks for a code again. Could not write coverflex.user_agent_token to the state folder {$folder}."])
        ->and(scandir($folder))->toBe(['.', '..']);
});

it('has no warning when it keeps the device token', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'jwt-login'], 200),
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
    ]);

    expect(($this->coverflex)()->completeLogin($this->credentials, new PendingLogin('coverflex', []), '123456')->warnings)->toBe([]);
});

it('rejects a code Coverflex refuses and remembers nothing', function (int $status, array $body) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response($body, $status),
    ]);

    expect(fn () => ($this->coverflex)()->completeLogin($this->credentials, new PendingLogin('coverflex', []), '000000'))
        ->toThrow(CodeRejected::class, 'the code was not accepted.')
        ->and($this->state->get('coverflex.user_agent_token'))->toBeNull();

    Http::assertSentCount(1);
})->with([
    '401' => [401, ['error' => 'invalid']],
    '403' => [403, ['error' => 'invalid']],
    'another code asked for' => [202, ['otp_channel' => 'sms']],
]);

it('has the meal pocket as its one account', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response([
            'pockets' => [
                ['id' => 'pocket-transport', 'type' => 'transport'],
                ['id' => 'pocket-meal', 'type' => 'meal'],
            ],
        ], 200),
    ]);

    expect(($this->coverflex)()->accounts($this->session))->toEqual([new Account('pocket-meal', 'Meal')]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer jwt-session'));
});

it('has no account without a meal pocket', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response(['pockets' => [['id' => 'pocket-transport', 'type' => 'transport']]], 200),
    ]);

    expect(($this->coverflex)()->accounts($this->session))->toBe([]);
});

it('fetches the range with a day more on each side, with the session token', function () {
    ($this->movementsOf)([]);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->hasHeader('Authorization', 'Bearer jwt-session')
            && $query['filters']['movement_from'] === '2026-06-30'
            && $query['filters']['movement_to'] === '2026-09-01';
    });
});

it('leaves out a movement whose Lisbon date is past the end of the range', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'last-day', 'executed_at' => '2026-08-31T22:59:59Z']),
        coverflexMovement(['id' => 'next-day', 'executed_at' => '2026-08-31T23:30:00Z']),
    ]);

    expect(array_map(fn (Movement $movement) => [$movement->id, $movement->date], $movements))->toBe([
        ['last-day', '2026-08-31'],
    ]);
});

it('leaves out a movement whose Lisbon date is before the start of the range', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'day-before', 'executed_at' => '2026-06-30T22:30:00Z']),
        coverflexMovement(['id' => 'first-day', 'executed_at' => '2026-06-30T23:00:00Z']),
    ]);

    expect(array_map(fn (Movement $movement) => [$movement->id, $movement->date], $movements))->toBe([
        ['first-day', '2026-07-01'],
    ]);
});

it('keeps a movement at 00:30 in Lisbon on the first day of the range', function () {
    $movements = ($this->movementsOf)([coverflexMovement(['id' => 'first-day', 'executed_at' => '2026-06-30T23:30:00Z'])]);

    expect(array_map(fn (Movement $movement) => [$movement->id, $movement->date], $movements))->toBe([
        ['first-day', '2026-07-01'],
    ]);
});

it('maps a movement', function () {
    expect(($this->movementsOf)([coverflexMovement()])[0]->toArray())->toBe([
        'provider' => 'coverflex',
        'account' => 'Meal',
        'date' => '2026-08-01',
        'description' => 'Cantina Sintética',
        'details' => 'meal',
        'amount' => '-8.50',
        'currency' => 'EUR',
        'settled' => true,
        'id' => 'f0b1c7de-0000-4000-8000-000000000001',
    ]);
});

it('dates a movement by its day in Lisbon', function (string $executedAt, string $date) {
    $this->range = new DateRange(CarbonImmutable::parse('2026-01-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-31', 'Europe/Lisbon'));

    expect(($this->movementsOf)([coverflexMovement(['executed_at' => $executedAt])])[0]->date)->toBe($date);
})->with([
    'summer, after 23:00 UTC' => ['2026-07-31T23:30:00Z', '2026-08-01'],
    'summer, before 23:00 UTC' => ['2026-07-31T22:30:00.000000Z', '2026-07-31'],
    'winter, after 23:00 UTC' => ['2026-01-31T23:30:00.000000Z', '2026-01-31'],
]);

it('keeps only meal pocket movements', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'meal-1']),
        coverflexMovement(['id' => 'other-1', 'pocket_id' => 'pocket-transport']),
    ]);

    expect(array_map(fn (Movement $movement) => $movement->id, $movements))->toBe(['meal-1']);
});

it('leaves out cancelled movements', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'cancelled-1', 'status' => 'cancelled']),
        coverflexMovement(['id' => 'confirmed-1']),
    ]);

    expect(array_map(fn (Movement $movement) => $movement->id, $movements))->toBe(['confirmed-1']);
});

it('maps credits as positive amounts', function () {
    expect(($this->movementsOf)([coverflexMovement(['is_debit' => false])])[0]->amount)->toBe('8.50');
});

it('falls back to the description when the merchant is missing', function (array $movement, string $description) {
    expect(($this->movementsOf)([$movement])[0]->description)->toBe($description);
})->with([
    'merchant null' => [fn () => coverflexMovement(['merchant_name' => null, 'description' => 'Meal allowance']), 'Meal allowance'],
    'merchant absent' => [fn () => array_diff_key(coverflexMovement(['description' => 'Meal allowance']), ['merchant_name' => 1]), 'Meal allowance'],
    'neither' => [fn () => array_diff_key(coverflexMovement(), ['merchant_name' => 1, 'description' => 1]), ''],
]);

it('sets details to null when subcategory is absent', function () {
    $movement = coverflexMovement();
    unset($movement['subcategory']);

    expect(($this->movementsOf)([$movement])[0]->details)->toBeNull();
});

it('treats any other status as pending', function () {
    $movements = ($this->movementsOf)([coverflexMovement(['id' => 'pending-1', 'status' => 'pending'])]);

    expect($movements)->toHaveCount(1)
        ->and($movements[0]->settled)->toBeFalse();
});

it('fails on a meal movement without a readable id, amount or direction', function (Closure $break) {
    $movement = coverflexMovement();
    $break($movement);

    ($this->movementsOf)([$movement]);
})->throws(ProviderResponseChanged::class, 'a movement has no readable id, amount or direction.')->with([
    'no amount object' => [function (array &$movement): void {
        unset($movement['amount']);
    }],
    'negative amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = -500;
    }],
    'no direction' => [function (array &$movement): void {
        unset($movement['is_debit']);
    }],
    'text direction' => [function (array &$movement): void {
        $movement['is_debit'] = 'true';
    }],
    'no amount value' => [function (array &$movement): void {
        unset($movement['amount']['amount']);
    }],
    'null amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = null;
    }],
    'text amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = 'n/a';
    }],
    'decimal text amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = '8.50';
    }],
    'empty amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = '';
    }],
    'list amount' => [function (array &$movement): void {
        $movement['amount']['amount'] = [850];
    }],
    'no id' => [function (array &$movement): void {
        unset($movement['id']);
    }],
    'empty id' => [function (array &$movement): void {
        $movement['id'] = '';
    }],
]);

it('reads integer cents given as an int or a digit string', function (int|string $amount) {
    expect(($this->movementsOf)([coverflexMovement(['amount' => ['amount' => $amount]])])[0]->amount)->toBe('-8.50');
})->with([
    'int' => [850],
    'digit string' => ['850'],
]);

it('fails on a meal movement with an unreadable date', function (Closure $break) {
    $movement = coverflexMovement();
    $break($movement);

    ($this->movementsOf)([$movement]);
})->throws(ProviderResponseChanged::class, 'a movement has an unreadable date.')->with([
    'missing' => [function (array &$movement): void {
        unset($movement['executed_at']);
    }],
    'null' => [function (array &$movement): void {
        $movement['executed_at'] = null;
    }],
    'empty' => [function (array &$movement): void {
        $movement['executed_at'] = '';
    }],
    'words' => [function (array &$movement): void {
        $movement['executed_at'] = 'yesterday';
    }],
    'impossible' => [function (array &$movement): void {
        $movement['executed_at'] = '2026-13-45T25:00:00Z';
    }],
]);

it('does not read movements of other pockets', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'other-1', 'pocket_id' => 'pocket-transport', 'amount' => ['amount' => 'n/a'], 'executed_at' => null]),
    ]);

    expect($movements)->toBe([]);
});

it('does not read cancelled movements', function () {
    $movements = ($this->movementsOf)([
        coverflexMovement(['id' => 'cancelled-1', 'status' => 'cancelled', 'amount' => ['amount' => 'n/a'], 'executed_at' => null]),
    ]);

    expect($movements)->toBe([]);
});

it('returns no movements for an empty window', function () {
    Http::fake(['https://menhir-api.coverflex.com/api/employee/movements*' => Http::response(['movements' => ['list' => []]], 200)]);

    $batch = ($this->coverflex)()->movements($this->session, $this->meal, $this->range);

    expect($batch->movements)->toBe([])
        ->and($batch->unfetchedBefore)->toBeNull();
});

it('refuses a session that holds no token', function () {
    expect(fn () => ($this->coverflex)()->movements(new Session('coverflex', []), $this->meal, $this->range))
        ->toThrow(LogicException::class)
        ->and(fn () => ($this->coverflex)()->accounts(new Session('coverflex', [])))
        ->toThrow(LogicException::class);
});

it('marks every parameter carrying a secret as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [CoverflexProvider::class, 'login', 'credentials'],
    'complete login credentials' => [CoverflexProvider::class, 'completeLogin', 'credentials'],
    'complete login code' => [CoverflexProvider::class, 'completeLogin', 'code'],
    'accounts session' => [CoverflexProvider::class, 'accounts', 'session'],
    'movements session' => [CoverflexProvider::class, 'movements', 'session'],
    'attempt credentials' => [CoverflexAuthService::class, 'attemptLogin', 'credentials'],
    'attempt code' => [CoverflexAuthService::class, 'attemptLogin', 'otp'],
    'attempt device token' => [CoverflexAuthService::class, 'attemptLogin', 'userAgentToken'],
    'trust token' => [CoverflexAuthService::class, 'registerTrustedDevice', 'token'],
    'pockets token' => [CoverflexAuthService::class, 'fetchMealPocketId', 'token'],
    'movements token' => [CoverflexMovementService::class, 'fetch', 'token'],
]);
