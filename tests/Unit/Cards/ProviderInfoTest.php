<?php

use App\Cards\CodePolicy;
use App\Cards\ProviderInfo;

it('names its credential variables after the provider, in upper case', function () {
    $info = new ProviderInfo('cetelem', 'Cetelem', CodePolicy::EveryLogin, 90);

    expect($info->credentialVariables())->toBe(['CETELEM_USERNAME', 'CETELEM_PASSWORD']);
});

it('needs credentials unless told otherwise', function () {
    expect((new ProviderInfo('cetelem', 'Cetelem', CodePolicy::EveryLogin, 90))->needsCredentials)->toBeTrue()
        ->and((new ProviderInfo('demo', 'Demo', CodePolicy::Never, null, needsCredentials: false))->needsCredentials)->toBeFalse();
});
