<?php

namespace App\Cards\Providers\Unibanco;

use App\Cards\Providers\ProviderClient;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

abstract class AbstractUnibancoService extends ProviderClient
{
    protected const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:128.0) Gecko/20100101 Firefox/128.0';

    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.unibanco.base_url');
    }

    /**
     * A browser-like client on the shared cookie jar. Redirects are never followed because the login
     * flow reads them; absolute URLs (the B2C host) bypass the base URL and use the same jar.
     */
    protected function browser(#[\SensitiveParameter] CookieJar $jar): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withOptions(['cookies' => $jar, 'allow_redirects' => false])
            ->withUserAgent(self::USER_AGENT)
            ->connectTimeout(10)
            ->timeout(30);
    }
}
