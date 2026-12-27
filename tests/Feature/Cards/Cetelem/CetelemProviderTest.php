<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\PasswordExpired;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Cetelem\AbstractCetelemService;
use App\Cards\Providers\Cetelem\CetelemAuthService;
use App\Cards\Providers\Cetelem\CetelemContractResolver;
use App\Cards\Providers\Cetelem\CetelemMovementService;
use App\Cards\Providers\Cetelem\CetelemProvider;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.cetelem.base_url', 'https://hb.cetelem.pt');

    $this->credentials = new Credentials('000000000', 'synthetic-password');
    $this->cetelem = fn (): Provider => app(ProviderRegistry::class)->make('cetelem', new NullStateStore);

    $this->session = new Session('cetelem', ['jwt' => 'jwt-1']);
    $this->card = new Account('99990000004321', 'CETELEM …4321');
    $this->range = new DateRange(CarbonImmutable::parse('2026-09-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-20', 'Europe/Lisbon'));
    $this->pending = new PendingLogin('cetelem', ['hash' => 'h2']);

    /**
     * Serves the rows as the card's only movements page and returns the
     * batch the provider makes of them.
     *
     * @param  list<mixed>  $rows
     */
    $this->movementsOf = function (array $rows, ?DateRange $range = null): MovementBatch {
        Http::fake(['https://hb.cetelem.pt/api/contract/99990000004321/movements/1' => Http::response(['movements' => $rows, 'pages' => 1], 200)]);

        return ($this->cetelem)()->movements($this->session, $this->card, $range ?? $this->range);
    };

    /**
     * What the provider makes of the rows, as [id, date] pairs.
     *
     * @param  list<mixed>  $rows
     * @return list<array{?string, string}>
     */
    $this->datesOf = fn (array $rows, ?DateRange $range = null): array => array_map(
        fn (Movement $movement): array => [$movement->id, $movement->date],
        ($this->movementsOf)($rows, $range)->movements,
    );
});

afterEach(function () {
    unsetEnvironment();
    putenv('CETELEM_USERNAME');
    putenv('CETELEM_PASSWORD');
});

/**
 * A posted card movement: 2026-09-30 23:00 UTC, which is the first of October in Lisbon.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cetelemRow(array $overrides = []): array
{
    return array_replace([
        'label' => 'Utilização: Loja Exemplo',
        'transactionDate' => 1790809200000,
        'valueDate' => 1790809200000,
        'transactionAmount' => '-12,34€',
        'transactionId' => '20261001000000000001',
        'paymentTypeDescription' => 'Compra',
    ], $overrides);
}

/**
 * Answers the first login step, then the password step with $status and
 * $body, then sends the code.
 *
 * @param  array<string, mixed>  $body
 */
function fakeCetelemLogin(int $status = 200, array $body = ['hash' => 'h2', 'maskedCellNumber' => '*****123']): void
{
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::sequence()
            ->push(['hash' => 'h1', 'captchaRequired' => false], 200)
            ->push($body, $status),
        'https://hb.cetelem.pt/api/auth/users/otp:send' => Http::response([], 200),
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['jwt' => 'jwt-1'], 200),
    ]);
}

/**
 * Someone at a terminal, with the Cetelem credentials in the environment,
 * so only the code is typed.
 */
function cetelemAtTerminal(): void
{
    unsetEnvironment();
    putenv('CETELEM_USERNAME=000000000');
    putenv('CETELEM_PASSWORD=synthetic-password');
    terminal(true);
}

function cetelemCodeSends(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'otp:send'))->count();
}

it('asks for a code on every login and has no history limit', function () {
    expect(($this->cetelem)()->info())->toEqual(new ProviderInfo('cetelem', 'Cetelem', CodePolicy::EveryLogin, null));
});

it('is registered right after universo', function () {
    expect(array_slice(app(ProviderRegistry::class)->names(), 0, 4))->toBe(['demo', 'coverflex', 'universo', 'cetelem']);
});

it('keeps the hash the code is checked against in the pending login', function () {
    fakeCetelemLogin();

    expect(($this->cetelem)()->login($this->credentials))->toEqual(new PendingLogin('cetelem', ['hash' => 'h2']))
        ->and(cetelemCodeSends())->toBe(1);
});

it('never puts the password, its hash or the username in the pending login', function () {
    fakeCetelemLogin();

    $stored = json_encode(($this->cetelem)()->login($this->credentials)->toArray());

    expect($stored)
        ->not->toContain('synthetic-password')
        ->not->toContain(hash('sha256', 'synthetic-password'))
        ->not->toContain('000000000');
});

it('stops when Cetelem says the password has expired, without sending a code', function (int $status) {
    fakeCetelemLogin($status, ['code' => 'SEC018', 'hash' => 'h', 'maskedCellNumber' => '*****123']);

    expect(fn () => ($this->cetelem)()->login($this->credentials))
        ->toThrow(PasswordExpired::class, 'Cetelem says the password has expired. Change it at hb.cetelem.pt, then run again.');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'otp:send'));
})->with([200, 400, 401, 403, 500]);

it('sends the code with the hash and keeps the token in the session', function () {
    fakeCetelemLogin();

    expect(($this->cetelem)()->completeLogin($this->credentials, $this->pending, '123456'))->toEqual(new Session('cetelem', ['jwt' => 'jwt-1']));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'otp:validate')
        && $request->data() === ['otp' => '123456', 'hash' => 'h2']);
});

it('completes a login restored from its array in another process', function () {
    fakeCetelemLogin();

    $stored = json_encode(($this->cetelem)()->login($this->credentials)->toArray());
    $session = ($this->cetelem)()->completeLogin($this->credentials, PendingLogin::fromArray(json_decode($stored, true)), '123456');

    expect($session)->toEqual(new Session('cetelem', ['jwt' => 'jwt-1']));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'otp:validate')
        && $request->data()['hash'] === 'h2');
});

it('ends a code Cetelem refuses with CodeRejected, without trying again', function () {
    Http::fake(['https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['message' => 'invalid'], 400)]);

    expect(fn () => ($this->cetelem)()->completeLogin($this->credentials, $this->pending, '000000'))
        ->toThrow(CodeRejected::class, 'Cetelem did not accept the code.');

    Http::assertSentCount(1);
});

it('refuses a pending login that lost its hash, before sending anything', function (array $state) {
    Http::fake();

    expect(fn () => ($this->cetelem)()->completeLogin($this->credentials, new PendingLogin('cetelem', $state), '123456'))
        ->toThrow(LogicException::class);

    Http::assertNothingSent();
})->with([
    'no state' => [[]],
    'empty hash' => [['hash' => '']],
]);

it('labels each contract with its card name and the last 4 digits of its number', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/cards' => Http::response([
            ['contractNumber' => '99990000004321', 'insignia' => 'CETELEM', 'prodAlpha' => 'CTLM'],
            ['contractNumber' => '0000000000008765', 'insignia' => 'EXEMPLO GO', 'prodAlpha' => 'EGO'],
        ], 200),
    ]);

    expect(($this->cetelem)()->accounts($this->session))->toEqual([
        new Account('99990000004321', 'CETELEM …4321'),
        new Account('0000000000008765', 'EXEMPLO GO …8765'),
    ]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer jwt-1'));
});

it('maps a movement', function () {
    expect(($this->movementsOf)([cetelemRow()])->movements[0]->toArray())->toBe([
        'provider' => 'cetelem',
        'account' => 'CETELEM …4321',
        'date' => '2026-10-01',
        'description' => 'Loja Exemplo',
        'details' => 'Compra',
        'amount' => '-12.34',
        'currency' => 'EUR',
        'settled' => true,
        'id' => '20261001000000000001',
    ]);
});

it('marks a movement settled only once Cetelem has posted it, and keeps a hold as not settled', function (string|int $transactionId, bool $settled) {
    $movements = ($this->movementsOf)([cetelemRow(['transactionId' => $transactionId])])->movements;

    expect($movements)->toHaveCount(1)
        ->and($movements[0]->id)->toBe((string) $transactionId)
        ->and($movements[0]->settled)->toBe($settled);
})->with([
    'a posted purchase' => ['20261001093015000001', true],
    'a posted payment' => ['20261102000000000002', true],
    'a hold starting BL' => ['BL000011112222', false],
    'a hold starting BM' => ['BM000033334444', false],
    'a hold of 14 digits' => ['00001234567890', false],
    '20 digits not starting with 20' => ['21261001093015000001', false],
    '19 digits starting with 20' => ['2026100109301500000', false],
    '21 digits starting with 20' => ['202610010930150000011', false],
    'a posted id and a line break' => ["20261001093015000001\n", false],
    'a number' => [123456, false],
]);

it('reads the amount with a comma as the decimal mark', function (string $transactionAmount, string $amount) {
    expect(($this->movementsOf)([cetelemRow(['transactionAmount' => $transactionAmount])])->movements[0]->amount)->toBe($amount);
})->with([
    'thousands' => ['-1.234,56€', '-1234.56'],
    'a payment in' => ['4,19€', '4.19'],
    'a space before the euro sign' => ['-12,34 €', '-12.34'],
    'a no-break space before the euro sign' => ["-12,34\u{00A0}€", '-12.34'],
    'whole euros' => ['-7€', '-7.00'],
]);

it('cleans the label up into the description', function (string $label, string $description) {
    expect(($this->movementsOf)([cetelemRow(['label' => $label])])->movements[0]->description)->toBe($description);
})->with([
    'a use' => ['Utilização: Loja Exemplo', 'Loja Exemplo'],
    'extra spaces' => ['Utilização:   Loja  Exemplo', 'Loja Exemplo'],
    'a named use' => ['Utilização Fim Mês: Outra Loja', 'Outra Loja'],
    'no prefix' => ['Pagamento recebido', 'Pagamento recebido'],
    'nothing after the prefix' => ['Utilização:', 'Utilização:'],
    'no label' => ['', 'Cetelem'],
]);

it('sets details to null when there is no payment type', function (array $row) {
    expect(($this->movementsOf)([$row])->movements[0]->details)->toBeNull();
})->with([
    'empty type' => [fn () => cetelemRow(['paymentTypeDescription' => ''])],
    'no type' => [fn () => array_diff_key(cetelemRow(), ['paymentTypeDescription' => 1])],
]);

it('dates a movement by its Lisbon day and filters the range by it', function () {
    $endingSeptember30 = new DateRange(CarbonImmutable::parse('2026-09-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-09-30', 'Europe/Lisbon'));
    $startingOctober1 = new DateRange(CarbonImmutable::parse('2026-10-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-20', 'Europe/Lisbon'));

    expect(($this->datesOf)([cetelemRow()], $endingSeptember30))->toBe([])
        ->and(($this->datesOf)([cetelemRow()], $startingOctober1))->toBe([['20261001000000000001', '2026-10-01']]);
});

it('leaves out movements dated outside the range', function () {
    $range = new DateRange(CarbonImmutable::parse('2026-10-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-31', 'Europe/Lisbon'));

    expect(($this->datesOf)([
        cetelemRow(['transactionId' => '4', 'transactionDate' => CarbonImmutable::parse('2026-11-01 00:00', 'Europe/Lisbon')->getTimestampMs()]),
        cetelemRow(['transactionId' => '3', 'transactionDate' => CarbonImmutable::parse('2026-10-31 23:59', 'Europe/Lisbon')->getTimestampMs()]),
        cetelemRow(['transactionId' => '2', 'transactionDate' => CarbonImmutable::parse('2026-10-01 00:00', 'Europe/Lisbon')->getTimestampMs()]),
        cetelemRow(['transactionId' => '1', 'transactionDate' => CarbonImmutable::parse('2026-09-30 23:59', 'Europe/Lisbon')->getTimestampMs()]),
    ], $range))->toBe([
        ['3', '2026-10-31'],
        ['2', '2026-10-01'],
    ]);
});

it('stops paging once a page reaches back before the start of the range', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/99990000004321/movements/1' => Http::response([
            'movements' => [
                cetelemRow(['transactionId' => 'inside', 'transactionDate' => CarbonImmutable::parse('2026-09-01 00:00', 'Europe/Lisbon')->getTimestampMs()]),
                cetelemRow(['transactionId' => 'before', 'transactionDate' => CarbonImmutable::parse('2026-08-31 23:59', 'Europe/Lisbon')->getTimestampMs()]),
            ],
            'pages' => 3,
        ], 200),
    ]);

    $batch = ($this->cetelem)()->movements($this->session, $this->card, $this->range);

    expect(array_map(fn (Movement $movement): ?string => $movement->id, $batch->movements))->toBe(['inside'])
        ->and($batch->unfetchedBefore)->toBeNull();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer jwt-1'));
});

it('fails on a movement it cannot read, without naming the contract', function (Closure $break) {
    $row = cetelemRow();
    $break($row);

    expect(fn () => ($this->movementsOf)([$row]))
        ->toThrow(fn (ProviderResponseChanged $e) => expect($e->getMessage())
            ->toBe('a movement has no readable id, date or amount.')
            ->not->toContain('4321'));
})->with([
    'not an object' => [function (mixed &$row): void {
        $row = 'movement';
    }],
    'no id' => [function (array &$row): void {
        unset($row['transactionId']);
    }],
    'empty id' => [function (array &$row): void {
        $row['transactionId'] = '';
    }],
    'no date' => [function (array &$row): void {
        unset($row['transactionDate']);
    }],
    'bad date' => [function (array &$row): void {
        $row['transactionDate'] = 'soon';
    }],
    'no amount' => [function (array &$row): void {
        unset($row['transactionAmount']);
    }],
    'amount as a number' => [function (array &$row): void {
        $row['transactionAmount'] = -12.34;
    }],
    'text amount' => [function (array &$row): void {
        $row['transactionAmount'] = 'n/a';
    }],
    'empty amount' => [function (array &$row): void {
        $row['transactionAmount'] = '€';
    }],
    'two decimal marks' => [function (array &$row): void {
        $row['transactionAmount'] = '-1,234,56€';
    }],
    'three decimal places' => [function (array &$row): void {
        $row['transactionAmount'] = '-1,234€';
    }],
]);

it('refuses a session that holds no token', function () {
    expect(fn () => ($this->cetelem)()->movements(new Session('cetelem', []), $this->card, $this->range))
        ->toThrow(LogicException::class)
        ->and(fn () => ($this->cetelem)()->accounts(new Session('cetelem', [])))
        ->toThrow(LogicException::class);
});

it('ends a wrong code at the command with one line and exit code 1, trying the hash once', function () {
    cetelemAtTerminal();
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::sequence()
            ->push(['hash' => 'h1', 'captchaRequired' => false], 200)
            ->push(['hash' => 'h2', 'maskedCellNumber' => '*****123'], 200),
        'https://hb.cetelem.pt/api/auth/users/otp:send' => Http::response([], 200),
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['message' => 'invalid'], 400),
    ]);

    $this->artisan('export', ['provider' => 'cetelem'])
        ->expectsQuestion('Code for Cetelem', '000000')
        ->expectsOutput('Cetelem: Cetelem did not accept the code.')
        ->assertExitCode(1)
        ->run();

    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'otp:validate')))->toHaveCount(1);
});

it('stops the command when the password has expired, without asking for a code', function () {
    cetelemAtTerminal();
    fakeCetelemLogin(200, ['code' => 'SEC018', 'hash' => 'h', 'maskedCellNumber' => '*****123']);

    $this->artisan('export', ['provider' => 'cetelem'])
        ->expectsOutput('Cetelem: Cetelem says the password has expired. Change it at hb.cetelem.pt, then run again.')
        ->assertExitCode(1)
        ->run();

    expect(cetelemCodeSends())->toBe(0);
});

it('marks every parameter carrying a secret as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [CetelemProvider::class, 'login', 'credentials'],
    'complete login credentials' => [CetelemProvider::class, 'completeLogin', 'credentials'],
    'complete login hash' => [CetelemProvider::class, 'completeLogin', 'pending'],
    'complete login code' => [CetelemProvider::class, 'completeLogin', 'code'],
    'accounts session' => [CetelemProvider::class, 'accounts', 'session'],
    'movements session' => [CetelemProvider::class, 'movements', 'session'],
    'session token' => [CetelemProvider::class, 'jwt', 'session'],
    'start credentials' => [CetelemAuthService::class, 'startLogin', 'credentials'],
    'complete hash' => [CetelemAuthService::class, 'completeLogin', 'hash'],
    'complete code' => [CetelemAuthService::class, 'completeLogin', 'otp'],
    'response holding a login hash' => [CetelemAuthService::class, 'failOnRejection', 'response'],
    'response giving the login hash' => [CetelemAuthService::class, 'hashFrom', 'response'],
    'api token' => [AbstractCetelemService::class, 'api', 'jwt'],
    'resolve token' => [CetelemContractResolver::class, 'resolve', 'jwt'],
    'fetch token' => [CetelemMovementService::class, 'fetch', 'jwt'],
]);
