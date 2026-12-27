<?php

namespace App\Commands\Concerns;

use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\Exceptions\StateNotSaved;
use App\Cards\Exceptions\UnknownProvider;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Session;
use App\Cards\State\FileStateStore;
use App\Cards\State\NullStateStore;
use App\Cli\Terminal;
use App\Commands\MissingInput;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Logs in to a provider from the terminal. Credentials come from the
 * environment or a prompt, codes from a hidden prompt (or, for the demo
 * only, EXTRATO_DEMO_CODE), and every prompt goes to standard error. A
 * login approved in the provider's app needs no code, only a line on
 * standard error that asks for the approval.
 *
 * A command using it must declare a {provider} argument and a --state-dir
 * option, which providerInfo() and stateStore() read.
 */
trait LogsIn
{
    /**
     * The info of the provider the command names, which stateStore() needs,
     * so a bad name makes no folder.
     *
     * @throws UnknownProvider when no provider goes by that name
     */
    protected function providerInfo(ProviderRegistry $registry): ProviderInfo
    {
        return $registry->make($this->argument('provider'), new NullStateStore)->info();
    }

    /**
     * A folder from --state-dir, or else EXTRATO_STATE_DIR; with neither,
     * nothing is kept between runs. Only a provider that asks for a code
     * until the device is remembered keeps state: any other gets nothing,
     * and its folder is never looked at.
     *
     * A missing folder is made. One that can't be made or written to only
     * means the device can't be remembered there, so it doesn't stop the
     * run: a token already in it is still read, when it can be, and a
     * warning on standard error says so before a code is asked for. A token
     * that can't be read counts as none, with a warning. The provider deals
     * with a write that fails all the same.
     */
    protected function stateStore(ProviderInfo $info): StateStore
    {
        $directory = $this->option('state-dir');

        if (! is_string($directory) || $directory === '') {
            $directory = $this->environment('EXTRATO_STATE_DIR');
        }

        if ($directory === null || $info->code !== CodePolicy::UntilDeviceRemembered) {
            return new NullStateStore;
        }

        try {
            $store = new FileStateStore($directory, fn (string $message) => $this->note("Warning: {$info->label}: the device counts as not remembered. {$message}"));
        } catch (StateNotSaved) {
            $this->note("Warning: {$info->label}: the device cannot be remembered in {$directory}, as it can't be created.");

            return new NullStateStore;
        }

        if (! is_writable($directory)) {
            $this->note("Warning: {$info->label}: the device cannot be remembered in {$directory}, as it can't be written to.");
        }

        return $store;
    }

    /**
     * Writes what the session warns of on standard error.
     *
     * @throws MissingInput when a credential or a code is needed and there is no terminal to ask for it
     */
    protected function logIn(Provider $provider): Session
    {
        Prompt::setOutput($this->errorOutput());

        $info = $provider->info();
        $credentials = $info->needsCredentials ? $this->credentials($info) : Credentials::none();
        $login = $provider->login($credentials);

        $session = match (true) {
            $login instanceof Session => $login,
            $info->code === CodePolicy::AppApproval => $this->approved($provider, $info, $credentials, $login),
            default => $provider->completeLogin($credentials, $login, $this->code($info, $login)),
        };

        foreach ($session->warnings as $warning) {
            $this->note("Warning: {$info->label}: {$warning}");
        }

        return $session;
    }

    /**
     * Writes a line to standard error, as it is.
     */
    protected function note(string $line): void
    {
        $this->errorOutput()->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    private function credentials(ProviderInfo $info): Credentials
    {
        [$usernameVariable, $passwordVariable] = $info->credentialVariables();
        $username = $this->environment($usernameVariable);
        $password = $this->environment($passwordVariable);
        $missing = array_keys(array_filter([$usernameVariable => $username === null, $passwordVariable => $password === null]));

        if ($missing !== [] && ! $this->hasTerminal()) {
            throw MissingInput::credentials($missing);
        }

        return new Credentials(
            $username ?? text("Username for {$info->label}", required: true),
            $password ?? password("Password for {$info->label}", required: true),
        );
    }

    /**
     * Asks for the login to be approved in the provider's app, and
     * completes it with no code. Nothing is typed, so no terminal is needed.
     */
    private function approved(
        Provider $provider,
        ProviderInfo $info,
        #[\SensitiveParameter] Credentials $credentials,
        PendingLogin $pending,
    ): Session {
        $this->note("Approve the login in the {$info->label} app within 90 seconds.");

        return $provider->completeLogin($credentials, $pending, '');
    }

    private function code(ProviderInfo $info, PendingLogin $pending): string
    {
        // The demo's code is public, so it alone may come from the
        // environment; a real provider's code is only ever typed.
        if ($info->name === 'demo' && ($code = $this->environment('EXTRATO_DEMO_CODE')) !== null) {
            return $code;
        }

        if (! $this->hasTerminal()) {
            throw MissingInput::code($info->label);
        }

        $label = $pending->sentTo === null ? "Code for {$info->label}" : "Code sent to {$pending->sentTo}";

        return password($label, required: true);
    }

    /**
     * Whether someone can answer a prompt: not under --no-interaction, and
     * only with a terminal.
     */
    private function hasTerminal(): bool
    {
        return $this->input->isInteractive() && $this->laravel->make(Terminal::class)->isInteractive();
    }

    /**
     * The one place the commands read the environment. An empty variable
     * counts as unset.
     */
    private function environment(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }

    private function errorOutput(): OutputInterface
    {
        $output = $this->output->getOutput();

        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }
}
