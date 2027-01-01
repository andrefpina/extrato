<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Where each provider's API lives. For Novobanco it is the online banking
    | site: its login reads the site's pages, and every request stays on this
    | host, under /web/.
    |
    */

    'providers' => [
        'coverflex' => [
            'base_url' => 'https://menhir-api.coverflex.com/api',
        ],
        'universo' => [
            'base_url' => 'https://my.universo.pt',
        ],
        'cetelem' => [
            'base_url' => 'https://hb.cetelem.pt',
        ],
        'novobanco' => [
            'base_url' => 'https://sec.novobanco.pt',
        ],
    ],

];
