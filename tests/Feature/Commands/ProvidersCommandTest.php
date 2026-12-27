<?php

use App\Cards\Contracts\StateStore;
use App\Cards\ProviderRegistry;
use Tests\Support\FakeProvider;

it('lists the demo with its code policy, its history and no credentials', function () {
    $tester = runCommand('providers');

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toMatch('/^\| Provider +\| Needs a code +\| History +\| Credentials +\|$/m')
        ->and($tester->getDisplay())->toMatch('/^\| demo +\| every login +\| 60 days +\| none +\|$/m')
        ->and($tester->getErrorOutput())->toBe('');
});

it('lists the variables a provider reads, and an unknown history', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => new FakeProvider($state));

    $tester = runCommand('providers');

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toMatch('/^\| fake +\| every login +\| unknown +\| FAKE_USERNAME, FAKE_PASSWORD +\|$/m');
});

it('lists Novobanco as approved in the app, with no code', function () {
    expect(runCommand('providers')->getDisplay())
        ->toMatch('/^\| novobanco +\| no, approve in the app +\| unknown +\| NOVOBANCO_USERNAME, NOVOBANCO_PASSWORD +\|$/m');
});
