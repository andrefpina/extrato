<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Unibanco\AbstractUnibancoService;
use App\Cards\Providers\Unibanco\UnibancoAuthService;
use App\Cards\Providers\Unibanco\UnibancoMovementService;
use App\Cards\Providers\Unibanco\UnibancoPageParser;
use App\Cards\Providers\Unibanco\UnibancoProvider;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.unibanco.base_url', 'https://homebanking.unibanco.pt');

    $this->unibanco = app(ProviderRegistry::class)->make('unibanco', new NullStateStore);
    $this->session = new Session('unibanco', ['jar' => new CookieJar]);
    $this->card = new Account('card-1', 'Unibanco card');
    $this->range = new DateRange(CarbonImmutable::parse('2026-09-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-10-20', 'Europe/Lisbon'));

    /**
     * Serves the rows as the movements search page and returns what the
     * provider makes of them.
     *
     * @param  list<array<string, string>>  $rows
     * @return list<Movement>
     */
    $this->movementsOf = function (array $rows): array {
        Http::fake(['https://homebanking.unibanco.pt/SearchMovements/DoSearch*' => Http::response(unibancoSearchPage($rows), 200)]);

        return $this->unibanco->movements($this->session, $this->card, $this->range)->movements;
    };
});

/**
 * One movement as the search page holds it: a settled debit of 12.34.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function unibancoRow(array $overrides = []): array
{
    return array_merge([
        'Credito' => '',
        'CreditoDouble' => '0',
        'Data' => '20261003',
        'Debito' => '12,34',
        'DebitoDouble' => '1234',
        'Descritivo' => 'Café &  Co ',
        'Tipo' => 'isFirm',
        'targaKey' => 'key-1',
    ], $overrides);
}

/**
 * @param  list<array<string, string>>  $rows
 */
function unibancoSearchPage(array $rows): string
{
    $blocks = array_map(fn (array $row): string => '<div hidden="hidden" movement-data>'
        .implode('', array_map(
            fn (string $name, string $value): string => sprintf('<input type="hidden" name="%s" value="%s" />', htmlspecialchars($name), htmlspecialchars($value)),
            array_keys($row),
            $row,
        ))
        .'</div>', $rows);

    return '<label literal="pesquisa_movimentos_resultado"></label>'.implode('', $blocks);
}

it('never asks for a code and has no known history limit', function () {
    expect($this->unibanco->info())->toEqual(new ProviderInfo('unibanco', 'Unibanco', CodePolicy::Never, null));
});

it('is registered right after the demo', function () {
    expect(array_slice(app(ProviderRegistry::class)->names(), 0, 2))->toBe(['demo', 'unibanco']);
});

it('logs in with the credentials and keeps the cookie jar in the session', function () {
    $fixtures = base_path('tests/Fixtures/unibanco');

    Http::fake(['*' => Http::sequence()
        ->push(file_get_contents("{$fixtures}/home.html"), 200, ['Set-Cookie' => 'ASP.NET_SessionId=s1; path=/'])
        ->push(file_get_contents("{$fixtures}/authorize.html"))
        ->push('{"status":"200"}')
        ->push('', 302, ['Location' => 'https://homebanking.unibanco.pt/HomePublic#id_token=jwt-1'])
        ->push('', 302, ['Location' => '/area-cliente']),
    ]);

    $session = $this->unibanco->login(new Credentials('user@test', 'secret'));

    expect($session)->toBeInstanceOf(Session::class)
        ->and($session->provider)->toBe('unibanco')
        ->and(array_keys($session->data))->toBe(['jar'])
        ->and($session->data['jar'])->toBeInstanceOf(CookieJar::class)
        ->and($session->data['jar']->getCookieByName('ASP.NET_SessionId')?->getValue())->toBe('s1');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['request_type' => 'RESPONSE', 'logonIdentifier' => 'user@test', 'password' => 'secret']);
});

it('refuses to complete a login, since it never asks for a code', function () {
    expect(fn () => $this->unibanco->completeLogin(new Credentials('user@test', 'secret'), new PendingLogin('unibanco', []), '123456'))
        ->toThrow(LogicException::class);
});

it('has the card the client area selects as its one account', function () {
    Http::fake([
        'https://homebanking.unibanco.pt/area-cliente' => Http::response(file_get_contents(base_path('tests/Fixtures/unibanco/area-cliente.html')), 200),
    ]);

    expect($this->unibanco->accounts($this->session))->toEqual([new Account('card-1', 'Unibanco card')]);
});

it('searches the account and range it was given', function () {
    ($this->movementsOf)([]);

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query === ['value' => 'card-1', 'dateMax' => '2026-10-20', 'dateMin' => '2026-09-01', 'keywordFilter' => ''];
    });
});

it('maps a movement', function () {
    expect(($this->movementsOf)([unibancoRow()])[0]->toArray())->toBe([
        'provider' => 'unibanco',
        'account' => 'Unibanco card',
        'date' => '2026-10-03',
        'description' => 'Café & Co',
        'details' => null,
        'amount' => '-12.34',
        'currency' => 'EUR',
        'settled' => true,
        'id' => null,
    ]);
});

it('gives a credit as money in', function () {
    $movements = ($this->movementsOf)([unibancoRow(['CreditoDouble' => '150000', 'DebitoDouble' => '0'])]);

    expect($movements[0]->amount)->toBe('1500.00');
});

it('gives a debit as money out', function () {
    $movements = ($this->movementsOf)([unibancoRow(['CreditoDouble' => '0', 'DebitoDouble' => '1234'])]);

    expect($movements[0]->amount)->toBe('-12.34');
});

it('nets a movement with both a credit and a debit', function () {
    $movements = ($this->movementsOf)([unibancoRow(['CreditoDouble' => '300', 'DebitoDouble' => '1000'])]);

    expect($movements[0]->amount)->toBe('-7.00');
});

it('accepts zero as an amount', function () {
    $movements = ($this->movementsOf)([unibancoRow(['CreditoDouble' => '0', 'DebitoDouble' => '0'])]);

    expect($movements[0]->amount)->toBe('0.00');
});

it('marks a movement that is not firm as not settled', function () {
    $movements = ($this->movementsOf)([unibancoRow(['Tipo' => 'isFirm']), unibancoRow(['Tipo' => 'isPending'])]);

    expect($movements[0]->settled)->toBeTrue()
        ->and($movements[1]->settled)->toBeFalse();
});

it('gives no movement an id, since Unibanco has none', function () {
    $movements = ($this->movementsOf)([unibancoRow(), unibancoRow(['targaKey' => 'key-2'])]);

    expect(array_map(fn (Movement $movement) => $movement->id, $movements))->toBe([null, null]);
});

it('keeps the order and the twins the site lists', function () {
    $movements = ($this->movementsOf)([
        unibancoRow(['Data' => '20261005', 'Descritivo' => 'Second']),
        unibancoRow(),
        unibancoRow(),
    ]);

    expect(array_map(fn (Movement $movement) => [$movement->date, $movement->description], $movements))->toBe([
        ['2026-10-05', 'Second'],
        ['2026-10-03', 'Café & Co'],
        ['2026-10-03', 'Café & Co'],
    ]);
});

it('keeps only the movements dated in the range, whatever the site answers', function () {
    $movements = ($this->movementsOf)([
        unibancoRow(['Data' => '20260831', 'Descritivo' => 'Day before']),
        unibancoRow(['Data' => '20260901', 'Descritivo' => 'First day']),
        unibancoRow(['Data' => '20261020', 'Descritivo' => 'Last day']),
        unibancoRow(['Data' => '20261021', 'Descritivo' => 'Day after']),
    ]);

    expect(array_map(fn (Movement $movement) => [$movement->date, $movement->description], $movements))->toBe([
        ['2026-09-01', 'First day'],
        ['2026-10-20', 'Last day'],
    ]);
});

it('returns no movements for an empty window', function () {
    Http::fake(['https://homebanking.unibanco.pt/SearchMovements/DoSearch*' => Http::response(unibancoSearchPage([]), 200)]);

    $batch = $this->unibanco->movements($this->session, $this->card, $this->range);

    expect($batch->movements)->toBe([])
        ->and($batch->unfetchedBefore)->toBeNull();
});

it('rejects a movement with an unreadable date', function (array $row) {
    ($this->movementsOf)([$row]);
})->with([
    'empty' => [fn () => unibancoRow(['Data' => ''])],
    'letters' => [fn () => unibancoRow(['Data' => 'abc'])],
    'impossible' => [fn () => unibancoRow(['Data' => '20261340'])],
    'missing' => [fn () => array_diff_key(unibancoRow(), ['Data' => 1])],
])->throws(ProviderResponseChanged::class, 'a movement has an unreadable date.');

it('rejects a movement with a missing or non-numeric amount', function (array $row) {
    ($this->movementsOf)([$row]);
})->with([
    'credit not a number' => [fn () => unibancoRow(['CreditoDouble' => 'abc'])],
    'credit empty' => [fn () => unibancoRow(['CreditoDouble' => ''])],
    'debit missing' => [fn () => array_diff_key(unibancoRow(), ['DebitoDouble' => 1])],
])->throws(ProviderResponseChanged::class, 'a movement has an unreadable');

it('refuses a session that holds no cookie jar', function () {
    expect(fn () => $this->unibanco->movements(new Session('unibanco', []), $this->card, $this->range))
        ->toThrow(LogicException::class);
});

it('marks every parameter carrying a secret as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [UnibancoProvider::class, 'login', 'credentials'],
    'complete login credentials' => [UnibancoProvider::class, 'completeLogin', 'credentials'],
    'complete login code' => [UnibancoProvider::class, 'completeLogin', 'code'],
    'accounts session' => [UnibancoProvider::class, 'accounts', 'session'],
    'movements session' => [UnibancoProvider::class, 'movements', 'session'],
    'session cookie jar' => [UnibancoProvider::class, 'jar', 'session'],
    'auth credentials' => [UnibancoAuthService::class, 'login', 'credentials'],
    'response giving the id token' => [UnibancoAuthService::class, 'idTokenFrom', 'response'],
    'login hint' => [UnibancoPageParser::class, 'authorizeUrl', 'username'],
    'browser cookie jar' => [AbstractUnibancoService::class, 'browser', 'jar'],
    'card cookie jar' => [UnibancoMovementService::class, 'cardId', 'jar'],
    'search cookie jar' => [UnibancoMovementService::class, 'fetch', 'jar'],
]);
