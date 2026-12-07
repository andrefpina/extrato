<?php

namespace App\Cards\Providers\Cetelem;

use App\Cards\Providers\ProviderClient;
use Illuminate\Http\Client\PendingRequest;

abstract class AbstractCetelemService extends ProviderClient
{
    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.cetelem.base_url');
    }

    /**
     * The client for every call after login.
     */
    protected function api(#[\SensitiveParameter] string $jwt): PendingRequest
    {
        return $this->client()
            ->withToken($jwt)
            ->withHeader('Source', 'homebanking');
    }
}
