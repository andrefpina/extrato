<?php

use App\Cards\CodePolicy;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\ProviderRegistry;
use App\Cards\State\NullStateStore;
use Illuminate\Filesystem\Filesystem;
use Tests\Support\FakeProvider;

beforeEach(function () {
    unsetEnvironment();
    terminal(false);

    // The fake each run makes, so a test can see what reached it.
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => $this->fake = new FakeProvider($state));

    $this->stateDirs = sys_get_temp_dir().'/extrato-state-'.bin2hex(random_bytes(4));
});

afterEach(function () {
    unsetEnvironment();
    (new Filesystem)->deleteDirectory($this->stateDirs);
});

it('lists the demo accounts, one label per line, with the code from EXTRATO_DEMO_CODE', function () {
    putenv('EXTRATO_DEMO_CODE=123456');

    $tester = runCommand('accounts', ['provider' => 'demo']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe("Demo credit …4321\nDemo debit …8765\n")
        ->and($tester->getErrorOutput())->toBe('');
});

it('asks at a terminal for the code the demo sent', function () {
    terminal(true);

    $this->artisan('accounts', ['provider' => 'demo'])
        ->expectsQuestion('Code sent to the demo; type 123456', '123456')
        ->expectsOutput('Demo credit …4321')
        ->expectsOutput('Demo debit …8765')
        ->assertExitCode(0);
});

it('refuses an unknown provider as bad usage', function () {
    $tester = runCommand('accounts', ['provider' => 'nope']);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Unknown provider \"nope\".\n");
});

it('ignores EXTRATO_DEMO_CODE for any provider but the demo', function () {
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    putenv('EXTRATO_DEMO_CODE=123456');

    $tester = runCommand('accounts', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toContain('run with a terminal (docker run -it …)')
        ->and($this->fake->credentials)->toEqual(new Credentials('fake-user', 'fake-password'));
});

it('asks at a terminal for a password missing from the environment', function () {
    putenv('FAKE_USERNAME=fake-user');
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake'])
        ->expectsQuestion('Password for Fake', 'typed-password')
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->expectsOutput('Fake card …1111')
        ->assertExitCode(0)
        ->run();

    expect($this->fake->credentials)->toEqual(new Credentials('fake-user', 'typed-password'));
});

it('asks at a terminal for a username missing from the environment', function () {
    putenv('FAKE_PASSWORD=fake-password');
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake'])
        ->expectsQuestion('Username for Fake', 'typed-user')
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->assertExitCode(0)
        ->run();

    expect($this->fake->credentials)->toEqual(new Credentials('typed-user', 'fake-password'));
});

it('asks for nothing when the provider sends no code', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => new FakeProvider($state, CodePolicy::Never));
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');

    $tester = runCommand('accounts', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe("Fake card …1111\n")
        ->and($tester->getErrorOutput())->toBe('');
});

it('stops before logging in when a credential is missing and there is no terminal', function () {
    putenv('FAKE_USERNAME=fake-user');

    $tester = runCommand('accounts', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toContain('FAKE_PASSWORD')
        ->and($tester->getErrorOutput())->not->toContain('FAKE_USERNAME')
        ->and($tester->getErrorOutput())->toContain('run with a terminal (docker run -it …)')
        ->and($this->fake->credentials)->toBeNull();
});

it('fails with the provider message, on one line, when the code is wrong', function () {
    putenv('EXTRATO_DEMO_CODE=000000');

    $tester = runCommand('accounts', ['provider' => 'demo']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Demo did not accept the code.\n");
});

it('keeps state in --state-dir, which wins over EXTRATO_STATE_DIR', function () {
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    putenv("EXTRATO_STATE_DIR={$this->stateDirs}/from-env");
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake', '--state-dir' => "{$this->stateDirs}/from-option"])
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->assertExitCode(0)
        ->run();
    $this->fake->state->put('probe', 'kept');

    expect("{$this->stateDirs}/from-option/probe")->toBeFile()
        ->and("{$this->stateDirs}/from-env")->not->toBeDirectory();
});

it('keeps state in EXTRATO_STATE_DIR without --state-dir', function () {
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    putenv("EXTRATO_STATE_DIR={$this->stateDirs}/from-env");
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake'])
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->assertExitCode(0)
        ->run();
    $this->fake->state->put('probe', 'kept');

    expect("{$this->stateDirs}/from-env/probe")->toBeFile();
});

it('keeps no state without --state-dir or EXTRATO_STATE_DIR', function () {
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake'])
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->assertExitCode(0)
        ->run();

    expect($this->fake->state)->toBeInstanceOf(NullStateStore::class);
});
