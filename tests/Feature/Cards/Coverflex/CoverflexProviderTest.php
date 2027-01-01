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
use Illuminate\Support\Str;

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
     * Serves the list as Coverflex's operations answer, unpaged and whole,
     * and returns what the provider makes of it for the meal pocket.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<Movement>
     */
    $this->movementsOf = function (array $list): array {
        Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response(['operations' => [
            'list' => $list,
            'total_pages' => 1,
            'total_results' => count($list),
            'current_page' => 1,
            'results_per_page' => count($list),
            'has_older' => false,
        ]], 200)]);

        return ($this->coverflex)()->movements($this->session, $this->meal, $this->range)->movements;
    };
});

afterEach(function () {
    File::deleteDirectory($this->parent);
});

/**
 * A purchase as Coverflex lists it among the operations: a confirmed
 * meal card payment of 8.50, all of it from the meal pocket.
 *
 * @param  array<string, mixed>  $overrides  top-level fields to replace, whole
 * @return array<string, mixed>
 */
function coverflexPurchase(array $overrides = []): array
{
    return array_replace([
        'id' => 'f0b1c7de-0000-4000-8000-000000000001',
        'status' => 'confirmed',
        'type' => 'benefit_expense',
        'amount' => ['amount' => 850, 'currency' => 'EUR'],
        'is_debit' => true,
        'executed_at' => '2026-07-31T23:30:00Z',
        'merchant_name' => 'Cantina Sintética',
        'description_params' => [
            ['key' => 'meals', 'type' => 'money', 'value' => ['amount' => -850, 'currency' => 'EUR']],
            ['key' => 'merchant_name', 'value' => 'Cantina Sintética'],
        ],
        'description_tag' => 'operations.benefit_expense_label',
        'product_slug' => 'pt-meal-card',
        'category_slug' => 'meals',
    ], $overrides);
}

/**
 * A top-up of the meal pocket as Coverflex lists it among the operations:
 * a confirmed credit of 120.00, with no merchant or category.
 *
 * @param  array<string, mixed>  $overrides  top-level fields to replace, whole
 * @return array<string, mixed>
 */
function coverflexTopUp(array $overrides = []): array
{
    return array_replace([
        'id' => 'f0b1c7de-0000-4000-8000-000000000002',
        'status' => 'confirmed',
        'type' => 'attribution',
        'amount' => ['amount' => 12000, 'currency' => 'EUR'],
        'is_debit' => false,
        'executed_at' => '2026-08-03T09:00:00Z',
        'description_params' => [
            ['key' => 'attribution_type_slug', 'value' => 'meals'],
        ],
        'description_tag' => 'operations.employee_attribution_meals_label',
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

it('is registered right after the demo', function () {
    expect(array_slice(app(ProviderRegistry::class)->names(), 0, 2))->toBe(['demo', 'coverflex']);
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

it('asks for the meal pocket operations from the first Lisbon midnight of the range to the one after it, in UTC', function (string $from, string $to, string $executedFrom, string $executedTo) {
    $this->range = new DateRange(CarbonImmutable::parse($from, 'Europe/Lisbon'), CarbonImmutable::parse($to, 'Europe/Lisbon'));

    ($this->movementsOf)([]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && Str::before($request->url(), '?') === 'https://menhir-api.coverflex.com/api/employee/operations'
        && $request->hasHeader('Authorization', 'Bearer jwt-session')
        && urldecode((string) parse_url($request->url(), PHP_URL_QUERY)) === "filters[executed_from]={$executedFrom}&filters[executed_to]={$executedTo}&filters[pocket_id_in]=pocket-meal&pagination=no");
})->with([
    'winter' => ['2026-12-01', '2026-12-31', '2026-12-01T00:00:00Z', '2027-01-01T00:00:00Z'],
    'summer' => ['2026-07-01', '2026-08-31', '2026-06-30T23:00:00Z', '2026-08-31T23:00:00Z'],
    'from winter into summer' => ['2026-03-01', '2026-03-31', '2026-03-01T00:00:00Z', '2026-03-31T23:00:00Z'],
    'from summer into winter' => ['2026-10-01', '2026-10-31', '2026-09-30T23:00:00Z', '2026-11-01T00:00:00Z'],
    'the day summer time starts' => ['2026-03-29', '2026-03-29', '2026-03-29T00:00:00Z', '2026-03-29T23:00:00Z'],
    'the day summer time ends' => ['2026-10-25', '2026-10-25', '2026-10-24T23:00:00Z', '2026-10-26T00:00:00Z'],
]);

it('keeps only the operations whose Lisbon date is in the range', function (string $from, string $to, array $executedAt, array $kept) {
    $this->range = new DateRange(CarbonImmutable::parse($from, 'Europe/Lisbon'), CarbonImmutable::parse($to, 'Europe/Lisbon'));

    $movements = ($this->movementsOf)(array_map(
        fn (string $id, string $at): array => coverflexPurchase(['id' => $id, 'executed_at' => $at]),
        array_keys($executedAt),
        array_values($executedAt),
    ));

    expect(array_map(fn (Movement $movement) => [$movement->id, $movement->date], $movements))->toBe($kept);
})->with([
    'summer' => ['2026-07-01', '2026-08-31', [
        'day-before' => '2026-06-30T22:59:59Z',
        'first-day' => '2026-06-30T23:00:00Z',
        'first-day-00-30' => '2026-06-30T23:30:00Z',
        'last-day' => '2026-08-31T22:59:59.999999Z',
        'next-day' => '2026-08-31T23:00:00Z',
    ], [['first-day', '2026-07-01'], ['first-day-00-30', '2026-07-01'], ['last-day', '2026-08-31']]],
    'winter' => ['2026-12-01', '2026-12-31', [
        'day-before' => '2026-11-30T23:59:59Z',
        'first-day' => '2026-12-01T00:00:00Z',
        'last-day' => '2026-12-31T23:59:59.999999Z',
        'next-day' => '2027-01-01T00:00:00Z',
    ], [['first-day', '2026-12-01'], ['last-day', '2026-12-31']]],
]);

it('maps a purchase', function () {
    expect(($this->movementsOf)([coverflexPurchase()])[0]->toArray())->toBe([
        'provider' => 'coverflex',
        'account' => 'Meal',
        'date' => '2026-08-01',
        'description' => 'Cantina Sintética',
        'details' => 'meals',
        'amount' => '-8.50',
        'currency' => 'EUR',
        'settled' => true,
        'id' => 'f0b1c7de-0000-4000-8000-000000000001',
    ]);
});

it('maps a top-up of the meal pocket', function () {
    expect(($this->movementsOf)([coverflexTopUp()])[0]->toArray())->toBe([
        'provider' => 'coverflex',
        'account' => 'Meal',
        'date' => '2026-08-03',
        'description' => 'Carregamento de alimentação',
        'details' => null,
        'amount' => '120.00',
        'currency' => 'EUR',
        'settled' => true,
        'id' => 'f0b1c7de-0000-4000-8000-000000000002',
    ]);
});

it('dates a movement by its day in Lisbon', function (string $executedAt, string $date) {
    $this->range = new DateRange(CarbonImmutable::parse('2026-01-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-31', 'Europe/Lisbon'));

    expect(($this->movementsOf)([coverflexPurchase(['executed_at' => $executedAt])])[0]->date)->toBe($date);
})->with([
    'summer, after 23:00 UTC' => ['2026-07-31T23:30:00Z', '2026-08-01'],
    'summer, before 23:00 UTC' => ['2026-07-31T22:30:00.000000Z', '2026-07-31'],
    'winter, after 23:00 UTC' => ['2026-01-31T23:30:00.000000Z', '2026-01-31'],
]);

it('leaves out cancelled and rejected operations without reading them', function (string $status) {
    $movements = ($this->movementsOf)([
        coverflexPurchase(['id' => 'left-out', 'status' => $status, 'amount' => ['amount' => 'n/a'], 'executed_at' => null]),
        coverflexPurchase(['id' => 'confirmed-1']),
    ]);

    expect(array_map(fn (Movement $movement) => $movement->id, $movements))->toBe(['confirmed-1']);
})->with(['cancelled', 'rejected']);

it('settles only confirmed operations, and keeps the others as pending', function (array $operation, bool $settled) {
    $movements = ($this->movementsOf)([$operation]);

    expect($movements)->toHaveCount(1)
        ->and($movements[0]->settled)->toBe($settled);
})->with([
    'confirmed' => [fn () => coverflexPurchase(), true],
    'pending' => [fn () => coverflexPurchase(['status' => 'pending']), false],
    'no status' => [fn () => array_diff_key(coverflexPurchase(), ['status' => 1]), false],
]);

it('takes the amount of a purchase from its meal pocket part, when Coverflex lists one', function () {
    $purchase = coverflexPurchase([
        'amount' => ['amount' => 1500, 'currency' => 'EUR'],
        'description_params' => [
            ['key' => 'merchant_name', 'value' => 'Cantina Sintética'],
            ['key' => 'meals', 'type' => 'money', 'value' => ['amount' => -850, 'currency' => 'EUR']],
        ],
    ]);

    expect(($this->movementsOf)([$purchase])[0]->amount)->toBe('-8.50');
});

it('takes the amount of the operation when there is no meal pocket part', function (array $operation) {
    expect(($this->movementsOf)([$operation])[0]->amount)->toBe('-15.00');
})->with([
    'no parameters' => [fn () => array_diff_key(coverflexPurchase(['amount' => ['amount' => 1500, 'currency' => 'EUR']]), ['description_params' => 1])],
    'null parameters' => [fn () => coverflexPurchase(['amount' => ['amount' => 1500, 'currency' => 'EUR'], 'description_params' => null])],
    'the merchant alone' => [fn () => coverflexPurchase(['amount' => ['amount' => 1500, 'currency' => 'EUR'], 'description_params' => [['key' => 'merchant_name', 'value' => 'Cantina Sintética']]])],
    'meals, but not money' => [fn () => coverflexPurchase(['amount' => ['amount' => 1500, 'currency' => 'EUR'], 'description_params' => [['key' => 'meals', 'type' => 'text', 'value' => 'meals']]])],
    'a parameter that is not an object' => [fn () => coverflexPurchase(['amount' => ['amount' => 1500, 'currency' => 'EUR'], 'description_params' => ['meals']])],
]);

it('takes a top-up amount from the operation, not from its meals attribution', function () {
    expect(($this->movementsOf)([coverflexTopUp()])[0]->amount)->toBe('120.00');
});

it('fails on a meal pocket part it cannot read', function (array $meals) {
    ($this->movementsOf)([coverflexPurchase(['description_params' => [$meals]])]);
})->throws(ProviderResponseChanged::class, 'a movement has no readable id, amount or direction.')->with([
    'no value' => [['key' => 'meals', 'type' => 'money']],
    'no amount' => [['key' => 'meals', 'type' => 'money', 'value' => ['currency' => 'EUR']]],
    'null amount' => [['key' => 'meals', 'type' => 'money', 'value' => ['amount' => null, 'currency' => 'EUR']]],
    'text amount' => [['key' => 'meals', 'type' => 'money', 'value' => ['amount' => 'n/a', 'currency' => 'EUR']]],
    'decimal amount' => [['key' => 'meals', 'type' => 'money', 'value' => ['amount' => -8.5, 'currency' => 'EUR']]],
]);

it('maps credits as positive amounts', function () {
    expect(($this->movementsOf)([coverflexPurchase(['is_debit' => false])])[0]->amount)->toBe('8.50');
});

it('describes an operation without a merchant in Portuguese', function (array $operation, string $description) {
    expect(($this->movementsOf)([$operation])[0]->description)->toBe($description);
})->with([
    'a top-up' => [fn () => coverflexTopUp(), 'Carregamento de alimentação'],
    'a top-up with a null merchant' => [fn () => coverflexTopUp(['merchant_name' => null]), 'Carregamento de alimentação'],
    'a purchase with a null merchant' => [fn () => coverflexPurchase(['merchant_name' => null]), 'Coverflex'],
    'a purchase with no merchant' => [fn () => array_diff_key(coverflexPurchase(), ['merchant_name' => 1]), 'Coverflex'],
    'a purchase with an empty merchant' => [fn () => coverflexPurchase(['merchant_name' => '']), 'Coverflex'],
    'an operation of no known type' => [fn () => array_diff_key(coverflexPurchase(['merchant_name' => null]), ['type' => 1]), 'Coverflex'],
]);

it('sets details to null when there is no category', function () {
    expect(($this->movementsOf)([array_diff_key(coverflexPurchase(), ['category_slug' => 1])])[0]->details)->toBeNull();
});

it('fails on an operation without a readable id, amount or direction', function (Closure $break) {
    $operation = coverflexPurchase();
    $break($operation);

    ($this->movementsOf)([$operation]);
})->throws(ProviderResponseChanged::class, 'a movement has no readable id, amount or direction.')->with([
    'no amount object' => [function (array &$operation): void {
        unset($operation['amount']);
    }],
    'negative amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = -500;
    }],
    'no direction' => [function (array &$operation): void {
        unset($operation['is_debit']);
    }],
    'text direction' => [function (array &$operation): void {
        $operation['is_debit'] = 'true';
    }],
    'no amount value' => [function (array &$operation): void {
        unset($operation['amount']['amount']);
    }],
    'null amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = null;
    }],
    'text amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = 'n/a';
    }],
    'decimal text amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = '8.50';
    }],
    'empty amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = '';
    }],
    'list amount' => [function (array &$operation): void {
        $operation['amount']['amount'] = [850];
    }],
    'no id' => [function (array &$operation): void {
        unset($operation['id']);
    }],
    'empty id' => [function (array &$operation): void {
        $operation['id'] = '';
    }],
]);

it('reads integer cents given as an int or a digit string', function (int|string $amount) {
    expect(($this->movementsOf)([coverflexTopUp(['amount' => ['amount' => $amount, 'currency' => 'EUR']])])[0]->amount)->toBe('120.00');
})->with([
    'int' => [12000],
    'digit string' => ['12000'],
]);

it('fails on an operation with an unreadable date', function (Closure $break) {
    $operation = coverflexPurchase();
    $break($operation);

    ($this->movementsOf)([$operation]);
})->throws(ProviderResponseChanged::class, 'a movement has an unreadable date.')->with([
    'missing' => [function (array &$operation): void {
        unset($operation['executed_at']);
    }],
    'null' => [function (array &$operation): void {
        $operation['executed_at'] = null;
    }],
    'empty' => [function (array &$operation): void {
        $operation['executed_at'] = '';
    }],
    'words' => [function (array &$operation): void {
        $operation['executed_at'] = 'yesterday';
    }],
    'impossible' => [function (array &$operation): void {
        $operation['executed_at'] = '2026-13-45T25:00:00Z';
    }],
]);

it('fails rather than export part of the range when Coverflex counts more operations than it lists', function () {
    Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response(['operations' => [
        'list' => [coverflexPurchase()],
        'total_pages' => 2,
        'total_results' => 2,
        'current_page' => 1,
        'results_per_page' => 1,
        'has_older' => false,
    ]], 200)]);

    ($this->coverflex)()->movements($this->session, $this->meal, $this->range);
})->throws(ProviderResponseChanged::class, 'the operations answer lists 1 of its 2 operations.');

it('returns no movements for an empty window', function () {
    Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response(['operations' => ['list' => [], 'total_results' => 0, 'has_older' => true]], 200)]);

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
