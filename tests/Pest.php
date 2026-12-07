<?php

use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Movement;
use App\Cards\ProviderRegistry;
use App\Cards\State\NullStateStore;
use App\Cli\Terminal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Every test runs inside the application, and no test may reach the real
| network: an HTTP request that isn't faked throws.
|
*/

uses(TestCase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * The demo's movements over 2026-11-06..2026-12-06, with today frozen at
 * 2026-12-06: both accounts, in the order accounts() lists them.
 *
 * @return list<Movement>
 */
function demoMovements(): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 12:00', 'Europe/Lisbon'));

    $demo = app(ProviderRegistry::class)->make('demo', new NullStateStore);
    $session = $demo->completeLogin(Credentials::none(), $demo->login(Credentials::none()), '123456');
    $range = new DateRange(CarbonImmutable::parse('2026-11-06', 'Europe/Lisbon'), CarbonImmutable::parse('2026-12-06', 'Europe/Lisbon'));
    $movements = [];

    foreach ($demo->accounts($session) as $account) {
        array_push($movements, ...$demo->movements($session, $account, $range)->movements);
    }

    return $movements;
}

/**
 * Runs a command as a terminal would, with standard output and standard
 * error kept apart.
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, mixed>  $options  CommandTester::execute() options, such as the verbosity
 */
function runCommand(string $name, array $input = [], array $options = []): CommandTester
{
    $tester = new CommandTester(Artisan::all()[$name]);
    $tester->execute($input, ['capture_stderr_separately' => true, ...$options]);

    return $tester;
}

/**
 * Where Laravel Prompts writes, which it keeps to itself.
 */
function promptOutput(): OutputInterface
{
    return Closure::bind(static fn () => Prompt::output(), null, Prompt::class)();
}

/**
 * Binds a terminal that is, or is not, there to answer prompts.
 */
function terminal(bool $interactive): void
{
    app()->instance(Terminal::class, new class($interactive) extends Terminal
    {
        public function __construct(private readonly bool $interactive) {}

        public function isInteractive(): bool
        {
            return $this->interactive;
        }
    });
}

/**
 * Makes an empty folder its owner can read but not write to, and returns
 * its path. Skips the test when the folder is writable all the same, as
 * every folder is to root.
 */
function readOnlyFolder(string $path): string
{
    mkdir($path, 0700, true);
    chmod($path, 0500);
    clearstatcache();

    if (is_writable($path)) {
        test()->markTestSkipped('This user can write to a read-only folder.');
    }

    return $path;
}

/**
 * Unsets the environment variables the commands read, so a test neither
 * inherits them from the shell nor leaves them to the next test.
 */
function unsetEnvironment(): void
{
    foreach (['EXTRATO_DEMO_CODE', 'EXTRATO_STATE_DIR', 'EXTRATO_LOCALE', 'FAKE_USERNAME', 'FAKE_PASSWORD'] as $name) {
        putenv($name);
    }
}
