<?php

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Universo\AuthContext;
use App\Cards\Providers\Universo\UniversoAuthService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.universo.base_url', 'https://my.universo.pt');

    $this->credentials = new Credentials('user', 'secret');
});

/**
 * Fakes the availability check as passing and the login as answering $status with $body.
 *
 * @param  array<mixed>|string  $body
 * @param  array<string, string>  $headers
 */
function fakeUniversoLoginAnswer(int $status, array|string $body, array $headers = []): void
{
    Http::fake(function (Request $request) use ($status, $body, $headers) {
        $url = $request->url();

        if (str_contains($url, '/hb/api/token')) {
            return Http::response(['ok' => true], 200);
        }

        if (str_contains($url, '/api/v2/identity/users/security/login')) {
            return Http::response($body, $status, $headers);
        }

        return Http::response([], 404);
    });
}

/**
 * The X-MFAAuthorization header of the login request, decoded.
 *
 * @return array<string, mixed>
 */
function universoChallengeSent(): array
{
    $login = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/v2/identity/users/security/login'))->first()[0];

    return json_decode(base64_decode($login->header('X-MFAAuthorization')[0]), true);
}

it('authenticates universo successfully', function () {
    fakeUniversoLoginAnswer(200, ['accessToken' => 'token-abc']);

    $service = app(UniversoAuthService::class);

    expect($service->attemptLogin($this->credentials))->toBe('token-abc');
});

it('returns the challenge for universo when 2fa is needed', function () {
    fakeUniversoLoginAnswer(423, [
        'operationId' => 'op-1',
        'secret' => 'server-secret',
    ]);

    $service = app(UniversoAuthService::class);

    $result = $service->attemptLogin($this->credentials);

    expect($result)->toBeInstanceOf(AuthContext::class)
        ->and($result->operationId)->toBe('op-1')
        ->and($result->serverSecret)->toBe('server-secret')
        ->and($result->loginId)->not()->toBeEmpty();
});

it('throws for universo invalid credentials', function (int $status) {
    fakeUniversoLoginAnswer($status, ['error' => 'invalid']);

    $thrown = null;

    try {
        app(UniversoAuthService::class)->attemptLogin(new Credentials('user', 'bad'));
    } catch (LoginFailed $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(LoginFailed::class)
        ->not->toBeInstanceOf(CodeRejected::class)
        ->and($thrown?->getMessage())->toBe('the username or password was not accepted.');
})->with([401, 403, 'a 400 with an error' => 400]);

it('rejects the code when universo refuses a login that sent one', function (int $status) {
    fakeUniversoLoginAnswer($status, ['error' => 'invalid']);

    app(UniversoAuthService::class)->attemptLogin($this->credentials, '000000', new AuthContext('op-1', 'server-secret', 'login-1'));
})->with([401, 403, 'a 400 with an error' => 400])->throws(CodeRejected::class, 'the code was not accepted.');

it('counts a 400 as refused whatever its error says', function (array $body) {
    fakeUniversoLoginAnswer(400, $body);

    expect(fn () => app(UniversoAuthService::class)->attemptLogin($this->credentials))
        ->toThrow(fn (LoginFailed $e) => expect($e)->not->toBeInstanceOf(CodeRejected::class)
            ->and($e->getMessage())->toBe('the username or password was not accepted.'));
})->with([
    'invalid grant' => [['error' => 'invalid_grant']],
    'with a description' => [['error' => 'invalid_grant', 'error_description' => 'Synthetic description']],
    'an empty error' => [['error' => '']],
]);

it('fails with the response on any other 400 at the login, with or without a code', function (array|string $body, array $headers, ?string $code) {
    fakeUniversoLoginAnswer(400, $body, $headers);

    expect(fn () => app(UniversoAuthService::class)->attemptLogin($this->credentials, $code, new AuthContext('op-1', 'server-secret', 'login-1')))
        ->toThrow(fn (RequestException $e) => expect($e->response->status())->toBe(400));
})->with([
    'json with only errors' => [['errors' => [['code' => 'InvalidRequest']]], []],
    'a json list holding an error' => [[['error' => 'invalid_grant']], []],
    'html' => ['<html><body>Bad Request</body></html>', ['Content-Type' => 'text/html']],
    'empty' => ['', []],
])->with([
    'without a code' => [null],
    'with a code' => ['123456'],
]);

it('sends the login to the v2 endpoint, with and without a code', function (?string $code) {
    fakeUniversoLoginAnswer(200, ['accessToken' => 'token-abc']);

    app(UniversoAuthService::class)->attemptLogin($this->credentials, $code, new AuthContext('op-1', 'server-secret', 'login-1'));

    expect(Http::recorded()->map(fn (array $pair): string => "{$pair[0]->method()} {$pair[0]->url()}")->all())->toBe([
        'POST https://my.universo.pt/hb/api/token',
        'POST https://my.universo.pt/api/v2/identity/users/security/login',
    ]);
})->with([
    'without a code' => [null],
    'with a code' => ['123456'],
]);

it('requires otp context for universo when otp is provided', function () {
    Http::fake([
        '*' => Http::response(['ok' => true], 200),
    ]);

    $service = app(UniversoAuthService::class);

    expect(fn () => $service->attemptLogin($this->credentials, '1234', null))->toThrow(LogicException::class);

    Http::assertNothingSent();
});

it('sends the app channel header on every request', function () {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/api/v2/identity/users/security/login')) {
            return Http::response(['accessToken' => 'token-abc'], 200);
        }

        return Http::response(['ok' => true], 200);
    });

    app(UniversoAuthService::class)->attemptLogin($this->credentials);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->header('X-Channel') === ['APP']);
    Http::assertNotSent(fn (Request $request): bool => $request->header('X-Channel') !== ['APP']);
});

it('checks availability, then logs in with the same login id and the credentials', function () {
    fakeUniversoLoginAnswer(200, ['accessToken' => 'token-abc']);

    app(UniversoAuthService::class)->attemptLogin($this->credentials);

    [$check, $login] = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values()->all();
    $loginId = $check->data()['data']['loginId'];

    expect($check->method())->toBe('POST')
        ->and($check->url())->toBe('https://my.universo.pt/hb/api/token')
        ->and($check->data())->toBe([
            'data' => ['loginId' => $loginId, 'username' => 'user', 'password' => 'secret'],
            'endpoint' => 'https://my.universo.pt/api',
        ])
        ->and($loginId)->toBeString()->not->toBeEmpty()
        ->and($login->method())->toBe('POST')
        ->and($login->url())->toBe('https://my.universo.pt/api/v2/identity/users/security/login')
        ->and($login->data())->toBe(['loginId' => $loginId, 'username' => 'user', 'password' => 'secret'])
        ->and(universoChallengeSent())->toBe(['tokenType' => 'Otp']);
});

it('answers the challenge with the code and the login id that started it', function () {
    fakeUniversoLoginAnswer(200, ['accessToken' => 'token-abc']);

    $token = app(UniversoAuthService::class)->attemptLogin($this->credentials, '123456', new AuthContext('op-1', 'server-secret', 'login-1'));

    expect($token)->toBe('token-abc')
        ->and(universoChallengeSent())->toBe([
            'tokenType' => 'Otp',
            'operationId' => 'op-1',
            'secret' => base64_encode('123456_server-secret'),
        ]);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/hb/api/token')
        && $request->data()['data']['loginId'] === 'login-1');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/identity/users/security/login')
        && $request->data()['loginId'] === 'login-1');
});

it('fails with the response on a universo server error', function (string $failing) {
    Http::fake(function (Request $request) use ($failing) {
        if (str_contains($request->url(), $failing)) {
            return Http::response('boom', 500);
        }

        return Http::response(['accessToken' => 'token-abc'], 200);
    });

    app(UniversoAuthService::class)->attemptLogin($this->credentials);
})->with([
    'availability check' => ['/hb/api/token'],
    'login' => ['/api/v2/identity/users/security/login'],
])->throws(RequestException::class);

it('fails when a successful login has no token', function (array $body) {
    fakeUniversoLoginAnswer(200, $body);

    app(UniversoAuthService::class)->attemptLogin($this->credentials);
})->with([
    'missing' => [[]],
    'empty' => [['accessToken' => '']],
    'not a string' => [['accessToken' => ['token-abc']]],
])->throws(ProviderResponseChanged::class, 'the login answered without a token.');

it('fails when universo asks for a code without a readable challenge', function (array $body) {
    fakeUniversoLoginAnswer(423, $body);

    app(UniversoAuthService::class)->attemptLogin($this->credentials);
})->with([
    'nothing' => [[]],
    'no secret' => [['operationId' => 'op-1']],
    'no operation' => [['secret' => 'server-secret']],
    'empty secret' => [['operationId' => 'op-1', 'secret' => '']],
    'list operation' => [['operationId' => ['op-1'], 'secret' => 'server-secret']],
])->throws(ProviderResponseChanged::class, 'the login asked for a code without a readable challenge.');

it('fails when the login answers with a status it does not know', function () {
    fakeUniversoLoginAnswer(302, []);

    app(UniversoAuthService::class)->attemptLogin($this->credentials);
})->throws(ProviderResponseChanged::class, 'the login answered with an unexpected status.');
