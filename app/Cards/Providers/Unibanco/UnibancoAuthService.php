<?php

namespace App\Cards\Providers\Unibanco;

use App\Cards\Credentials;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;

final class UnibancoAuthService extends AbstractUnibancoService
{
    public function __construct(private readonly UnibancoPageParser $parser) {}

    /**
     * Run the Azure B2C login and return the cookie jar holding the homebanking session.
     *
     * @throws LoginFailed when Unibanco refuses the username or password
     * @throws ProviderResponseChanged when a step answers in a way the flow does not know
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): CookieJar
    {
        $jar = new CookieJar;

        $home = $this->browser($jar)->get('/');
        $this->expectStatus($home, 200, 1);

        if ($this->parser->asksForSmsToken($home->body())) {
            throw $this->flowChanged(1);
        }

        try {
            $authorizeUrl = $this->parser->authorizeUrl($home->body(), $credentials->username);
        } catch (ProviderResponseChanged $exception) {
            throw $this->flowChanged(1, $exception);
        }

        $authorize = $this->browser($jar)->get($authorizeUrl);
        $this->expectStatus($authorize, 200, 2);

        try {
            $settings = $this->parser->b2cSettings($authorize->body());
        } catch (ProviderResponseChanged $exception) {
            throw $this->flowChanged(2, $exception);
        }

        $b2c = parse_url($authorizeUrl, PHP_URL_SCHEME).'://'.parse_url($authorizeUrl, PHP_URL_HOST);
        $query = http_build_query(['tx' => $settings['transId'], 'p' => $settings['policy']], '', '&', PHP_QUERY_RFC3986);

        $this->assertCredentialsAccepted($this->browser($jar)
            ->asForm()
            ->withHeaders(['X-CSRF-TOKEN' => $settings['csrf'], 'X-Requested-With' => 'XMLHttpRequest'])
            ->post("{$b2c}{$settings['tenant']}/SelfAsserted?{$query}", [
                'request_type' => 'RESPONSE',
                'logonIdentifier' => $credentials->username,
                'password' => $credentials->password,
            ]));

        $confirmQuery = http_build_query([
            'rememberMe' => 'false',
            'csrf_token' => $settings['csrf'],
            'tx' => $settings['transId'],
            'p' => $settings['policy'],
        ], '', '&', PHP_QUERY_RFC3986);

        $confirmed = $this->browser($jar)->get("{$b2c}{$settings['tenant']}/api/CombinedSigninAndSignup/confirmed?{$confirmQuery}");
        $this->expectStatus($confirmed, 302, 4);

        $idToken = $this->idTokenFrom($confirmed);

        $login = $this->browser($jar)->asForm()->post('/HomePublic/Login', ['id_token' => $idToken]);
        $this->expectStatus($login, 302, 5);

        if (parse_url($login->header('Location'), PHP_URL_PATH) !== '/area-cliente') {
            throw $this->flowChanged(5);
        }

        return $jar;
    }

    private function assertCredentialsAccepted(Response $response): void
    {
        $status = $response->json('status');

        if (! is_scalar($status)) {
            throw $this->flowChanged(3);
        }

        if ((string) $status !== '200') {
            throw new LoginFailed('the username or password was not accepted.');
        }
    }

    private function idTokenFrom(#[\SensitiveParameter] Response $response): string
    {
        parse_str((string) parse_url($response->header('Location'), PHP_URL_FRAGMENT), $fragment);

        $idToken = $fragment['id_token'] ?? null;

        if (! is_string($idToken) || $idToken === '') {
            throw $this->flowChanged(4);
        }

        return $idToken;
    }

    private function expectStatus(Response $response, int $status, int $step): void
    {
        if ($response->status() !== $status) {
            throw $this->flowChanged($step);
        }
    }

    private function flowChanged(int $step, ?ProviderResponseChanged $previous = null): ProviderResponseChanged
    {
        return new ProviderResponseChanged("the login flow changed at step {$step}.", previous: $previous);
    }
}
