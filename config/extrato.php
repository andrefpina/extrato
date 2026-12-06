<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Timezone
    |--------------------------------------------------------------------------
    |
    | Movement dates and the --from and --to range are read in this timezone.
    |
    */

    'timezone' => 'Europe/Lisbon',

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Where each provider's API lives.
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
        'unibanco' => [
            'base_url' => 'https://homebanking.unibanco.pt',
        ],
    ],

];
