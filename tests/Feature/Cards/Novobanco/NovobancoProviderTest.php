<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\LoginNotApproved;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Novobanco\NovobancoMovementService;
use App\Cards\Providers\Novobanco\NovobancoProvider;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config()->set('extrato.providers.novobanco.base_url', 'https://sec.novobanco.pt');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-26 10:00:00.250', 'UTC'));
    Sleep::fake(syncWithCarbon: true);

    $this->credentials = new Credentials('synthetic-username', '246810');
    $this->novobanco = fn (): Provider => app(ProviderRegistry::class)->make('novobanco', new NullStateStore);

    $jar = new CookieJar;
    $jar->setCookie(new SetCookie(['Name' => 'SYNTHETIC_AUTH', 'Value' => 'auth-cookie-3', 'Domain' => 'sec.novobanco.pt', 'Path' => '/']));
    $this->session = new Session('novobanco', ['cookies' => $jar]);
    $this->card = new Account('synthetic+card/1=', 'Card …1234');
    $this->range = new DateRange(CarbonImmutable::parse('2026-12-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-20', 'Europe/Lisbon'));

    /**
     * Serves the pages as the card's movements and returns the batch the
     * provider makes of them.
     *
     * @param  list<array<string, mixed>>  $pages
     */
    $this->movementsOf = function (array $pages, ?DateRange $range = null): MovementBatch {
        fakeNovobancoMovements($pages);

        return ($this->novobanco)()->movements($this->session, $this->card, $range ?? $this->range);
    };

    /**
     * The batch the provider makes of the rows, served as one last page.
     *
     * @param  list<mixed>  $rows
     */
    $this->rowsOf = fn (array $rows, ?DateRange $range = null): MovementBatch => ($this->movementsOf)([novobancoLastPage($rows)], $range);
});

afterEach(function () {
    unsetEnvironment();
    putenv('NOVOBANCO_USERNAME');
    putenv('NOVOBANCO_PASSWORD');
});

/**
 * A page of movements after which the listing ends.
 *
 * @param  list<mixed>  $rows
 * @return array<string, mixed>
 */
function novobancoLastPage(array $rows): array
{
    return ['movimentos' => $rows, 'comSCA' => false, 'numExtPaginacao' => 0, 'numMovPaginacao' => 0];
}

/**
 * A page of movements whose next one needs a second approval in the app.
 *
 * @param  list<mixed>  $rows
 * @return array<string, mixed>
 */
function novobancoPageBeforeApproval(array $rows): array
{
    return ['movimentos' => $rows, 'comSCA' => true, 'numExtPaginacao' => 1, 'numMovPaginacao' => 20];
}

/**
 * Fakes the cards Novobanco lists.
 *
 * @param  list<array<string, mixed>>  $cards
 */
function fakeNovobancoCards(array $cards): void
{
    fakeNovobancoMovements([], Http::response(['data' => ['cartoes' => $cards]]));
}

function novobancoAtTerminal(): void
{
    unsetEnvironment();
    putenv('NOVOBANCO_USERNAME=synthetic-username');
    putenv('NOVOBANCO_PASSWORD=246810');
    terminal(false);
}

/**
 * The value of a cookie in a session, or null when it has none.
 */
function novobancoCookie(Session $session, string $name): ?string
{
    $jar = $session->data['cookies'] ?? null;

    return $jar instanceof CookieJar ? $jar->getCookieByName($name)?->getValue() : null;
}

it('has every login approved in the app, with no code and no history limit', function () {
    expect(($this->novobanco)()->info())->toEqual(new ProviderInfo('novobanco', 'Novobanco', CodePolicy::AppApproval, null));
});

it('is registered right after cetelem', function () {
    expect(app(ProviderRegistry::class)->names())->toBe(['demo', 'coverflex', 'universo', 'cetelem', 'novobanco']);
});

it('logs in up to the approval in the app, and keeps what finishing it needs as strings', function () {
    fakeNovobancoLogin();

    $pending = ($this->novobanco)()->login($this->credentials);

    expect($pending->provider)->toBe('novobanco')
        ->and($pending->sentTo)->toBeNull()
        ->and(array_keys($pending->state))->toBe(['cookies', 'push_token', 'handler_path', 'challenge_url', 'challenge_fields'])
        ->and($pending->state['push_token'])->toBe('push-token-1')
        ->and($pending->state['handler_path'])->toBe('/web/PTPW3/Handlers/Push.ashx?op=estado')
        ->and($pending->state['challenge_url'])->toBe('https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge')
        ->and($pending->state['cookies'])->toContain('session-cookie-1')->toContain('login-cookie-2')
        ->and(json_decode($pending->state['challenge_fields'], true))->toMatchArray(['__VIEWSTATE' => 'viewstate-challenge'])
        ->and(Http::recorded())->toHaveCount(6);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/Push.ashx'));
    Sleep::assertNeverSlept();
});

it('never puts the PIN, the username or the nx it sent in the pending login', function () {
    fakeNovobancoLogin();

    $stored = json_encode(($this->novobanco)()->login($this->credentials)->toArray());
    $sent = Http::recorded(fn (Request $request): bool => array_key_exists('nx', novobancoFormFields($request)));
    $nx = novobancoFormFields($sent->sole()[0])['nx'];

    expect($nx)->toStartWith('7')
        ->and($stored)
        ->not->toContain('246810')
        ->not->toContain('synthetic-username')
        ->not->toContain($nx)
        ->not->toContain(substr($nx, 1));
});

it('waits for the approval in the app, ignoring the code, and keeps the cookie jar in the session', function (string $code) {
    fakeNovobancoLogin(approvals: [1, 1, 3]);
    $provider = ($this->novobanco)();

    $session = $provider->completeLogin($this->credentials, $provider->login($this->credentials), $code);

    expect($session->provider)->toBe('novobanco')
        ->and(array_keys($session->data))->toBe(['cookies'])
        ->and(novobancoCookie($session, 'SYNTHETIC_AUTH'))->toBe('auth-cookie-3')
        ->and(novobancoCookie($session, 'ASP.NET_SessionId'))->toBe('session-cookie-1')
        ->and(Http::recorded())->toHaveCount(13);

    Sleep::assertSleptTimes(2);
    Http::assertNotSent(fn (Request $request): bool => $code !== '' && (str_contains($request->url(), $code) || str_contains($request->body(), $code)));
})->with([
    'no code' => [''],
    'a code all the same' => ['999999'],
]);

it('completes a login restored from its array in another process, cookies included', function () {
    fakeNovobancoLogin();

    $stored = json_encode(($this->novobanco)()->login($this->credentials)->toArray());
    $restored = PendingLogin::fromArray(json_decode($stored, true));
    $session = ($this->novobanco)()->completeLogin($this->credentials, $restored, '');
    $poll = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/Push.ashx'))->first()[0];

    expect($poll->header('Cookie')[0] ?? '')->toContain('ASP.NET_SessionId=session-cookie-1')->toContain('SYNTHETIC_LOGIN=login-cookie-2')
        ->and(novobancoCookie($session, 'SYNTHETIC_AUTH'))->toBe('auth-cookie-3');
});

it('counts the 90 seconds from completeLogin(), however long ago login() was', function () {
    fakeNovobancoLogin(['push' => Http::response(['Estado' => 1, 'SegundosRestantes' => 60])]);
    $pending = ($this->novobanco)()->login($this->credentials);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));

    expect(fn () => ($this->novobanco)()->completeLogin($this->credentials, $pending, ''))
        ->toThrow(LoginNotApproved::class, 'the login was not approved in the app within 90 seconds.');

    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/Push.ashx')))->toHaveCount(19);
});

it('refuses a pending login whose state is not one login() made, before sending anything', function (Closure $break) {
    fakeNovobancoLogin();
    $state = $break(($this->novobanco)()->login($this->credentials)->state);
    $sent = Http::recorded()->count();

    expect(fn () => ($this->novobanco)()->completeLogin($this->credentials, new PendingLogin('novobanco', $state), ''))
        ->toThrow(LogicException::class)
        ->and(Http::recorded()->count())->toBe($sent);
})->with([
    'no state' => [fn (array $state): array => []],
    'no cookies' => [fn (array $state): array => array_diff_key($state, ['cookies' => true])],
    'cookies that are not JSON' => [fn (array $state): array => ['cookies' => 'not json'] + $state],
    'no push token' => [fn (array $state): array => array_diff_key($state, ['push_token' => true])],
    'challenge fields that are not an object' => [fn (array $state): array => ['challenge_fields' => '["a"]'] + $state],
    'a handler on another host' => [fn (array $state): array => ['handler_path' => 'https://elsewhere.test/web/PTPW3/Handlers/Push.ashx?op=estado'] + $state],
    'a challenge page outside /web/' => [fn (array $state): array => ['challenge_url' => 'https://sec.novobanco.pt/elsewhere/LoginDesafio.aspx'] + $state],
]);

it('labels each card by the last 4 digits of its number, and numbers repeats', function (array $numbers, array $labels) {
    fakeNovobancoCards(array_map(
        fn (int $index, mixed $number): array => ['uniqueId' => "synthetic+card/{$index}=", ...($number === false ? [] : ['numeroCartao' => $number])],
        array_keys($numbers),
        $numbers,
    ));

    $accounts = ($this->novobanco)()->accounts($this->session);

    expect(array_map(fn (Account $account): string => $account->label, $accounts))->toBe($labels)
        ->and(array_map(fn (Account $account): string => $account->id, $accounts))->toBe(array_map(fn (int $index): string => "synthetic+card/{$index}=", array_keys($numbers)));
})->with([
    'a masked number' => [['4000 **** **** 1234'], ['Card …1234']],
    'a number masked without spaces' => [['************5678'], ['Card …5678']],
    'a number that ends in a space' => [['4000 **** **** 1234 '], ['Card …1234']],
    'a number that does not end in 4 digits' => [['4000 **** **** ***4'], ['Card']],
    'no number' => [[false], ['Card']],
    'a number that is not text' => [[4000000000001234], ['Card']],
    'two cards' => [['4000 **** **** 1234', '4000 **** **** 5678'], ['Card …1234', 'Card …5678']],
    'two cards with the same last digits' => [['4000 **** **** 1234', '5000 **** **** 1234'], ['Card …1234', 'Card 2 …1234']],
    'three cards without a number' => [[false, null, false], ['Card', 'Card 2', 'Card 3']],
    'repeats counted apart' => [['4000 **** **** 1234', false, '5000 **** **** 1234', false], ['Card …1234', 'Card', 'Card 2 …1234', 'Card 2']],
]);

it('finds a card by the last 4 digits of its number, though its id is opaque', function () {
    fakeNovobancoCards([
        ['uniqueId' => 'synthetic+card/1=', 'numeroCartao' => '4000 **** **** 1234'],
        ['uniqueId' => 'synthetic+card/2=', 'numeroCartao' => '5000 **** **** 1234'],
        ['uniqueId' => 'synthetic+card/3=', 'numeroCartao' => '6000 **** **** 5678'],
    ]);

    $found = array_filter(($this->novobanco)()->accounts($this->session), fn (Account $account): bool => $account->matches('5678'));

    expect(array_values($found))->toEqual([new Account('synthetic+card/3=', 'Card …5678')]);
});

it('maps a movement', function () {
    expect(($this->rowsOf)([novobancoMovement()])->movements)->toEqual([new Movement(
        provider: 'novobanco',
        account: 'Card …1234',
        date: '2026-12-05',
        description: 'LOJA EXEMPLO',
        details: null,
        amount: '-12.40',
        currency: 'EUR',
        settled: true,
        id: '101',
    )]);
});

it('reads the amount in euros to the exact cent', function (int|float $montante, string $amount) {
    expect(($this->rowsOf)([novobancoMovement(['montante' => $montante])])->movements[0]->amount)->toBe($amount);
})->with([
    'a purchase' => [-12.4, '-12.40'],
    'a refund' => [5.5, '5.50'],
    'cents only' => [-0.07, '-0.07'],
    'cents a float cannot hold exactly' => [-19.99, '-19.99'],
    'a sum a float cannot hold exactly' => [0.1 + 0.2, '0.30'],
    'whole euros' => [1500, '1500.00'],
    'zero' => [0, '0.00'],
    'thousands' => [-123456.78, '-123456.78'],
]);

it('takes the merchant from a fixed-width description, and a shorter one whole', function (string $descMovimento, string $description) {
    expect(($this->rowsOf)([novobancoMovement(['descMovimento' => $descMovimento])])->movements[0]->description)->toBe($description);
})->with([
    'fixed width' => ['LOJA EXEMPLO             LISBOA      PRT', 'LOJA EXEMPLO'],
    'a merchant that fills its 25 characters' => ['MERCADO DO BAIRRO EXEMPLOPORTO       PRT', 'MERCADO DO BAIRRO EXEMPLO'],
    'exactly 37 characters' => [str_pad('CAFE EXEMPLO', 25).'LISBOA   PRT', 'CAFE EXEMPLO'],
    'one short of fixed width' => ['TRANSFERENCIA   DE   CONTA EXEMPLO X', 'TRANSFERENCIA DE CONTA EXEMPLO X'],
    'short' => ['  PAGAMENTO   EXEMPLO ', 'PAGAMENTO EXEMPLO'],
    'accented, counted in characters' => ['PADARIA SÃO JOÃO EXEMPLO COIMBRA     PRT', 'PADARIA SÃO JOÃO EXEMPLO'],
    'blank' => ['   ', 'Novobanco'],
    'blank merchant in a fixed width' => [str_repeat(' ', 25).'LISBOA      PRT', 'Novobanco'],
]);

it('dates a movement by its Lisbon day and keeps only the days in the range', function () {
    $batch = ($this->rowsOf)([
        novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-12-21T00:00:00']),
        novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-12-20T23:59:59']),
        novobancoMovement(['numeroMovimento' => 3, 'dataMovimento' => '2026-12-01T00:00:00']),
        novobancoMovement(['numeroMovimento' => 4, 'dataMovimento' => '2026-11-30T23:59:59']),
    ]);

    expect(array_map(fn (Movement $movement): array => [$movement->id, $movement->date], $batch->movements))
        ->toBe([['2', '2026-12-20'], ['3', '2026-12-01']]);
});

it('lists the movements of the card the account names', function () {
    ($this->rowsOf)([novobancoMovement()]);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/movimentos-cartao-credito')
        && $request['uniqueId'] === 'synthetic+card/1='
        && $request['numMovPaginacao'] === 0);
});

it('says nothing was left unread when the listing ended', function () {
    $batch = ($this->rowsOf)([novobancoMovement()]);

    expect($batch->unfetchedBefore)->toBeNull()
        ->and($batch->partial)->toBeFalse();
});

it('says the days before the newest of the last page read may be missing when the listing stopped for a second approval', function () {
    $batch = ($this->movementsOf)([novobancoPageBeforeApproval([
        novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-12-10T00:00:00']),
        novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-12-12T00:00:00']),
        novobancoMovement(['numeroMovimento' => 3, 'dataMovimento' => '2026-12-03T00:00:00']),
    ])]);

    expect($batch->unfetchedBefore?->toDateString())->toBe('2026-12-12')
        ->and($batch->unfetchedBefore?->timezoneName)->toBe('Europe/Lisbon')
        ->and($batch->partial)->toBeTrue()
        ->and($batch->movements)->toHaveCount(3);
});

it('says at most the last day of the range may be missing, however new the last page read', function () {
    $batch = ($this->movementsOf)([novobancoPageBeforeApproval([
        novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-12-24T00:00:00']),
        novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-12-18T00:00:00']),
    ])]);

    expect($batch->unfetchedBefore?->toDateString())->toBe('2026-12-20')
        ->and($batch->partial)->toBeTrue()
        ->and(array_map(fn (Movement $movement): ?string => $movement->id, $batch->movements))->toBe(['2']);
});

it('takes the newest day from the last page that had rows, when the listing stopped on one without', function () {
    $batch = ($this->movementsOf)([
        ['movimentos' => [novobancoMovement(['dataMovimento' => '2026-12-15T00:00:00'])], 'comSCA' => false, 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['comSCA' => true, 'numExtPaginacao' => 1, 'numMovPaginacao' => 40],
    ]);

    expect($batch->unfetchedBefore?->toDateString())->toBe('2026-12-15')
        ->and($batch->partial)->toBeTrue();
});

it('fails on a movement it cannot read', function (Closure $break, string $message) {
    $row = novobancoMovement();
    $break($row);

    expect(fn () => ($this->rowsOf)([$row]))->toThrow(ProviderResponseChanged::class, $message);
})->with([
    'no number' => [function (array &$row): void {
        unset($row['numeroMovimento']);
    }, 'a movement has no readable number, description or amount.'],
    'a number as text' => [function (array &$row): void {
        $row['numeroMovimento'] = '101';
    }, 'a movement has no readable number, description or amount.'],
    'no description' => [function (array &$row): void {
        unset($row['descMovimento']);
    }, 'a movement has no readable number, description or amount.'],
    'a description that is not text' => [function (array &$row): void {
        $row['descMovimento'] = 12;
    }, 'a movement has no readable number, description or amount.'],
    'no amount' => [function (array &$row): void {
        unset($row['montante']);
    }, 'a movement has no readable number, description or amount.'],
    'an amount as text' => [function (array &$row): void {
        $row['montante'] = '-12.40';
    }, 'a movement has no readable number, description or amount.'],
    'an amount in fractions of a cent' => [function (array &$row): void {
        $row['montante'] = -12.345;
    }, 'a movement has no readable number, description or amount.'],
    'an amount too large for cents' => [function (array &$row): void {
        $row['montante'] = 1.0e20;
    }, 'a movement has no readable number, description or amount.'],
    'no date' => [function (array &$row): void {
        unset($row['dataMovimento']);
    }, 'a movement has no readable date.'],
    'another currency' => [function (array &$row): void {
        $row['moeda'] = 'USD';
    }, 'a movement is not in euros.'],
    'no currency' => [function (array &$row): void {
        unset($row['moeda']);
    }, 'a movement is not in euros.'],
]);

it('fails on a movement it cannot read even outside the range', function () {
    expect(fn () => ($this->rowsOf)([novobancoMovement(['dataMovimento' => '2026-11-15T00:00:00', 'moeda' => 'USD'])]))
        ->toThrow(ProviderResponseChanged::class, 'a movement is not in euros.');
});

it('refuses a session that holds no cookie jar', function (array $data) {
    Http::fake();

    expect(fn () => ($this->novobanco)()->movements(new Session('novobanco', $data), $this->card, $this->range))
        ->toThrow(LogicException::class)
        ->and(fn () => ($this->novobanco)()->accounts(new Session('novobanco', $data)))
        ->toThrow(LogicException::class);

    Http::assertNothingSent();
})->with([
    'nothing' => [[]],
    'cookies as text' => [['cookies' => 'SYNTHETIC_AUTH=auth-cookie-3']],
]);

it('asks for the approval on standard error and exports, with no terminal', function () {
    novobancoAtTerminal();
    fakeNovobancoLogin();
    fakeNovobancoMovements([novobancoLastPage([novobancoMovement()])]);

    $tester = runCommand('export', ['provider' => 'novobanco', '--from' => '2026-12-01', '--to' => '2026-12-20']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toBe("Approve the login in the Novobanco app within 90 seconds.\n")
        ->and($tester->getDisplay())->toBe(
            "provider,account,date,description,details,amount,currency,settled,id\r\n"
            ."novobanco,\"Card …1234\",2026-12-05,\"LOJA EXEMPLO\",,-12.40,EUR,true,101\r\n",
        );
});

it('warns at the command that movements before a day may be missing when the listing stopped for a second approval', function () {
    novobancoAtTerminal();
    fakeNovobancoLogin();
    fakeNovobancoMovements([novobancoPageBeforeApproval([novobancoMovement(['dataMovimento' => '2026-12-10T00:00:00'])])]);

    $tester = runCommand('export', ['provider' => 'novobanco', '--from' => '2026-12-01', '--to' => '2026-12-20']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toBe(
            "Approve the login in the Novobanco app within 90 seconds.\n"
            ."Warning: Novobanco: movements before 2026-12-10 may be missing, as listing them needs a second approval in the app.\n",
        );
});

it('ends a login not approved in the app with one line and exit code 1, sending the PIN once', function (array $approvals, string $message) {
    novobancoAtTerminal();
    fakeNovobancoLogin(approvals: $approvals);

    $tester = runCommand('export', ['provider' => 'novobanco']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Approve the login in the Novobanco app within 90 seconds.\nNovobanco: {$message}\n")
        ->and(Http::recorded(fn (Request $request): bool => array_key_exists('nx', novobancoFormFields($request))))->toHaveCount(1);
})->with([
    'refused' => [[1, 2], 'the login was refused in the app.'],
    'expired' => [[4], 'the approval in the app expired.'],
]);

it('ends a PIN that is not 6 digits at the command before sending anything', function () {
    novobancoAtTerminal();
    putenv('NOVOBANCO_PASSWORD=24681');
    Http::fake();

    $tester = runCommand('export', ['provider' => 'novobanco']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toBe("Novobanco: the password must be the 6-digit PIN.\n");

    Http::assertNothingSent();
});

it('marks every parameter carrying a secret, a session or a cookie jar as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [NovobancoProvider::class, 'login', 'credentials'],
    'complete login credentials' => [NovobancoProvider::class, 'completeLogin', 'credentials'],
    'complete login pending login' => [NovobancoProvider::class, 'completeLogin', 'pending'],
    'complete login code' => [NovobancoProvider::class, 'completeLogin', 'code'],
    'accounts session' => [NovobancoProvider::class, 'accounts', 'session'],
    'movements session' => [NovobancoProvider::class, 'movements', 'session'],
    'session cookie jar' => [NovobancoProvider::class, 'jar', 'session'],
    'cards cookie jar' => [NovobancoMovementService::class, 'cards', 'jar'],
    'fetch cookie jar' => [NovobancoMovementService::class, 'fetch', 'jar'],
    'json cookie jar' => [NovobancoMovementService::class, 'json', 'jar'],
]);
