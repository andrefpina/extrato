<?php

use App\Cards\Credentials;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\LoginNotApproved;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Novobanco\AbstractNovobancoService;
use App\Cards\Providers\Novobanco\NovobancoAuthService;
use App\Cards\Providers\Novobanco\NovobancoChallenge;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config()->set('extrato.providers.novobanco.base_url', 'https://sec.novobanco.pt');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-26 10:00:00.250', 'UTC'));
    Sleep::fake(syncWithCarbon: true);

    $this->credentials = new Credentials('synthetic-username', '246810');
});

/**
 * Logs in through every step, as start() then finish().
 */
function novobancoLogin(?Credentials $credentials = null): CookieJar
{
    $auth = new NovobancoAuthService;

    return $auth->finish($auth->start($credentials ?? new Credentials('synthetic-username', '246810')));
}

/**
 * Runs the login expecting ProviderResponseChanged, and returns its message.
 */
function novobancoLoginFailure(): string
{
    try {
        novobancoLogin();
    } catch (ProviderResponseChanged $e) {
        return $e->getMessage();
    }

    test()->fail('Expected ProviderResponseChanged.');
}

/**
 * @return list<string> "METHOD url" of every request sent so far
 */
function novobancoRequests(): array
{
    return Http::recorded()->map(fn (array $pair): string => "{$pair[0]->method()} {$pair[0]->url()}")->values()->all();
}

/**
 * The request sent at a place in the flow.
 */
function novobancoRequest(int $position): Request
{
    return Http::recorded()->values()[$position][0];
}

/**
 * The pin form with its nx statement replaced by $statement.
 */
function novobancoPinFormWith(string $statement): string
{
    return str_replace("frm.nx.value='7'+cvt1('SyntheticKey', frm.pin.value);", $statement, novobancoFixture('pin-form.html'));
}

it('logs in through every step and returns the cookie jar', function () {
    fakeNovobancoLogin(approvals: [1, 1, 3]);

    $jar = novobancoLogin();

    expect(novobancoRequests())->toBe([
        'GET https://sec.novobanco.pt/web/LoginHandler/Login.aspx',
        'POST https://sec.novobanco.pt/web/PTPW1/tpl.asp',
        'POST https://sec.novobanco.pt/web/PTPW1/tpl.asp',
        'GET https://sec.novobanco.pt/web/PTPW3/service.aspx/2683?returnLogin=return-1',
        'POST https://sec.novobanco.pt/web/PTPW3/service.aspx/2683',
        'GET https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge',
        'GET https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1',
        'GET https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1',
        'GET https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1',
        'POST https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx',
        'GET https://sec.novobanco.pt/web/PTPW3/Login/Concluido.aspx?__sf=sf-done',
        'GET https://sec.novobanco.pt/web/PTPW1/tpl.asp?srv=home',
        'GET https://sec.novobanco.pt/web/PTPW1/Inicio.aspx',
    ])->and($jar->getCookieByName('ASP.NET_SessionId')?->getValue())->toBe('session-cookie-1')
        ->and($jar->getCookieByName('SYNTHETIC_LOGIN')?->getValue())->toBe('login-cookie-2')
        ->and($jar->getCookieByName('SYNTHETIC_AUTH')?->getValue())->toBe('auth-cookie-3');

    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds()]);
});

it('stops at the challenge page, before polling, with what finishing the login needs', function () {
    fakeNovobancoLogin();

    $challenge = (new NovobancoAuthService)->start($this->credentials);

    expect(novobancoRequests())->toHaveCount(6)
        ->and(novobancoRequests()[5])->toBe('GET https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge')
        ->and($challenge->cookies->getCookieByName('ASP.NET_SessionId')?->getValue())->toBe('session-cookie-1')
        ->and($challenge->cookies->getCookieByName('SYNTHETIC_LOGIN')?->getValue())->toBe('login-cookie-2')
        ->and($challenge->pushToken)->toBe('push-token-1')
        ->and($challenge->handlerPath)->toBe('/web/PTPW3/Handlers/Push.ashx?op=estado')
        ->and($challenge->challengeUrl)->toBe('https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge')
        ->and($challenge->fields)->toBe([
            '__EVENTTARGET' => '',
            '__EVENTARGUMENT' => '',
            '__sf' => 'sf-challenge',
            '__VIEWSTATE' => 'viewstate-challenge',
            '__VIEWSTATEGENERATOR' => 'generator-challenge',
            '__EVENTVALIDATION' => 'validation-challenge',
            'M$ctl02$hfPushToken' => '',
        ]);

    Sleep::assertNeverSlept();
});

it('sends the Referer Novobanco routes on at each step, and none where a step has none', function () {
    fakeNovobancoLogin();

    novobancoLogin();

    $servicePage = 'https://sec.novobanco.pt/web/PTPW3/service.aspx/2683?returnLogin=return-1';
    $challengePage = 'https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge';

    expect(Http::recorded()->map(fn (array $pair): array => [
        "{$pair[0]->method()} {$pair[0]->url()}",
        $pair[0]->hasHeader('Referer') ? $pair[0]->header('Referer') : null,
    ])->values()->all())->toBe([
        ['GET https://sec.novobanco.pt/web/LoginHandler/Login.aspx', ['https://www.novobanco.pt/']],
        ['POST https://sec.novobanco.pt/web/PTPW1/tpl.asp', ['https://sec.novobanco.pt/web/LoginHandler/Login.aspx']],
        ['POST https://sec.novobanco.pt/web/PTPW1/tpl.asp', null],
        ['GET https://sec.novobanco.pt/web/PTPW3/service.aspx/2683?returnLogin=return-1', null],
        ['POST https://sec.novobanco.pt/web/PTPW3/service.aspx/2683', [$servicePage]],
        ['GET https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge', [$servicePage]],
        ['GET https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1', [$challengePage]],
        ['GET https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1', [$challengePage]],
        ['POST https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx', [$challengePage]],
        ['GET https://sec.novobanco.pt/web/PTPW3/Login/Concluido.aspx?__sf=sf-done', [$challengePage]],
        ['GET https://sec.novobanco.pt/web/PTPW1/tpl.asp?srv=home', [$challengePage]],
        ['GET https://sec.novobanco.pt/web/PTPW1/Inicio.aspx', null],
    ]);
});

it('sends a browser user agent, and neither asks for nor sends JSON at login', function () {
    fakeNovobancoLogin();

    novobancoLogin();

    Http::assertNotSent(fn (Request $request): bool => $request->header('User-Agent') !== ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:128.0) Gecko/20100101 Firefox/128.0']);
    Http::assertNotSent(fn (Request $request): bool => $request->header('Accept') === ['application/json'] || $request->isJson());
});

it('posts the hidden fields of each form with the changes the site makes', function () {
    fakeNovobancoLogin();

    novobancoLogin();

    $pin = novobancoFormFields(novobancoRequest(2));

    expect(novobancoRequest(1)->isForm())->toBeTrue()
        ->and(novobancoFormFields(novobancoRequest(1)))->toBe(['SRV' => 'srv-start', 'selo' => 'selo-start', 'origem' => 'exemplo'])
        ->and(novobancoRequest(2)->isForm())->toBeTrue()
        ->and(array_keys($pin))->toBe(['SRV', 'selo', 'AvisaBrowser', 'pin', 'nx', 'ad', 'FP'])
        ->and(Arr::except($pin, 'nx'))->toBe([
            'SRV' => 'srv-pin',
            'selo' => '1798279200250',
            'AvisaBrowser' => '0',
            'pin' => '',
            'ad' => 'synthetic-username',
            'FP' => '3780b8c8abe4f5b8aac395fbb5906b16',
        ])
        ->and($pin['nx'])->toMatch('/\A7894881026C29(?:[0-9A-F]{2}){1,5}\z/')
        ->and(novobancoRequest(4)->isForm())->toBeTrue()
        ->and(novobancoFormFields(novobancoRequest(4)))->toBe([
            '__sf' => 'sf-service',
            '__VIEWSTATE' => 'c3ludGhldGlj+dmlldw==',
            '__VIEWSTATEGENERATOR' => 'generator-service',
            '__EVENTVALIDATION' => 'validation-service',
            'M$B$btnPostBack' => '',
        ])
        ->and(novobancoRequest(8)->isForm())->toBeTrue()
        ->and(novobancoFormFields(novobancoRequest(8)))->toBe([
            '__EVENTTARGET' => '',
            '__EVENTARGUMENT' => '',
            '__sf' => 'sf-challenge',
            '__VIEWSTATE' => 'viewstate-challenge',
            '__VIEWSTATEGENERATOR' => 'generator-challenge',
            '__EVENTVALIDATION' => 'validation-challenge',
            'M$ctl02$hfPushToken' => 'push-token-1',
            'M$ctl02$System.Web.UI.HtmlControls.HtmlGenericControl_btnConf' => 'Confirmar',
        ]);
});

it('sends as FP an installation id of its own, made from the username alone', function () {
    fakeNovobancoLogin();
    novobancoLogin(new Credentials('other-username', '246810'));

    expect(novobancoFormFields(novobancoRequest(2))['FP'])->toBe('c7d28c4ca77c1ec9676cf00a9430e4e8');
});

it('posts nx with the key id and the key the pin form gives', function (string $id, string $key, string $rc4) {
    fakeNovobancoLogin(['pinForm' => Http::response(novobancoPinFormWith("frm.nx.value='{$id}'+cvt1('{$key}', frm.pin.value);"), 200)]);

    novobancoLogin();

    expect(novobancoFormFields(novobancoRequest(2))['nx'])->toMatch("/\\A{$id}{$rc4}(?:[0-9A-F]{2}){1,5}\\z/");
})->with([
    'id 1' => ['1', 'k1ExampleKeyOne', 'C82693E15FC4'],
    'id 4' => ['4', 'k4ExampleKeyFour', 'CBD78212E9C4'],
    'id 8' => ['8', 'k8ExampleKeyEight', '0A2D40220921'],
]);

it('stops at step 2, without sending the PIN, when the key id is not one quoted digit or the key is not valid hex', function (string $statement) {
    fakeNovobancoLogin(['pinForm' => Http::response(novobancoPinFormWith($statement), 200)]);

    expect(novobancoLoginFailure())->toBe('the login changed at step 2.');

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => array_key_exists('nx', novobancoFormFields($request)));
})->with([
    'no id' => ["frm.nx.value=cvt1('SyntheticKey', frm.pin.value);"],
    'an id of two digits' => ["frm.nx.value='12'+cvt1('SyntheticKey', frm.pin.value);"],
    'an unquoted id' => ["frm.nx.value=7+cvt1('SyntheticKey', frm.pin.value);"],
    'a 0x key that is not hex' => ["frm.nx.value='7'+cvt1('0xZZ', frm.pin.value);"],
]);

it('polls the push handler as an ajax request', function () {
    fakeNovobancoLogin();

    novobancoLogin();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Push.ashx')
        && $request->method() === 'GET'
        && $request->header('X-Requested-With') === ['XMLHttpRequest']
        && $request->header('X-Security-Request') === ['required']);
});

it('carries the cookies from one step to the next', function () {
    fakeNovobancoLogin();

    novobancoLogin();

    $cookies = fn (int $position): string => novobancoRequest($position)->header('Cookie')[0] ?? '';

    expect(novobancoRequest(0)->header('Cookie'))->toBe([])
        ->and($cookies(1))->toContain('ASP.NET_SessionId=session-cookie-1')
        ->and($cookies(3))->toContain('ASP.NET_SessionId=session-cookie-1')->toContain('SYNTHETIC_LOGIN=login-cookie-2')
        ->and($cookies(7))->toContain('SYNTHETIC_LOGIN=login-cookie-2')
        ->and($cookies(9))->toContain('ASP.NET_SessionId=session-cookie-1')->toContain('SYNTHETIC_LOGIN=login-cookie-2')->toContain('SYNTHETIC_AUTH=auth-cookie-3');
});

it('finishes a login from a challenge restored from its array, cookies included', function () {
    fakeNovobancoLogin();

    $stored = json_encode((new NovobancoAuthService)->start($this->credentials)->toArray());
    $jar = (new NovobancoAuthService)->finish(NovobancoChallenge::fromArray(json_decode($stored, true)));

    expect(novobancoRequests())->toHaveCount(12)
        ->and(novobancoRequest(6)->header('Cookie')[0] ?? '')->toContain('ASP.NET_SessionId=session-cookie-1')->toContain('SYNTHETIC_LOGIN=login-cookie-2')
        ->and(novobancoRequest(6)->header('Referer'))->toBe(['https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'])
        ->and(novobancoFormFields(novobancoRequest(8))['__VIEWSTATE'])->toBe('viewstate-challenge')
        ->and($jar->getCookieByName('SYNTHETIC_AUTH')?->getValue())->toBe('auth-cookie-3')
        ->and($jar->getCookieByName('ASP.NET_SessionId')?->getValue())->toBe('session-cookie-1');
});

it('refuses a restored challenge that would send a request off /web/ on the Novobanco host, before sending anything', function (string $key, string $value) {
    fakeNovobancoLogin();
    $state = [...(new NovobancoAuthService)->start($this->credentials)->toArray(), $key => $value];
    $sent = Http::recorded()->count();

    expect(fn () => (new NovobancoAuthService)->finish(NovobancoChallenge::fromArray($state)))->toThrow(LogicException::class)
        ->and(Http::recorded()->count())->toBe($sent);
})->with([
    'a handler on another host' => ['handler_path', 'https://elsewhere.test/web/PTPW3/Handlers/Push.ashx?op=estado'],
    'a protocol-relative handler' => ['handler_path', '//elsewhere.test/web/PTPW3/Handlers/Push.ashx?op=estado'],
    'a handler outside /web/' => ['handler_path', '/elsewhere/Push.ashx?op=estado'],
    'a challenge page on another host' => ['challenge_url', 'https://elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'],
    'a challenge page on a look-alike host' => ['challenge_url', 'https://sec.novobanco.pt.elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx'],
    'a challenge page over plain http' => ['challenge_url', 'http://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx'],
    'a challenge page outside /web/' => ['challenge_url', 'https://sec.novobanco.pt/elsewhere/LoginDesafio.aspx'],
    'challenge fields without the view state' => ['challenge_fields', '{"__sf":"sf-challenge","__VIEWSTATEGENERATOR":"g","__EVENTVALIDATION":"e","__EVENTTARGET":"","__EVENTARGUMENT":"","M$ctl02$hfPushToken":""}'],
]);

it('reads Estado sent as text', function () {
    fakeNovobancoLogin(['push' => Http::response(['Estado' => '3', 'SegundosRestantes' => '60'])]);

    expect(novobancoLogin()->getCookieByName('SYNTHETIC_AUTH')?->getValue())->toBe('auth-cookie-3');
});

it('fails as not approved, without sending the PIN again, when the approval in the app does not go through', function (array $approvals, string $message) {
    fakeNovobancoLogin(approvals: $approvals);

    expect(fn () => novobancoLogin())->toThrow(LoginNotApproved::class, $message);

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), 'LoginDesafio.aspx'));
    expect(Http::recorded()->filter(fn (array $pair): bool => array_key_exists('nx', novobancoFormFields($pair[0])))->count())->toBe(1);
})->with([
    'refused' => [[1, 2], 'the login was refused in the app.'],
    'expired' => [[1, 1, 4], 'the approval in the app expired.'],
    'failed' => [[5], 'the approval in the app failed.'],
]);

it('gives up after 90 seconds without an approval', function () {
    fakeNovobancoLogin(['push' => Http::response(['Estado' => 1, 'SegundosRestantes' => 60])]);

    expect(fn () => novobancoLogin())
        ->toThrow(LoginNotApproved::class, 'the login was not approved in the app within 90 seconds.');

    Sleep::assertSleptTimes(18);
    Sleep::assertSlept(fn ($duration): bool => $duration->totalSeconds === 5.0, 18);

    expect(collect(novobancoRequests())->filter(fn (string $request): bool => str_contains($request, '/Push.ashx'))->count())->toBe(19);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), 'LoginDesafio.aspx'));
});

it('counts the 90 seconds from finish(), however long ago start() was', function () {
    fakeNovobancoLogin(['push' => Http::response(['Estado' => 1, 'SegundosRestantes' => 60])]);
    $challenge = (new NovobancoAuthService)->start($this->credentials);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));

    expect(fn () => (new NovobancoAuthService)->finish($challenge))->toThrow(LoginNotApproved::class);

    expect(collect(novobancoRequests())->filter(fn (string $request): bool => str_contains($request, '/Push.ashx'))->count())->toBe(19);
});

it('counts a login not approved as a refused login', function () {
    expect(new LoginNotApproved('the login was refused in the app.'))->toBeInstanceOf(LoginFailed::class);
});

it('takes an unknown Estado for a changed flow', function () {
    fakeNovobancoLogin(approvals: [9]);

    expect(novobancoLoginFailure())->toBe('the login changed at step 7.');
});

it('refuses a wrong PIN without going further', function () {
    fakeNovobancoLogin(['pin' => Http::response(novobancoFixture('pin-form.html'), 200)]);

    expect(fn () => novobancoLogin())->toThrow(fn (LoginFailed $e) => expect($e)->not->toBeInstanceOf(LoginNotApproved::class)
        ->and($e->getMessage())->toBe('the username or PIN was not accepted.'));

    Http::assertSentCount(3);
});

it('stops when Novobanco blocks the request', function (string $step, int $number) {
    fakeNovobancoLogin([$step => Http::response(novobancoFixture('rejected.html'), 200)]);

    expect(novobancoLoginFailure())->toBe("the login was blocked at step {$number}.");
})->with([
    'the login page' => ['start', 1],
    'the PIN form' => ['pinForm', 2],
    'the PIN' => ['pin', 3],
    'the service page' => ['service', 4],
    'the post back' => ['postBack', 5],
    'the challenge page' => ['challenge', 6],
    'a poll' => ['push', 7],
    'the confirmation' => ['confirm', 8],
    'the session redirect' => ['finish', 9],
    'the home redirect' => ['home', 9],
    'the landing page' => ['landing', 9],
]);

it('stops when the block page comes with an error status', function () {
    fakeNovobancoLogin(['start' => Http::response(novobancoFixture('rejected.html'), 403)]);

    expect(novobancoLoginFailure())->toBe('the login was blocked at step 1.');
});

it('fails when the flow changes, naming the step and nothing secret', function (string $step, string $body, int $status, array $headers, int $number) {
    fakeNovobancoLogin([$step => Http::response($body, $status, $headers)]);

    expect(novobancoLoginFailure())->toBe("the login changed at step {$number}.")
        ->not->toContain('246810')
        ->not->toContain('synthetic-username')
        ->not->toContain('push-token-1');
})->with(function (): array {
    $without = fn (string $name, string $text): string => str_replace($text, '', novobancoFixture($name));

    return [
        'the login page unavailable' => ['start', '', 503, [], 1],
        'the login page without selo' => ['start', $without('login.html', '<input type="hidden" name="selo" value="selo-start">'), 200, [], 1],
        'the PIN form unavailable' => ['pinForm', '', 500, [], 2],
        'the PIN form without its encoding' => ['pinForm', $without('pin-form.html', "frm.nx.value='7'+cvt1('SyntheticKey', frm.pin.value);"), 200, [], 2],
        'the PIN form without AvisaBrowser' => ['pinForm', $without('pin-form.html', '<input type="hidden" name="AvisaBrowser" value="0">'), 200, [], 2],
        'the PIN page unavailable' => ['pin', '', 500, [], 3],
        'the PIN page without a redirect' => ['pin', novobancoFixture('landing.html'), 200, [], 3],
        'the service page redirects' => ['service', '', 302, ['Location' => '/web/PTPW1/tpl.asp'], 4],
        'the service page without event validation' => ['service', $without('service.html', '<input type="hidden" name="__EVENTVALIDATION" id="__EVENTVALIDATION" value="validation-service" />'), 200, [], 4],
        'the post back does not redirect' => ['postBack', novobancoFixture('service.html'), 200, [], 5],
        'the post back redirects elsewhere' => ['postBack', '', 302, ['Location' => '/web/PTPW3/Erro.aspx'], 5],
        'the post back without a location' => ['postBack', '', 302, [], 5],
        'the challenge unavailable' => ['challenge', '', 500, [], 6],
        'the challenge without push settings' => ['challenge', $without('challenge.html', '"token":"push-token-1",'), 200, [], 6],
        'the challenge without the push token field' => ['challenge', $without('challenge.html', '<input type="hidden" name="M$ctl02$hfPushToken" id="M_ctl02_hfPushToken" value="" />'), 200, [], 6],
        'a poll unavailable' => ['push', '', 500, [], 7],
        'a poll not JSON' => ['push', '<html></html>', 200, [], 7],
        'a poll without Estado' => ['push', '{"SegundosRestantes":60}', 200, [], 7],
        'the confirmation does not redirect' => ['confirm', novobancoFixture('challenge.html'), 200, [], 8],
        'the session does not redirect' => ['finish', novobancoFixture('landing.html'), 200, [], 9],
        'the session redirects elsewhere' => ['finish', '', 302, ['Location' => '/web/PTPW3/Login/Erro.aspx'], 9],
        'the home page without its location script' => ['home', novobancoFixture('landing.html'), 200, [], 9],
        'the landing page unavailable' => ['landing', '', 404, [], 9],
    ];
});

it('never sends a request off the Novobanco host', function (string $step, string $body, int $status, array $headers, int $number) {
    fakeNovobancoLogin([$step => Http::response($body, $status, $headers)]);

    expect(novobancoLoginFailure())->toBe("the login changed at step {$number}.");

    Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://sec.novobanco.pt/web/'));
})->with(fn (): array => [
    'a redirect to another host' => ['postBack', '', 302, ['Location' => 'https://elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'], 5],
    'a redirect to a look-alike host' => ['postBack', '', 302, ['Location' => 'https://sec.novobanco.pt.elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'], 5],
    'a redirect with user info' => ['postBack', '', 302, ['Location' => 'https://sec.novobanco.pt@elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'], 5],
    'a protocol-relative redirect' => ['postBack', '', 302, ['Location' => '//elsewhere.test/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'], 5],
    'a redirect over plain http' => ['postBack', '', 302, ['Location' => 'http://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'], 5],
    'a session redirect to another host' => ['finish', '', 302, ['Location' => 'https://elsewhere.test/web/PTPW1/tpl.asp?srv=home'], 9],
    'a divUrl on another host' => ['pin', '<div id="divUrl">https://elsewhere.test/web/PTPW3/service.aspx/2683?returnLogin=return-1</div>', 200, [], 3],
    'a handlerPush on another host' => ['challenge', str_replace('"handlerPush":"\/web', '"handlerPush":"https:\/\/elsewhere.test\/web', novobancoFixture('challenge.html')), 200, [], 6],
    'a location.href on another host' => ['home', '<script>window.location.href= "https://elsewhere.test/web/PTPW1/Inicio.aspx";</script>', 200, [], 9],
]);

it('follows an absolute redirect on the Novobanco host', function () {
    fakeNovobancoLogin(['postBack' => Http::response('', 302, ['Location' => 'https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'])]);

    expect(novobancoLogin()->getCookieByName('SYNTHETIC_AUTH')?->getValue())->toBe('auth-cookie-3');
});

it('does not retry a failed request', function () {
    fakeNovobancoLogin(['start' => Http::response('', 503)]);

    novobancoLoginFailure();

    Http::assertSentCount(1);
});

it('refuses to start without a username or a 6-digit PIN, before sending anything', function (string $username, string $password, string $message) {
    fakeNovobancoLogin();

    expect(fn () => (new NovobancoAuthService)->start(new Credentials($username, $password)))
        ->toThrow(fn (LoginFailed $e) => expect($e->getMessage())->toBe($message)->not->toContain($password === '' ? 'synthetic-username' : $password));

    Http::assertNothingSent();
})->with([
    'an empty username' => ['', '246810', 'the username is empty.'],
    'no PIN' => ['synthetic-username', '', 'the password must be the 6-digit PIN.'],
    'five digits' => ['synthetic-username', '24681', 'the password must be the 6-digit PIN.'],
    'seven digits' => ['synthetic-username', '2468101', 'the password must be the 6-digit PIN.'],
    'a letter' => ['synthetic-username', '24a810', 'the password must be the 6-digit PIN.'],
    'a space before it' => ['synthetic-username', ' 246810', 'the password must be the 6-digit PIN.'],
    'a line break after it' => ['synthetic-username', "246810\n", 'the password must be the 6-digit PIN.'],
    'full-width digits' => ['synthetic-username', '２４６８１０', 'the password must be the 6-digit PIN.'],
    'a longer password' => ['synthetic-username', 'Synthetic!Pass', 'the password must be the 6-digit PIN.'],
]);

it('marks every parameter carrying a secret, a session or a cookie jar as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'start credentials' => [NovobancoAuthService::class, 'start', 'credentials'],
    'finish challenge' => [NovobancoAuthService::class, 'finish', 'challenge'],
    'approval cookie jar' => [NovobancoAuthService::class, 'awaitApproval', 'jar'],
    'approval push token' => [NovobancoAuthService::class, 'awaitApproval', 'token'],
    'checked username' => [NovobancoAuthService::class, 'checkCredentials', 'credentials'],
    'installation id username' => [NovobancoAuthService::class, 'installationId', 'username'],
    'browser cookie jar' => [AbstractNovobancoService::class, 'browser', 'jar'],
    'referred cookie jar' => [AbstractNovobancoService::class, 'referred', 'jar'],
    'challenge cookie jar' => [NovobancoChallenge::class, '__construct', 'cookies'],
    'challenge push token' => [NovobancoChallenge::class, '__construct', 'pushToken'],
    'challenge from array' => [NovobancoChallenge::class, 'fromArray', 'data'],
]);
