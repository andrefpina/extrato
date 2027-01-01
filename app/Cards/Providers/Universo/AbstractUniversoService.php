<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Exceptions\ProviderUnderMaintenance;
use App\Cards\Providers\ProviderClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

abstract class AbstractUniversoService extends ProviderClient
{
    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.universo.base_url');
    }

    /**
     * Every request fails with ProviderUnderMaintenance when Universo
     * answers with its maintenance page, before the caller reads the
     * status, so the page is never taken for a refused login or an HTTP
     * error.
     */
    protected function client(): PendingRequest
    {
        return parent::client()
            ->withHeader('X-Channel', 'APP')
            ->afterResponse(function (Response $response): null {
                if ($this->isMaintenancePage($response)) {
                    throw new ProviderUnderMaintenance('under maintenance; try again later.');
                }

                // Null keeps the response as it is.
                return null;
            });
    }

    /**
     * While down for maintenance, Universo answers every URL with an HTML
     * error page whose title says it is "em manutenção".
     */
    private function isMaintenancePage(Response $response): bool
    {
        if (! $response->failed() || ! str_starts_with(strtolower($response->header('Content-Type')), 'text/html')) {
            return false;
        }

        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $response->body(), $title) !== 1) {
            return false;
        }

        return Str::contains(html_entity_decode($title[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'em manutenção', ignoreCase: true);
    }
}
