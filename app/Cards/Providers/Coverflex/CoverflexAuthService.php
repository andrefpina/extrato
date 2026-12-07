<?php

namespace App\Cards\Providers\Coverflex;

use App\Cards\Credentials;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

final class CoverflexAuthService extends AbstractCoverflexService
{
    /**
     * Log in with the password, plus the code or else the remembered-device token.
     *
     * @return string|null the JWT, or null when Coverflex wants a code
     *
     * @throws LoginFailed when Coverflex refuses the email or password
     * @throws CodeRejected when Coverflex refuses a login that sent a code
     * @throws ProviderResponseChanged when a successful login has no token
     * @throws RequestException|ConnectionException
     */
    public function attemptLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] ?string $otp = null,
        #[\SensitiveParameter] ?string $userAgentToken = null,
    ): ?string {
        $response = $this->executeLogin($credentials, $otp, $userAgentToken);

        if ($this->isOtpRequired($response)) {
            return null;
        }

        if ($this->isInvalidCredentials($response)) {
            throw $otp === null
                ? new LoginFailed('the email or password was not accepted.')
                : new CodeRejected('the code was not accepted.');
        }

        $response->throw();

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            throw new ProviderResponseChanged('the login answered without a token.');
        }

        return $token;
    }

    /**
     * @throws ConnectionException
     */
    private function executeLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] ?string $otp,
        #[\SensitiveParameter] ?string $userAgentToken,
    ): Response {
        $payload = [
            'email' => $credentials->username,
            'password' => $credentials->password,
        ];

        if ($otp !== null && $otp !== '') {
            $payload['otp'] = $otp;
        } elseif ($userAgentToken !== null && $userAgentToken !== '') {
            $payload['user_agent_token'] = $userAgentToken;
        }

        return $this->client()->post('/employee/sessions', $payload);
    }

    private function isOtpRequired(Response $response): bool
    {
        return $response->accepted() && (bool) $response->json('otp_channel');
    }

    private function isInvalidCredentials(Response $response): bool
    {
        return in_array($response->status(), [401, 403], true);
    }

    /**
     * Ask Coverflex to remember this device. A refusal is not an error: the
     * login stands, and the next one asks for a code again.
     *
     * @return array{token: string, user_agent_token: string|null}
     *
     * @throws ConnectionException
     */
    public function registerTrustedDevice(#[\SensitiveParameter] string $token): array
    {
        $response = $this->client()
            ->withToken($token)
            ->post('/employee/sessions/trust-user-agent');

        if (! $response->successful()) {
            return ['token' => $token, 'user_agent_token' => null];
        }

        $newToken = $response->json('token');
        $userAgentToken = $response->json('user_agent_token');

        return [
            'token' => is_string($newToken) && $newToken !== '' ? $newToken : $token,
            'user_agent_token' => is_string($userAgentToken) && $userAgentToken !== '' ? $userAgentToken : null,
        ];
    }

    /**
     * @return string|null the id of the meal pocket, or null when there is none
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws ProviderResponseChanged when the answer has no pocket list, or the meal pocket no id
     */
    public function fetchMealPocketId(#[\SensitiveParameter] string $token): ?string
    {
        $response = $this->client()
            ->withToken($token)
            ->get('/employee/pockets');

        $response->throw();

        $pockets = $response->json('pockets');

        if (! is_array($pockets)) {
            throw new ProviderResponseChanged('the pockets answer has no pocket list.');
        }

        foreach ($pockets as $pocket) {
            if (! is_array($pocket) || ! in_array($pocket['type'] ?? null, ['meal', 'meals'], true)) {
                continue;
            }

            $id = $pocket['id'] ?? null;

            if (! is_string($id) || $id === '') {
                throw new ProviderResponseChanged('the meal pocket has no id.');
            }

            return $id;
        }

        return null;
    }
}
