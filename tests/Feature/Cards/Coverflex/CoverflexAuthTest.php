<?php

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Coverflex\CoverflexAuthService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.coverflex.base_url', 'https://menhir-api.coverflex.com/api');

    $this->credentials = new Credentials('user@example.com', 'secret');
});

it('authenticates coverflex successfully', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'token-123'], 200),
    ]);

    $token = app(CoverflexAuthService::class)->attemptLogin($this->credentials);

    expect($token)->toBe('token-123');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->isJson()
        && $request->hasHeader('Accept', 'application/json')
        && $request->data() === ['email' => 'user@example.com', 'password' => 'secret']);
});

it('sends the remembered device token when it has one', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'token-123'], 200),
    ]);

    app(CoverflexAuthService::class)->attemptLogin($this->credentials, null, 'ua-token-abc');

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'email' => 'user@example.com',
        'password' => 'secret',
        'user_agent_token' => 'ua-token-abc',
    ]);
});

it('sends the code instead of the device token when it has both', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['token' => 'token-123'], 200),
    ]);

    app(CoverflexAuthService::class)->attemptLogin($this->credentials, '123456', 'ua-token-abc');

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'email' => 'user@example.com',
        'password' => 'secret',
        'otp' => '123456',
    ]);
});

it('returns no token for coverflex when 2fa is needed', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['otp_channel' => 'sms'], 202),
    ]);

    expect(app(CoverflexAuthService::class)->attemptLogin($this->credentials))->toBeNull();
});

it('throws for coverflex invalid credentials', function (int $status) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['error' => 'invalid'], $status),
    ]);

    $thrown = null;

    try {
        app(CoverflexAuthService::class)->attemptLogin(new Credentials('user@example.com', 'bad'));
    } catch (LoginFailed $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(LoginFailed::class)
        ->not->toBeInstanceOf(CodeRejected::class)
        ->and($thrown?->getMessage())->toBe('the email or password was not accepted.');
})->with([401, 403]);

it('rejects the code when coverflex refuses a login that sent one', function (int $status) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response(['error' => 'invalid'], $status),
    ]);

    app(CoverflexAuthService::class)->attemptLogin($this->credentials, '000000');
})->with([401, 403])->throws(CodeRejected::class, 'the code was not accepted.');

it('fails with the response on a coverflex server error', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response('boom user@example.com', 500),
    ]);

    app(CoverflexAuthService::class)->attemptLogin($this->credentials);
})->throws(RequestException::class);

it('fails when a successful login has no token', function (array $body) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions' => Http::response($body, 200),
    ]);

    app(CoverflexAuthService::class)->attemptLogin($this->credentials);
})->with([
    'missing' => [[]],
    'empty' => [['token' => '']],
    'not a string' => [['token' => ['token-123']]],
])->throws(ProviderResponseChanged::class, 'the login answered without a token.');

it('registers trusted device and returns new token and ua token', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response([
            'token' => 'new-token',
            'user_agent_token' => 'ua-token-abc',
        ], 200),
    ]);

    $result = app(CoverflexAuthService::class)->registerTrustedDevice('old-token');

    expect($result)->toBe(['token' => 'new-token', 'user_agent_token' => 'ua-token-abc']);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer old-token'));
});

it('keeps the token it had when the trusted device answer has none', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response(['user_agent_token' => 'ua-token-abc'], 200),
    ]);

    $result = app(CoverflexAuthService::class)->registerTrustedDevice('old-token');

    expect($result)->toBe(['token' => 'old-token', 'user_agent_token' => 'ua-token-abc']);
});

it('returns original token with null ua token when trusted device registration fails', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/sessions/trust-user-agent' => Http::response([], 500),
    ]);

    $result = app(CoverflexAuthService::class)->registerTrustedDevice('original-token');

    expect($result)->toBe(['token' => 'original-token', 'user_agent_token' => null]);
});

it('fetches the meal pocket id from the pockets list', function (string $type) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response([
            'pockets' => [
                ['id' => 'pocket-1', 'type' => 'transport'],
                ['id' => 'pocket-2', 'type' => $type],
            ],
        ], 200),
    ]);

    $pocketId = app(CoverflexAuthService::class)->fetchMealPocketId('token-123');

    expect($pocketId)->toBe('pocket-2');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer token-123'));
})->with(['meal', 'meals']);

it('returns null when no meal pocket exists', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response([
            'pockets' => [
                ['id' => 'pocket-1', 'type' => 'transport'],
                ['id' => 'pocket-2', 'type' => 'health'],
            ],
        ], 200),
    ]);

    expect(app(CoverflexAuthService::class)->fetchMealPocketId('token-123'))->toBeNull();
});

it('fails when the pockets request fails instead of reporting no meal pocket', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response('', 401),
    ]);

    expect(fn () => app(CoverflexAuthService::class)->fetchMealPocketId('token-123'))->toThrow(RequestException::class);
});

it('fails when the pockets answer has no pocket list instead of reporting no meal pocket', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response(['data' => []], 200),
    ]);

    app(CoverflexAuthService::class)->fetchMealPocketId('token-123');
})->throws(ProviderResponseChanged::class, 'the pockets answer has no pocket list.');

it('fails when the meal pocket has no id', function (array $pocket) {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/pockets' => Http::response(['pockets' => [$pocket]], 200),
    ]);

    app(CoverflexAuthService::class)->fetchMealPocketId('token-123');
})->with([
    'missing' => [['type' => 'meal']],
    'empty' => [['id' => '', 'type' => 'meal']],
    'not a string' => [['id' => ['pocket-2'], 'type' => 'meal']],
])->throws(ProviderResponseChanged::class, 'the meal pocket has no id.');
