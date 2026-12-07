<?php

namespace App\Cards\Providers\Cetelem;

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\PasswordExpired;
use App\Cards\Exceptions\ProviderResponseChanged;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

final class CetelemAuthService extends AbstractCetelemService
{
    /**
     * Check the credentials and make Cetelem send the sms code.
     *
     * @return string The hash that the code has to be validated against.
     *
     * @throws LoginFailed when Cetelem refuses the username or password, or asks for a captcha
     * @throws PasswordExpired when Cetelem wants the password changed first
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function startLogin(#[\SensitiveParameter] Credentials $credentials): string
    {
        $started = $this->client()->post('/api/auth/sessions', [
            'fiscalNumber' => $credentials->username,
        ]);
        $this->failOnRejection($started);

        if ($started->json('captchaRequired') === true) {
            throw new LoginFailed('a captcha is asked for; log in once at hb.cetelem.pt and retry later.');
        }

        $authenticated = $this->client()->put('/api/auth/sessions', [
            'hash' => $this->hashFrom($started),
            'password' => hash('sha256', $credentials->password),
        ]);

        // Which field carries the code is unknown, so the whole body is searched, whatever the status.
        if (str_contains($authenticated->body(), '"SEC018"')) {
            throw new PasswordExpired('Cetelem says the password has expired. Change it at hb.cetelem.pt, then run again.');
        }

        $this->failOnRejection($authenticated);

        $hash = $this->hashFrom($authenticated);

        $this->client()->post('/api/auth/users/otp:send', ['hash' => $hash])->throw();

        return $hash;
    }

    /**
     * Exchange the sms code for the session token. The hash serves one
     * attempt only, so a refused code ends the login.
     *
     * @return string The JWT.
     *
     * @throws CodeRejected
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function completeLogin(#[\SensitiveParameter] string $hash, #[\SensitiveParameter] string $otp): string
    {
        $response = $this->client()->post('/api/auth/users/otp:validate', [
            'otp' => $otp,
            'hash' => $hash,
        ]);

        if ($response->clientError()) {
            throw new CodeRejected('Cetelem did not accept the code.');
        }

        $response->throw();

        $jwt = $response->json('jwt');

        if (! is_string($jwt) || $jwt === '') {
            throw new ProviderResponseChanged('the login answered without a token.');
        }

        return $jwt;
    }

    /**
     * @throws LoginFailed
     * @throws RequestException
     */
    private function failOnRejection(#[\SensitiveParameter] Response $response): void
    {
        if (in_array($response->status(), [401, 403], true)) {
            throw new LoginFailed('the username or password was not accepted.');
        }

        $response->throw();
    }

    /**
     * @throws ProviderResponseChanged
     */
    private function hashFrom(#[\SensitiveParameter] Response $response): string
    {
        $hash = $response->json('hash');

        if (! is_string($hash) || $hash === '') {
            throw new ProviderResponseChanged('the login answered without a hash.');
        }

        return $hash;
    }
}
