<?php

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\PasswordExpired;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Cetelem\CetelemAuthService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.cetelem.base_url', 'https://hb.cetelem.pt');

    $this->credentials = new Credentials('000000000', 'secret');
});

it('starts a login and sends the sms', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::sequence()
            ->push(['hash' => 'h1', 'captchaRequired' => false], 200)
            ->push(['hash' => 'h2', 'maskedCellNumber' => '*****123'], 200),
        'https://hb.cetelem.pt/api/auth/users/otp:send' => Http::response([], 200),
    ]);

    expect(app(CetelemAuthService::class)->startLogin($this->credentials))->toBe('h2');

    Http::assertSentCount(3);
    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://hb.cetelem.pt/api/auth/sessions'
            && $request->data() === ['fiscalNumber' => '000000000'],
        fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://hb.cetelem.pt/api/auth/sessions'
            && $request->data() === ['hash' => 'h1', 'password' => hash('sha256', 'secret')],
        fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://hb.cetelem.pt/api/auth/users/otp:send'
            && $request->data() === ['hash' => 'h2'],
    ]);
});

it('refuses a captcha challenge', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::response(['hash' => 'h1', 'captchaRequired' => true], 200),
    ]);

    expect(fn () => app(CetelemAuthService::class)->startLogin($this->credentials))
        ->toThrow(LoginFailed::class, 'a captcha is asked for; log in once at hb.cetelem.pt and retry later.');

    Http::assertSentCount(1);
});

it('rejects bad credentials', function (int $status) {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::sequence()
            ->push(['hash' => 'h1', 'captchaRequired' => false], 200)
            ->push([], $status),
    ]);

    expect(fn () => app(CetelemAuthService::class)->startLogin($this->credentials))
        ->toThrow(fn (LoginFailed $e) => expect($e)->not->toBeInstanceOf(PasswordExpired::class)
            ->and($e->getMessage())->toBe('the username or password was not accepted.'));

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'otp:send'));
})->with([401, 403]);

it('stops when the password has expired, wherever the body puts the code', function (int $status, array $body) {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::sequence()
            ->push(['hash' => 'h1', 'captchaRequired' => false], 200)
            ->push($body, $status),
        'https://hb.cetelem.pt/api/auth/users/otp:send' => Http::response([], 200),
    ]);

    expect(fn () => app(CetelemAuthService::class)->startLogin($this->credentials))
        ->toThrow(PasswordExpired::class, 'Cetelem says the password has expired. Change it at hb.cetelem.pt, then run again.');

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'otp:send'));
})->with([
    'a code beside the hash' => [200, ['code' => 'SEC018', 'hash' => 'h2']],
    'a code in a list of errors' => [400, ['errors' => [['code' => 'SEC018', 'message' => 'Expired']]]],
    'a code as the message' => [403, ['message' => 'SEC018']],
]);

it('fails when the login steps return no hash', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::response(['captchaRequired' => false], 200),
    ]);

    app(CetelemAuthService::class)->startLogin($this->credentials);
})->throws(ProviderResponseChanged::class, 'the login answered without a hash.');

it('lets a server error through as a request failure', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/sessions' => Http::response([], 500),
    ]);

    app(CetelemAuthService::class)->startLogin($this->credentials);
})->throws(RequestException::class);

it('completes a login with the code', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['jwt' => 'jwt-1'], 200),
    ]);

    expect(app(CetelemAuthService::class)->completeLogin('h2', '123456'))->toBe('jwt-1');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://hb.cetelem.pt/api/auth/users/otp:validate'
        && $request->data() === ['otp' => '123456', 'hash' => 'h2']);
});

it('rejects a code Cetelem does not accept', function (int $status) {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['message' => 'invalid'], $status),
    ]);

    app(CetelemAuthService::class)->completeLogin('h2', '000000');
})->with([400, 401, 410])->throws(CodeRejected::class, 'Cetelem did not accept the code.');

it('lets a validation server error through as a request failure', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response([], 503),
    ]);

    app(CetelemAuthService::class)->completeLogin('h2', '123456');
})->throws(RequestException::class);

it('fails when the jwt is missing', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/auth/users/otp:validate' => Http::response(['unexpected' => true], 200),
    ]);

    app(CetelemAuthService::class)->completeLogin('h2', '123456');
})->throws(ProviderResponseChanged::class, 'the login answered without a token.');
