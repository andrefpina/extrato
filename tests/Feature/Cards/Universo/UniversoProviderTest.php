<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Universo\AuthContext;
use App\Cards\Providers\Universo\UniversoAccountResolver;
use App\Cards\Providers\Universo\UniversoAuthService;
use App\Cards\Providers\Universo\UniversoMovementService;
use App\Cards\Providers\Universo\UniversoProvider;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.universo.base_url', 'https://my.universo.pt');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 12:00', 'Europe/Lisbon'));

    $this->credentials = new Credentials('synthetic-username', 'synthetic-password');
    $this->universo = fn (): Provider => app(ProviderRegistry::class)->make('universo', new NullStateStore);

    $this->session = new Session('universo', ['token' => 'token-abc']);
    $this->credit = new Account('1234567890', 'CREDIT …7890');
    $this->range = new DateRange(CarbonImmutable::parse('2026-10-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-31', 'Europe/Lisbon'));
    $this->pending = new PendingLogin('universo', ['operation_id' => 'op-1', 'server_secret' => 'server-secret-1', 'login_id' => 'login-1']);

    /**
     * Serves the rows as Universo's search answer and returns the batch
     * the provider makes of them for the credit account.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    $this->search = function (array $rows, ?DateRange $range = null): MovementBatch {
        Http::fake(['https://my.universo.pt/api/v1/transactions/search*' => Http::response(['data' => $rows], 200)]);

        return ($this->universo)()->movements($this->session, $this->credit, $range ?? $this->range);
    };

    /**
     * What the provider makes of the rows, as [id, date] pairs.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{?string, string}>
     */
    $this->datesOf = fn (array $rows, ?DateRange $range = null): array => array_map(
        fn (Movement $movement): array => [$movement->id, $movement->date],
        ($this->search)($rows, $range)->movements,
    );
});

/**
 * One movement as Universo's search lists it: a settled payment of 12.34.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function universoSearchRow(array $overrides = []): array
{
    return array_replace_recursive([
        'transactionId' => 123456789012,
        'operationDate' => '2026-10-03T14:22:10',
        'isClear' => true,
        'amount' => ['totalAmount' => -12.34],
        'merchant' => ['name' => 'Synthetic Corner Shop'],
        'context' => ['transactionGroup' => 'PAYMENTS'],
    ], $overrides);
}

/**
 * Passes the availability check and answers each login request with the
 * next of $answers, a status and a body each.
 *
 * @param  list<array{int, array<string, mixed>}>  $answers
 */
function fakeUniversoLogins(array $answers): void
{
    $logins = Http::sequence();

    foreach ($answers as [$status, $body]) {
        $logins->push($body, $status);
    }

    Http::fake([
        'https://my.universo.pt/hb/api/token' => Http::response(['ok' => true], 200),
        'https://my.universo.pt/api/v2/identity/users/security/login' => $logins,
    ]);
}

/**
 * The login requests sent so far, in order.
 *
 * @return list<Request>
 */
function universoLoginsSent(): array
{
    return Http::recorded(fn (Request $request): bool => $request->url() === 'https://my.universo.pt/api/v2/identity/users/security/login')
        ->map(fn (array $pair): Request => $pair[0])
        ->values()
        ->all();
}

it('asks for a code on every login and serves 89 days of history', function () {
    expect(($this->universo)()->info())->toEqual(new ProviderInfo('universo', 'Universo', CodePolicy::EveryLogin, 89));
});

it('is registered right after coverflex', function () {
    expect(array_slice(app(ProviderRegistry::class)->names(), 0, 3))->toBe(['demo', 'coverflex', 'universo']);
});

it('logs in without a code when Universo answers with a token', function () {
    fakeUniversoLogins([[200, ['accessToken' => 'token-abc']]]);

    expect(($this->universo)()->login($this->credentials))->toEqual(new Session('universo', ['token' => 'token-abc']));
});

it('keeps the challenge Universo answers with in the pending login', function () {
    fakeUniversoLogins([[423, ['operationId' => 'op-1', 'secret' => 'server-secret-1']]]);

    $login = ($this->universo)()->login($this->credentials);

    expect($login)->toEqual(new PendingLogin('universo', [
        'operation_id' => 'op-1',
        'server_secret' => 'server-secret-1',
        'login_id' => universoLoginsSent()[0]->data()['loginId'],
    ]));
});

it('never puts the password or the username in the pending login', function () {
    fakeUniversoLogins([[423, ['operationId' => 'op-1', 'secret' => 'server-secret-1']]]);

    $login = ($this->universo)()->login($this->credentials);

    expect(json_encode($login->toArray()))
        ->not->toContain('synthetic-password')
        ->not->toContain('synthetic-username');
});

it('sends the code with the server secret in the challenge header', function () {
    fakeUniversoLogins([[200, ['accessToken' => 'token-abc']]]);

    $session = ($this->universo)()->completeLogin($this->credentials, $this->pending, '123456');
    $login = universoLoginsSent()[0];

    expect($session)->toEqual(new Session('universo', ['token' => 'token-abc']))
        ->and(json_decode(base64_decode($login->header('X-MFAAuthorization')[0]), true))->toBe([
            'tokenType' => 'Otp',
            'operationId' => 'op-1',
            'secret' => base64_encode('123456_server-secret-1'),
        ])
        ->and($login->data())->toBe(['loginId' => 'login-1', 'username' => 'synthetic-username', 'password' => 'synthetic-password']);
});

it('completes a login restored from its array in another process', function () {
    fakeUniversoLogins([
        [423, ['operationId' => 'op-1', 'secret' => 'server-secret-1']],
        [200, ['accessToken' => 'token-abc']],
    ]);

    $stored = json_encode(($this->universo)()->login($this->credentials)->toArray());
    $restored = PendingLogin::fromArray(json_decode($stored, true));

    $session = ($this->universo)()->completeLogin($this->credentials, $restored, '123456');
    [$first, $second] = universoLoginsSent();

    expect($session)->toEqual(new Session('universo', ['token' => 'token-abc']))
        ->and($second->data()['loginId'])->toBe($first->data()['loginId'])
        ->and(json_decode(base64_decode($second->header('X-MFAAuthorization')[0]), true)['operationId'])->toBe('op-1');
});

it('rejects a code Universo refuses', function (int $status, array $body) {
    fakeUniversoLogins([[$status, $body]]);

    ($this->universo)()->completeLogin($this->credentials, $this->pending, '000000');
})->with([
    '401' => [401, ['error' => 'invalid']],
    '403' => [403, ['error' => 'invalid']],
    'a 400 with an error' => [400, ['error' => 'invalid_grant']],
    'another code asked for' => [423, ['operationId' => 'op-2', 'secret' => 'server-secret-2']],
])->throws(CodeRejected::class, 'the code was not accepted.');

it('fails the login, not the code, when Universo refuses the password', function (int $status, array $body) {
    fakeUniversoLogins([[$status, $body]]);

    expect(fn () => ($this->universo)()->login($this->credentials))
        ->toThrow(fn (LoginFailed $e) => expect($e)->not->toBeInstanceOf(CodeRejected::class)
            ->and($e->getMessage())->toBe('the username or password was not accepted.'));
})->with([
    '401' => [401, ['error' => 'invalid']],
    'a 400 with an error' => [400, ['error' => 'invalid_grant']],
]);

it('refuses a pending login that lost the challenge, before sending anything', function (array $state) {
    Http::fake();

    expect(fn () => ($this->universo)()->completeLogin($this->credentials, new PendingLogin('universo', $state), '123456'))
        ->toThrow(LogicException::class);

    Http::assertNothingSent();
})->with([
    'no state' => [[]],
    'no server secret' => [['operation_id' => 'op-1', 'login_id' => 'login-1']],
    'empty operation' => [['operation_id' => '', 'server_secret' => 'server-secret-1', 'login_id' => 'login-1']],
    'no login id' => [['operation_id' => 'op-1', 'server_secret' => 'server-secret-1']],
]);

it('ends a login during maintenance at the command with one line and exit code 1', function () {
    unsetEnvironment();
    putenv('UNIVERSO_USERNAME=synthetic-username');
    putenv('UNIVERSO_PASSWORD=synthetic-password');
    terminal(true);
    Http::fake(['https://my.universo.pt/*' => universoMaintenancePage()]);

    try {
        $tester = runCommand('export', ['provider' => 'universo']);
    } finally {
        unsetEnvironment();
        putenv('UNIVERSO_USERNAME');
        putenv('UNIVERSO_PASSWORD');
    }

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Universo: under maintenance; try again later.\n");

    Http::assertSentCount(1);
});

it('labels each account with its type and the last 4 digits of its number', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(['data' => [[
            'product' => 'UniversoCard',
            'isActive' => true,
            'items' => [
                ['key' => 'ACCOUNT', 'value' => '1234567890', 'type' => 'Included'],
                ['key' => 'ACCOUNT', 'value' => '0000000000004321', 'type' => 'Additional'],
            ],
        ]]], 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/1234567890/details' => Http::response(['data' => ['accounts' => [['accountType' => 'CREDIT']]]], 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/0000000000004321/details' => Http::response(['data' => ['accounts' => [['accountType' => 'DEBIT']]]], 200),
    ]);

    expect(($this->universo)()->accounts($this->session))->toEqual([
        new Account('1234567890', 'CREDIT …7890'),
        new Account('0000000000004321', 'DEBIT …4321'),
    ]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-abc'));
});

it('searches the account over the range with the session token', function () {
    ($this->search)([]);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->hasHeader('Authorization', 'Bearer token-abc')
            && $request->data() === ['accounts' => ['1234567890']]
            && $query['dateFrom'] === '20261001'
            && $query['dateTo'] === '20261031';
    });
});

it('starts the search no earlier than 89 days ago, which is as far back as Universo serves', function () {
    $batch = ($this->search)([], new DateRange(CarbonImmutable::parse('2026-08-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-06', 'Europe/Lisbon')));

    expect($batch->unfetchedBefore?->toDateString())->toBe('2026-09-08');

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['dateFrom'] === '20260908' && $query['dateTo'] === '20261206';
    });
});

it('moves a start one day before the cutoff up to the cutoff', function () {
    $batch = ($this->search)([], new DateRange(CarbonImmutable::parse('2026-09-07', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-31', 'Europe/Lisbon')));

    expect($batch->unfetchedBefore?->toDateString())->toBe('2026-09-08');

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['dateFrom'] === '20260908';
    });
});

it('searches a range that ends exactly at the cutoff as that single day', function () {
    ($this->search)([], new DateRange(CarbonImmutable::parse('2026-08-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-09-08', 'Europe/Lisbon')));

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['dateFrom'] === '20260908' && $query['dateTo'] === '20260908';
    });
});

it('does not search a range that ends before what Universo serves', function (string $to) {
    Http::fake();

    $batch = ($this->universo)()->movements($this->session, $this->credit, new DateRange(CarbonImmutable::parse('2026-08-01', 'Europe/Lisbon'), CarbonImmutable::parse($to, 'Europe/Lisbon')));

    expect($batch->movements)->toBe([])
        ->and($batch->unfetchedBefore?->toDateString())->toBe('2026-09-08');

    Http::assertNothingSent();
})->with([
    'well before' => ['2026-09-01'],
    'the day before the cutoff' => ['2026-09-07'],
]);

it('reports no unfetched days when the range is within what Universo serves', function () {
    $batch = ($this->search)([], new DateRange(CarbonImmutable::parse('2026-09-08', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-06', 'Europe/Lisbon')));

    expect($batch->unfetchedBefore)->toBeNull();
});

it('maps a movement', function () {
    expect(($this->search)([universoSearchRow()])->movements[0]->toArray())->toBe([
        'provider' => 'universo',
        'account' => 'CREDIT …7890',
        'date' => '2026-10-03',
        'description' => 'Synthetic Corner Shop',
        'details' => 'PAYMENTS',
        'amount' => '-12.34',
        'currency' => 'EUR',
        'settled' => true,
        'id' => '123456789012',
    ]);
});

it('rounds the amount to the nearest cent', function (float|string $totalAmount, string $amount) {
    expect(($this->search)([universoSearchRow(['amount' => ['totalAmount' => $totalAmount]])])->movements[0]->amount)->toBe($amount);
})->with([
    'half a cent out' => [-12.345, '-12.35'],
    'a payment in' => [250.0, '250.00'],
    'a numeric string' => ['-7.5', '-7.50'],
]);

it('marks uncleared movements as pending', function (array $row) {
    expect(($this->search)([$row])->movements[0]->settled)->toBeFalse();
})->with([
    'not clear' => [fn () => universoSearchRow(['isClear' => false])],
    'clear missing' => [fn () => array_diff_key(universoSearchRow(), ['isClear' => 1])],
    'clear as text' => [fn () => universoSearchRow(['isClear' => 'true'])],
]);

it('falls back to Universo as the description', function (array $row) {
    expect(($this->search)([$row])->movements[0]->description)->toBe('Universo');
})->with([
    'empty name' => [fn () => universoSearchRow(['merchant' => ['name' => '']])],
    'blank name' => [fn () => universoSearchRow(['merchant' => ['name' => '  ']])],
    'null name' => [fn () => universoSearchRow(['merchant' => ['name' => null]])],
    'no merchant' => [fn () => array_diff_key(universoSearchRow(), ['merchant' => 1])],
]);

it('sets details to null when there is no transaction group', function (array $row) {
    expect(($this->search)([$row])->movements[0]->details)->toBeNull();
})->with([
    'empty group' => [fn () => universoSearchRow(['context' => ['transactionGroup' => '']])],
    'no context' => [fn () => array_diff_key(universoSearchRow(), ['context' => 1])],
]);

it('leaves out movements dated outside the range', function () {
    expect(($this->datesOf)([
        universoSearchRow(['transactionId' => 1, 'operationDate' => '2026-09-30T23:59:59']),
        universoSearchRow(['transactionId' => 2, 'operationDate' => '2026-10-01T00:00:00']),
        universoSearchRow(['transactionId' => 3, 'operationDate' => '2026-10-31T23:59:59']),
        universoSearchRow(['transactionId' => 4, 'operationDate' => '2026-11-01T00:00:00']),
    ]))->toBe([
        ['2', '2026-10-01'],
        ['3', '2026-10-31'],
    ]);
});

it('leaves out movements dated before the cutoff', function () {
    $range = new DateRange(CarbonImmutable::parse('2026-08-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-31', 'Europe/Lisbon'));

    expect(($this->datesOf)([
        universoSearchRow(['transactionId' => 1, 'operationDate' => '2026-09-07T23:59:59']),
        universoSearchRow(['transactionId' => 2, 'operationDate' => '2026-09-08T00:00:00']),
    ], $range))->toBe([
        ['2', '2026-09-08'],
    ]);
});

it('fails on a movement it cannot read', function (Closure $break) {
    $row = universoSearchRow();
    $break($row);

    ($this->search)([$row]);
})->throws(ProviderResponseChanged::class, 'a movement has no readable id, date or amount.')->with([
    'no id' => [function (array &$row): void {
        unset($row['transactionId']);
    }],
    'empty id' => [function (array &$row): void {
        $row['transactionId'] = '';
    }],
    'no date' => [function (array &$row): void {
        unset($row['operationDate']);
    }],
    'bad date' => [function (array &$row): void {
        $row['operationDate'] = 'soon';
    }],
    'impossible date' => [function (array &$row): void {
        $row['operationDate'] = '2026-13-45T00:00:00';
    }],
    'no amount' => [function (array &$row): void {
        unset($row['amount']['totalAmount']);
    }],
    'null amount' => [function (array &$row): void {
        $row['amount']['totalAmount'] = null;
    }],
    'text amount' => [function (array &$row): void {
        $row['amount']['totalAmount'] = 'n/a';
    }],
]);

it('refuses a session that holds no token', function () {
    expect(fn () => ($this->universo)()->movements(new Session('universo', []), $this->credit, $this->range))
        ->toThrow(LogicException::class)
        ->and(fn () => ($this->universo)()->accounts(new Session('universo', [])))
        ->toThrow(LogicException::class);
});

it('marks every parameter carrying a secret as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [UniversoProvider::class, 'login', 'credentials'],
    'complete login credentials' => [UniversoProvider::class, 'completeLogin', 'credentials'],
    'complete login challenge' => [UniversoProvider::class, 'completeLogin', 'pending'],
    'complete login code' => [UniversoProvider::class, 'completeLogin', 'code'],
    'accounts session' => [UniversoProvider::class, 'accounts', 'session'],
    'movements session' => [UniversoProvider::class, 'movements', 'session'],
    'session token' => [UniversoProvider::class, 'token', 'session'],
    'attempt credentials' => [UniversoAuthService::class, 'attemptLogin', 'credentials'],
    'attempt code' => [UniversoAuthService::class, 'attemptLogin', 'otp'],
    'attempt challenge' => [UniversoAuthService::class, 'attemptLogin', 'context'],
    'header code' => [UniversoAuthService::class, 'challengeHeader', 'otp'],
    'header challenge' => [UniversoAuthService::class, 'challengeHeader', 'context'],
    'availability credentials' => [UniversoAuthService::class, 'checkAvailability', 'credentials'],
    'challenge part, such as the server secret' => [UniversoAuthService::class, 'isPart', 'value'],
    'challenge server secret' => [AuthContext::class, '__construct', 'serverSecret'],
    'challenge from array' => [AuthContext::class, 'fromArray', 'data'],
    'resolve token' => [UniversoAccountResolver::class, 'resolve', 'token'],
    'account numbers token' => [UniversoAccountResolver::class, 'accountNumbers', 'token'],
    'account type token' => [UniversoAccountResolver::class, 'accountType', 'token'],
    'fetch token' => [UniversoMovementService::class, 'fetch', 'token'],
    'search token' => [UniversoMovementService::class, 'search', 'token'],
]);
