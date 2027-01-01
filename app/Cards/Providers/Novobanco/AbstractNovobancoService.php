<?php

namespace App\Cards\Providers\Novobanco;

use App\Cards\Providers\ProviderClient;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

abstract class AbstractNovobancoService extends ProviderClient
{
    protected const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:128.0) Gecko/20100101 Firefox/128.0';

    /**
     * The text of the page Novobanco's firewall answers with when it
     * rejects a request.
     */
    protected const string BLOCKED_TEXT = 'The requested URL was rejected';

    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.novobanco.base_url');
    }

    /**
     * A client that sends what a browser sends, on the given cookie jar.
     * Unlike the shared client, it neither asks for nor sends JSON, as the
     * login pages are HTML forms. Redirects are never followed, because the
     * login reads them and a redirect anywhere else means the session ended.
     */
    protected function browser(#[\SensitiveParameter] CookieJar $jar): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withOptions(['cookies' => $jar, 'allow_redirects' => false])
            ->withUserAgent(self::USER_AGENT)
            ->connectTimeout(10)
            ->timeout(30);
    }

    /**
     * The browser client, sending the Referer Novobanco routes the request
     * on.
     */
    protected function referred(#[\SensitiveParameter] CookieJar $jar, string $referer): PendingRequest
    {
        return $this->browser($jar)->withHeaders(['Referer' => $referer]);
    }

    /**
     * A Novobanco path as a URL on the configured host, for a Referer.
     */
    protected function pageUrl(string $path): string
    {
        return rtrim($this->baseUrl(), '/').$path;
    }

    protected function isBlocked(Response $response): bool
    {
        return str_contains($response->body(), self::BLOCKED_TEXT);
    }
}
