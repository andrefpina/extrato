<?php

use App\Cards\CodePolicy;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\ProviderRegistry;
use App\Cards\State\NullStateStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Support\FakeProvider;

beforeEach(function () {
    unsetEnvironment();
    terminal(false);

    // The fake each run makes, so a test can see what reached it; null
    // until a run makes one.
    $this->fake = null;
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

it('makes no state folder for an unknown provider', function () {
    $tester = runCommand('accounts', ['provider' => 'nope', '--state-dir' => "{$this->stateDirs}/state"]);

    expect($tester->getStatusCode())->toBe(2)
        ->and("{$this->stateDirs}/state")->not->toBeDirectory();
});

it('lists the accounts under -q too', function () {
    putenv('EXTRATO_DEMO_CODE=123456');

    $tester = runCommand('accounts', ['provider' => 'demo'], ['verbosity' => OutputInterface::VERBOSITY_QUIET]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe("Demo credit …4321\nDemo debit …8765\n");
});

it('lists the accounts of a provider that keeps no state, whatever the state folder', function (string $folder) {
    putenv('EXTRATO_DEMO_CODE=123456');

    $tester = runCommand('accounts', ['provider' => 'demo', '--state-dir' => $folder]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe("Demo credit …4321\nDemo debit …8765\n")
        ->and($tester->getErrorOutput())->toBe('')
        ->and("{$this->stateDirs}/missing")->not->toBeDirectory();
})->with([
    'one it cannot write to' => fn () => readOnlyFolder("{$this->stateDirs}/state"),
    'one it cannot create' => fn () => readOnlyFolder("{$this->stateDirs}/read-only").'/state',
    'one that is missing' => fn () => "{$this->stateDirs}/missing",
]);

it('writes what a login warns of on standard error, and goes on', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => new FakeProvider($state, CodePolicy::Never, warnings: ['the device could not be remembered.']));
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');

    $tester = runCommand('accounts', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe("Fake card …1111\n")
        ->and($tester->getErrorOutput())->toBe("Warning: Fake: the device could not be remembered.\n");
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
        ->and($tester->getErrorOutput())->toBe("Demo: Demo did not accept the code.\n");
});

it('sums up an error from accounts() in one line', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => new FakeProvider($state, CodePolicy::Never, fn () => throw new ConnectionException('cURL error 6: S3cret!')));
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');

    $tester = runCommand('accounts', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Could not reach Fake.\n");
});

it('treats --no-interaction as no terminal, even at one', function () {
    putenv('FAKE_USERNAME=fake-user');
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake', '--no-interaction' => true])
        ->expectsOutputToContain('Set FAKE_PASSWORD, or run with a terminal')
        ->assertExitCode(1);
});

it('sends prompts to standard error', function () {
    putenv('EXTRATO_DEMO_CODE=123456');

    $tester = runCommand('accounts', ['provider' => 'demo']);

    expect(promptOutput())->toBe($tester->getOutput()->getErrorOutput());
});

it('keeps state in --state-dir, which wins over EXTRATO_STATE_DIR', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => $this->fake = new FakeProvider($state, CodePolicy::UntilDeviceRemembered));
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
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => $this->fake = new FakeProvider($state, CodePolicy::UntilDeviceRemembered));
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
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => $this->fake = new FakeProvider($state, CodePolicy::UntilDeviceRemembered));
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    terminal(true);

    $this->artisan('accounts', ['provider' => 'fake'])
        ->expectsQuestion('Code for Fake', FakeProvider::CODE)
        ->assertExitCode(0)
        ->run();

    expect($this->fake->state)->toBeInstanceOf(NullStateStore::class);
});
