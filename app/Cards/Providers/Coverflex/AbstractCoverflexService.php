<?php

namespace App\Cards\Providers\Coverflex;

use App\Cards\Providers\ProviderClient;

abstract class AbstractCoverflexService extends ProviderClient
{
    protected function baseUrl(): string
    {
        return config()->string('extrato.providers.coverflex.base_url');
    }
}
