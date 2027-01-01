<?php

namespace App\Cards\Providers\Novobanco;

use App\Cards\Credentials;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\LoginNotApproved;
use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The Novobanco homebanking login: the PIN form, then an approval in the
 * Novobanco app. start() goes as far as the challenge page that waits for
 * the approval, and finish() waits for it and opens the session. Each
 * request is sent once, and redirects are read, never followed, so a
 * failed attempt can't repeat and lock the account.
 */
final class NovobancoAuthService extends AbstractNovobancoService
{
    /**
     * The Referer of the first request. Novobanco routes on it, and its
     * login page holds the form with selo only when the request comes from
     * the public site.
     */
    private const string PUBLIC_SITE_URL = 'https://www.novobanco.pt/';

    private const int POLL_SECONDS = 5;

    private const int APPROVAL_SECONDS = 90;

    /**
     * The HMAC message of the installation id sent as FP.
     */
    private const string INSTALLATION_LABEL = 'extrato-novobanco';

    /**
     * @var list<string>
     */
    private const array ASP_NET_FIELDS = ['__sf', '__VIEWSTATE', '__VIEWSTATEGENERATOR', '__EVENTVALIDATION'];

    /**
     * @var list<string>
     */
    private const array CHALLENGE_FIELDS = [...self::ASP_NET_FIELDS, '__EVENTTARGET', '__EVENTARGUMENT', 'M$ctl02$hfPushToken'];

    public function __construct(private readonly NovobancoPageParser $parser = new NovobancoPageParser) {}

    /**
     * Steps 1 to 6: open the login page, send the PIN and the username, and
     * start the approval in the app, which Novobanco then asks for.
     *
     * @throws LoginFailed when the username is empty or the password is not 6 digits, before any request, or when Novobanco shows the PIN form again
     * @throws ProviderResponseChanged when a step answers in a way the login doesn't know, or is blocked
     * @throws ConnectionException
     */
    public function start(#[\SensitiveParameter] Credentials $credentials): NovobancoChallenge
    {
        $this->checkCredentials($credentials);

        $jar = new CookieJar;

        $start = $this->expectPage($this->referred($jar, self::PUBLIC_SITE_URL)->get('/web/LoginHandler/Login.aspx'), 200, 1);
        $startFields = $this->hiddenFields($start, 1, ['selo']);

        $pinForm = $this->expectPage($this->referred($jar, $this->pageUrl('/web/LoginHandler/Login.aspx'))->asForm()->post('/web/PTPW1/tpl.asp', $startFields), 200, 2);
        $pinFields = $this->hiddenFields($pinForm, 2, ['SRV', 'selo', 'AvisaBrowser', 'pin', 'nx']);
        $pinEncoding = $this->parse(fn (): array => $this->parser->pinEncoding($pinForm->body()), 2);
        $nx = $this->parse(fn (): string => NovobancoPin::encode($pinEncoding['id'], $pinEncoding['key'], $credentials->password), 2);

        $accepted = $this->expectPage($this->browser($jar)->asForm()->post('/web/PTPW1/tpl.asp', [
            ...$pinFields,
            'selo' => (string) CarbonImmutable::now()->getTimestampMs(),
            'pin' => '',
            'nx' => $nx,
            'ad' => $credentials->username,
            'FP' => $this->installationId($credentials->username),
        ]), 200, 3);

        if ($this->parser->hasInput($accepted->body(), 'nx')) {
            throw new LoginFailed('the username or PIN was not accepted.');
        }

        $servicePath = $this->parse(fn (): string => $this->parser->redirectPath($accepted->body()), 3);

        $service = $this->expectPage($this->browser($jar)->get($servicePath), 200, 4);
        $serviceFields = $this->hiddenFields($service, 4, self::ASP_NET_FIELDS);
        $serviceUrl = $this->pageUrl($servicePath);

        $postBack = $this->expectPage($this->referred($jar, $serviceUrl)->asForm()->post('/web/PTPW3/service.aspx/2683', [
            ...$serviceFields,
            'M$B$btnPostBack' => '',
        ]), 302, 5);
        $challengePath = $this->location($postBack, 5, '/web/PTPW3/Login/LoginDesafio.aspx');

        $challenge = $this->expectPage($this->referred($jar, $serviceUrl)->get($challengePath), 200, 6);
        $challengeFields = $this->hiddenFields($challenge, 6, self::CHALLENGE_FIELDS);
        $push = $this->parse(fn (): array => $this->parser->pushSettings($challenge->body()), 6);

        return new NovobancoChallenge($jar, $push['token'], $push['handlerPush'], $this->pageUrl($challengePath), $challengeFields);
    }

    /**
     * Steps 7 to 9: wait for the approval in the app, at most 90 seconds
     * from now, then confirm the login and open the session.
     *
     * @return CookieJar the cookies of the session
     *
     * @throws LoginNotApproved when the approval is refused, expires or fails, or doesn't come in 90 seconds
     * @throws ProviderResponseChanged when a step answers in a way the login doesn't know, or is blocked
     * @throws LogicException when the challenge holds a URL outside /web/ on the Novobanco host, or lacks a field of the challenge form
     * @throws ConnectionException
     */
    public function finish(#[\SensitiveParameter] NovobancoChallenge $challenge): CookieJar
    {
        [$handlerPath, $challengeUrl] = $this->restored($challenge);
        $jar = $challenge->cookies;

        $this->awaitApproval($jar, $handlerPath, $challengeUrl, $challenge->pushToken);

        $confirmed = $this->expectPage($this->referred($jar, $challengeUrl)->asForm()->post('/web/PTPW3/Login/LoginDesafio.aspx', [
            ...$challenge->fields,
            'M$ctl02$hfPushToken' => $challenge->pushToken,
            'M$ctl02$System.Web.UI.HtmlControls.HtmlGenericControl_btnConf' => 'Confirmar',
        ]), 302, 8);
        $sessionPath = $this->location($confirmed, 8);

        $session = $this->expectPage($this->referred($jar, $challengeUrl)->get($sessionPath), 302, 9);
        $homePath = $this->location($session, 9, '/web/PTPW1/tpl.asp');
        $home = $this->expectPage($this->referred($jar, $challengeUrl)->get($homePath), 200, 9);
        $landingPath = $this->parse(fn (): string => $this->parser->locationHref($home->body()), 9);
        $this->expectPage($this->browser($jar)->get($landingPath), 200, 9);

        return $jar;
    }

    /**
     * The handler path and the challenge page's URL of a challenge that may
     * have been restored from a pending login. They go through the same
     * checks as the URLs the pages send, so a changed pending login can't
     * send the session cookies anywhere else.
     *
     * @return array{string, string}
     *
     * @throws LogicException when either is not a /web/ path on the Novobanco host, or a field of the challenge form is missing
     */
    private function restored(#[\SensitiveParameter] NovobancoChallenge $challenge): array
    {
        foreach (self::CHALLENGE_FIELDS as $name) {
            if (! array_key_exists($name, $challenge->fields)) {
                throw new LogicException('The pending login lacks a field of the Novobanco challenge form.');
            }
        }

        try {
            return [
                $this->parser->path($challenge->handlerPath),
                $this->pageUrl($this->parser->path($this->withoutOrigin($challenge->challengeUrl))),
            ];
        } catch (ProviderResponseChanged) {
            throw new LogicException('The pending login holds a URL outside /web/ on the Novobanco host.');
        }
    }

    /**
     * Polls the push handler every 5 seconds, for at most 90 seconds, until
     * the approval in the app is settled.
     *
     * @throws LoginNotApproved
     * @throws ProviderResponseChanged
     */
    private function awaitApproval(#[\SensitiveParameter] CookieJar $jar, string $handlerPath, string $referer, #[\SensitiveParameter] string $token): void
    {
        $deadline = CarbonImmutable::now()->addSeconds(self::APPROVAL_SECONDS);
        $url = $handlerPath.'&idPedido='.rawurlencode($token);

        while (true) {
            $response = $this->expectPage($this->referred($jar, $referer)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'X-Security-Request' => 'required'])
                ->get($url), 200, 7);

            $approval = $this->approval($response);

            if ($approval === NovobancoApproval::Approved) {
                return;
            }

            if ($approval !== NovobancoApproval::Pending) {
                throw new LoginNotApproved(match ($approval) {
                    NovobancoApproval::Refused => 'the login was refused in the app.',
                    NovobancoApproval::Expired => 'the approval in the app expired.',
                    NovobancoApproval::Failed => 'the approval in the app failed.',
                });
            }

            if (CarbonImmutable::now()->addSeconds(self::POLL_SECONDS)->greaterThan($deadline)) {
                throw new LoginNotApproved('the login was not approved in the app within 90 seconds.');
            }

            Sleep::for(self::POLL_SECONDS)->seconds();
        }
    }

    /**
     * @throws ProviderResponseChanged when the Estado is not one it knows
     */
    private function approval(Response $response): NovobancoApproval
    {
        $estado = $response->json('Estado');

        if (is_string($estado) && ctype_digit($estado)) {
            $estado = (int) $estado;
        }

        $approval = is_int($estado) ? NovobancoApproval::tryFrom($estado) : null;

        if ($approval === null) {
            throw $this->flowChanged(7);
        }

        return $approval;
    }

    /**
     * The response, unless Novobanco blocked it or answered with another
     * status.
     *
     * @throws ProviderResponseChanged
     */
    private function expectPage(Response $response, int $status, int $step): Response
    {
        if ($this->isBlocked($response)) {
            throw new ProviderResponseChanged("the login was blocked at step {$step}.");
        }

        if ($response->status() !== $status) {
            throw $this->flowChanged($step);
        }

        return $response;
    }

    /**
     * The hidden fields of the page's first form, which must hold every
     * name required.
     *
     * @param  list<string>  $required
     * @return array<string, string>
     *
     * @throws ProviderResponseChanged
     */
    private function hiddenFields(Response $response, int $step, array $required): array
    {
        $fields = $this->parse(fn (): array => $this->parser->hiddenFields($response->body()), $step);

        foreach ($required as $name) {
            if (! array_key_exists($name, $fields)) {
                throw $this->flowChanged($step);
            }
        }

        return $fields;
    }

    /**
     * The redirect's Location as a /web/ path. An absolute URL is accepted
     * only on the configured Novobanco host.
     *
     * @throws ProviderResponseChanged
     */
    private function location(Response $response, int $step, ?string $expectedPath = null): string
    {
        $path = $this->parse(fn (): string => $this->parser->path($this->withoutOrigin($response->header('Location'))), $step);

        if ($expectedPath !== null && parse_url($path, PHP_URL_PATH) !== $expectedPath) {
            throw $this->flowChanged($step);
        }

        return $path;
    }

    /**
     * The URL without the configured origin, when it starts with it; as it
     * is otherwise, for the /web/ check to refuse.
     */
    private function withoutOrigin(string $url): string
    {
        $origin = rtrim($this->baseUrl(), '/');

        return strncasecmp($url, "{$origin}/", strlen($origin) + 1) === 0 ? substr($url, strlen($origin)) : $url;
    }

    /**
     * Reads a page, turning what the reader refuses into a changed flow at
     * the step.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     *
     * @throws ProviderResponseChanged
     */
    private function parse(Closure $read, int $step): mixed
    {
        try {
            return $read();
        } catch (ProviderResponseChanged|InvalidArgumentException $e) {
            throw $this->flowChanged($step, $e);
        }
    }

    /**
     * An id of extrato's own for this installation, sent as FP where the
     * site sends one of its own. It is not a browser fingerprint. extrato
     * has no key of its own and keeps no state for it, so it is made from
     * the username alone: the same login always sends the same id.
     */
    private function installationId(#[\SensitiveParameter] string $username): string
    {
        return substr(hash_hmac('sha256', self::INSTALLATION_LABEL, $username), 0, 32);
    }

    /**
     * Checked before any request, as failed attempts may lock the account.
     *
     * @throws LoginFailed when the username is empty or the password is not the 6-digit PIN
     */
    private function checkCredentials(#[\SensitiveParameter] Credentials $credentials): void
    {
        if ($credentials->username === '') {
            throw new LoginFailed('the username is empty.');
        }

        if (preg_match('/\A\d{6}\z/', $credentials->password) !== 1) {
            throw new LoginFailed('the password must be the 6-digit PIN.');
        }
    }

    private function flowChanged(int $step, ?Throwable $previous = null): ProviderResponseChanged
    {
        return new ProviderResponseChanged("the login changed at step {$step}.", previous: $previous);
    }
}
