<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Providers\ProviderClient;
use Illuminate\Http\Client\PendingRequest;

abstract class AbstractUniversoService extends ProviderClient
{
    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.universo.base_url');
    }

    protected function client(): PendingRequest
    {
        return parent::client()->withHeader('X-Channel', 'APP');
    }
}
