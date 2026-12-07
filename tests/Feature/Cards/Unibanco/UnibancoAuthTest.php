<?php

use App\Cards\Credentials;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Unibanco\UnibancoAuthService;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.unibanco.base_url', 'https://homebanking.unibanco.pt');

    $this->credentials = new Credentials('user@test', 'secret');
});

/**
 * @param  array<string, mixed>  $overrides  Responses keyed by flow step name.
 */
function fakeUnibancoLogin(array $overrides = []): void
{
    $fixtures = base_path('tests/Fixtures/unibanco');

    $responses = array_merge([
        'home' => Http::response(file_get_contents("{$fixtures}/home.html"), 200, ['Set-Cookie' => 'ASP.NET_SessionId=s1; path=/']),
        'authorize' => Http::response(file_get_contents("{$fixtures}/authorize.html"), 200, ['Set-Cookie' => 'x-ms-cpim-csrf=c1; path=/']),
        'selfAsserted' => Http::response('{"status":"200"}', 200),
        'confirmed' => Http::response('', 302, ['Location' => 'https://homebanking.unibanco.pt/HomePublic#id_token=jwt-1']),
        'login' => Http::response('', 302, ['Location' => '/area-cliente']),
    ], $overrides);

    Http::fake([
        'https://homebanking.unibanco.pt/HomePublic/Login' => $responses['login'],
        'https://homebanking.unibanco.pt/' => $responses['home'],
        'https://b2c.test/tenant.test/oauth2/v2.0/authorize*' => $responses['authorize'],
        'https://b2c.test/tenant.test/B2C_1_Test/SelfAsserted*' => $responses['selfAsserted'],
        'https://b2c.test/tenant.test/B2C_1_Test/api/CombinedSigninAndSignup/confirmed*' => $responses['confirmed'],
    ]);
}

it('logs in through the b2c flow', function () {
    fakeUnibancoLogin();

    $jar = app(UnibancoAuthService::class)->login($this->credentials);

    Http::assertSentCount(5);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/SelfAsserted')) {
            return false;
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'POST'
            && $request->isForm()
            && $request->data() === ['request_type' => 'RESPONSE', 'logonIdentifier' => 'user@test', 'password' => 'secret']
            && $request->header('X-CSRF-TOKEN') === ['csrf-1']
            && $request->header('X-Requested-With') === ['XMLHttpRequest']
            && $query === ['tx' => 'StateProperties=tx-1', 'p' => 'B2C_1_Test']
            && str_contains($request->header('Cookie')[0], 'x-ms-cpim-csrf=c1');
    });

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/confirmed')) {
            return false;
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET'
            && $query === ['rememberMe' => 'false', 'csrf_token' => 'csrf-1', 'tx' => 'StateProperties=tx-1', 'p' => 'B2C_1_Test'];
    });

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://homebanking.unibanco.pt/HomePublic/Login'
        && $request->method() === 'POST'
        && $request->isForm()
        && $request->data() === ['id_token' => 'jwt-1']
        && str_contains($request->header('Cookie')[0], 'ASP.NET_SessionId=s1'));

    expect($jar)->toBeInstanceOf(CookieJar::class)
        ->and($jar->getCookieByName('ASP.NET_SessionId')?->getValue())->toBe('s1');
});

it('sends a browser user agent', function () {
    fakeUnibancoLogin();

    app(UnibancoAuthService::class)->login($this->credentials);

    Http::assertSent(fn (Request $request): bool => str_contains($request->header('User-Agent')[0], 'Firefox'));
});

it('rejects bad credentials without echoing them', function () {
    fakeUnibancoLogin(['selfAsserted' => Http::response('{"status":"400","message":"nope"}', 400)]);

    try {
        app(UnibancoAuthService::class)->login($this->credentials);
    } catch (LoginFailed $exception) {
        expect($exception->getMessage())->toBe('the username or password was not accepted.');

        return;
    }

    $this->fail('Expected a LoginFailed.');
});

it('fails when the flow changes', function (string $step, string $body, int $status, array $headers, string $message) {
    fakeUnibancoLogin([$step => Http::response($body, $status, $headers)]);

    try {
        app(UnibancoAuthService::class)->login($this->credentials);
    } catch (ProviderResponseChanged $exception) {
        expect($exception->getMessage())->toBe($message)
            ->not->toContain('user@test')
            ->not->toContain('secret')
            ->not->toContain('jwt-1');

        return;
    }

    $this->fail('Expected a ProviderResponseChanged.');
})->with(function (): array {
    $home = file_get_contents(dirname(__DIR__, 3).'/Fixtures/unibanco/home.html');
    $sms = str_replace('var error = null;', 'var error = "need_new_smstoken";', $home);

    return [
        'sms branch' => ['home', $sms, 200, [], 'the login flow changed at step 1.'],
        'home page unavailable' => ['home', '', 503, [], 'the login flow changed at step 1.'],
        'home page without its endpoint' => ['home', '<html></html>', 200, [], 'the login flow changed at step 1.'],
        'authorize page unavailable' => ['authorize', '', 500, [], 'the login flow changed at step 2.'],
        'authorize page without its settings' => ['authorize', '<html></html>', 200, [], 'the login flow changed at step 2.'],
        'self asserted not json' => ['selfAsserted', '<html>', 200, [], 'the login flow changed at step 3.'],
        'no location fragment' => ['confirmed', '', 302, ['Location' => 'https://homebanking.unibanco.pt/HomePublic'], 'the login flow changed at step 4.'],
        'confirmed does not redirect' => ['confirmed', '', 200, [], 'the login flow changed at step 4.'],
        'login does not redirect' => ['login', '', 200, [], 'the login flow changed at step 5.'],
        'login redirects elsewhere' => ['login', '', 302, ['Location' => '/HomePublic'], 'the login flow changed at step 5.'],
    ];
});
