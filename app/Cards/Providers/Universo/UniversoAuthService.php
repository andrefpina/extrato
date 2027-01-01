<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use LogicException;

final class UniversoAuthService extends AbstractUniversoService
{
    /**
     * Log in, answering the challenge of an earlier attempt when given its code.
     *
     * @return string|AuthContext the access token, or the challenge to answer with the code Universo sent
     *
     * @throws LoginFailed when Universo refuses the username or password
     * @throws CodeRejected when Universo refuses a login that sent a code
     * @throws ProviderResponseChanged when the answer has no token, or no readable challenge
     * @throws LogicException when a code comes without the challenge it answers
     * @throws RequestException|ConnectionException
     */
    public function attemptLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] ?string $otp = null,
        #[\SensitiveParameter] ?AuthContext $context = null,
    ): string|AuthContext {
        $loginId = $context->loginId ?? (string) Str::uuid();
        $challenge = $this->challengeHeader($otp, $context);

        $this->checkAvailability($credentials, $loginId);

        $response = $this->client()
            ->withHeader('X-MFAAuthorization', $challenge)
            ->post('/api/v2/identity/users/security/login', [
                'loginId' => $loginId,
                'username' => $credentials->username,
                'password' => $credentials->password,
            ]);

        if ($response->successful()) {
            return $this->token($response);
        }

        if ($response->status() === 423) {
            return $this->challenge($response, $loginId);
        }

        if ($this->isRefusal($response)) {
            throw $this->hasCode($otp)
                ? new CodeRejected('the code was not accepted.')
                : new LoginFailed('the username or password was not accepted.');
        }

        $response->throw();

        throw new ProviderResponseChanged('the login answered with an unexpected status.');
    }

    /**
     * Universo refuses a login with 401 or 403, or with a 400 whose JSON
     * body has an `error` key, such as invalid_grant. Any other 400 is not
     * a refusal.
     */
    private function isRefusal(Response $response): bool
    {
        if (in_array($response->status(), [401, 403], true)) {
            return true;
        }

        $body = $response->json();

        return $response->status() === 400 && is_array($body) && array_key_exists('error', $body);
    }

    /**
     * The X-MFAAuthorization header: just the token type to start a login,
     * plus the operation and the code joined to the server secret to answer
     * its challenge.
     *
     * @throws LogicException when a code comes without the challenge it answers
     */
    private function challengeHeader(#[\SensitiveParameter] ?string $otp, #[\SensitiveParameter] ?AuthContext $context): string
    {
        $payload = ['tokenType' => 'Otp'];

        if ($this->hasCode($otp)) {
            if ($context === null) {
                throw new LogicException('A code needs the challenge of the login that asked for it.');
            }

            $payload['operationId'] = $context->operationId;
            $payload['secret'] = base64_encode($otp.'_'.$context->serverSecret);
        }

        return base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @phpstan-assert-if-true non-empty-string $otp
     */
    private function hasCode(#[\SensitiveParameter] ?string $otp): bool
    {
        return $otp !== null && $otp !== '';
    }

    /**
     * @throws ProviderResponseChanged when the answer has no token
     */
    private function token(Response $response): string
    {
        $token = $response->json('accessToken');

        if (! is_string($token) || $token === '') {
            throw new ProviderResponseChanged('the login answered without a token.');
        }

        return $token;
    }

    /**
     * @throws ProviderResponseChanged when the answer has no operation or server secret
     */
    private function challenge(Response $response, string $loginId): AuthContext
    {
        $operationId = $response->json('operationId');
        $secret = $response->json('secret');

        if (! $this->isPart($operationId) || ! $this->isPart($secret)) {
            throw new ProviderResponseChanged('the login asked for a code without a readable challenge.');
        }

        return new AuthContext((string) $operationId, (string) $secret, $loginId);
    }

    /**
     * @phpstan-assert-if-true non-empty-string|int $value
     */
    private function isPart(#[\SensitiveParameter] mixed $value): bool
    {
        return (is_string($value) && $value !== '') || is_int($value);
    }

    /**
     * @throws RequestException|ConnectionException
     */
    private function checkAvailability(#[\SensitiveParameter] Credentials $credentials, string $loginId): void
    {
        $response = $this->client()->post('/hb/api/token', [
            'data' => [
                'loginId' => $loginId,
                'username' => $credentials->username,
                'password' => $credentials->password,
            ],
            'endpoint' => 'https://my.universo.pt/api',
        ]);

        $response->throw();
    }
}
