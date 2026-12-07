<?php

namespace App\Cards\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * The HTTP client the providers share: their base URL, JSON both ways,
 * and timeouts.
 */
abstract class ProviderClient
{
    abstract protected function baseUrl(): string;

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(30);
    }
}
