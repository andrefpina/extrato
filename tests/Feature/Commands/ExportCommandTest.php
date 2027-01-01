<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\StateStore;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Exceptions\ProviderUnderMaintenance;
use App\Cards\MovementBatch;
use App\Cards\ProviderRegistry;
use App\Commands\MissingInput;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Support\FakeProvider;

const CSV_HEADER = "provider,account,date,description,details,amount,currency,settled,id\r\n";

beforeEach(function () {
    unsetEnvironment();
    terminal(false);
    putenv('EXTRATO_DEMO_CODE=123456');
    putenv('FAKE_USERNAME=fake-user');
    putenv('FAKE_PASSWORD=fake-password');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 12:00', 'Europe/Lisbon'));

    // A fake that sends no code, so a run reaches its accounts and
    // movements. A test sets what they give, or when it sends a code,
    // before it runs the command, and finds the fake the last run made in
    // $this->fake.
    $this->fake = null;
    $this->fakeCode = CodePolicy::Never;
    $this->fakeAccounts = null;
    $this->fakeMovements = null;
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => $this->fake = new FakeProvider($state, $this->fakeCode, $this->fakeAccounts, $this->fakeMovements));

    $this->dir = sys_get_temp_dir().'/extrato-export-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->timezone = date_default_timezone_get();
});

afterEach(function () {
    unsetEnvironment();
    date_default_timezone_set($this->timezone);

    // A read-only folder that holds a file can't be emptied, so each
    // folder is made writable again first.
    foreach (glob("{$this->dir}/*", GLOB_ONLYDIR) ?: [] as $folder) {
        chmod($folder, 0700);
    }

    (new Filesystem)->deleteDirectory($this->dir);
});

it('rejects bad usage with exit code 2 and one line on standard error', function (array $args, string $error) {
    $tester = runCommand('export', $args);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("{$error}\n");
})->with([
    'an unknown provider' => [['provider' => 'nope'], 'Unknown provider "nope".'],
    'an unknown format' => [['provider' => 'demo', '--format' => 'xml'], 'Unknown format "xml".'],
    'an unknown locale' => [['provider' => 'demo', '--locale' => 'xx-NOPE'], 'Unknown locale "xx-NOPE".'],
    'a day that does not exist' => [['provider' => 'demo', '--from' => '2026-02-30'], '--from must be a real date written YYYY-MM-DD, not "2026-02-30".'],
    'a date not written YYYY-MM-DD' => [['provider' => 'demo', '--to' => '2026-12-6'], '--to must be a real date written YYYY-MM-DD, not "2026-12-6".'],
    '--from after --to' => [['provider' => 'demo', '--from' => '2026-12-06', '--to' => '2026-12-01'], '--from 2026-12-06 is after --to 2026-12-01.'],
    '--from after today, the default --to' => [['provider' => 'demo', '--from' => '2026-12-07'], '--from 2026-12-07 is after --to 2026-12-06.'],
    'an account that matches nothing' => [
        ['provider' => 'demo', '--account' => '0000'],
        '--account matches no account; give the last 4 digits or the full label of one of: "Demo credit …4321", "Demo debit …8765".',
    ],
    'part of a label, which matches nothing' => [
        ['provider' => 'demo', '--account' => 'Demo'],
        '--account matches no account; give the last 4 digits or the full label of one of: "Demo credit …4321", "Demo debit …8765".',
    ],
]);

it('refuses a date with anything after it, even a line break', function () {
    expect(runCommand('export', ['provider' => 'demo', '--to' => "2026-12-06\n"])->getStatusCode())->toBe(2);
});

it('checks usage before it makes a state folder or logs in', function (array $args) {
    // A provider that keeps state, so only the usage check stops the folder.
    $this->fakeCode = CodePolicy::UntilDeviceRemembered;

    $tester = runCommand('export', [...['provider' => 'fake', '--state-dir' => "{$this->dir}/state"], ...$args]);

    expect($tester->getStatusCode())->toBe(2)
        ->and("{$this->dir}/state")->not->toBeDirectory()
        ->and($this->fake?->credentials)->toBeNull();
})->with([
    'an unknown provider' => [['provider' => 'nope']],
    'an unknown format' => [['--format' => 'xml']],
    'an unknown locale' => [['--locale' => 'xx-NOPE']],
    'a bad date' => [['--from' => '2026-02-30']],
    '--from after --to' => [['--from' => '2026-12-06', '--to' => '2026-12-01']],
]);

it('writes the movements of the last 30 days to standard output, as the golden file', function (array $args, string $golden) {
    $tester = runCommand('export', ['provider' => 'demo', ...$args]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(file_get_contents(base_path("tests/Fixtures/golden/{$golden}")))
        ->and($tester->getErrorOutput())->toBe('');
})->with([
    'CSV by default' => [[], 'demo.csv'],
    'CSV for --format with no value' => [['--format' => null], 'demo.csv'],
    'JSON' => [['--format' => 'json'], 'demo.json'],
    'TSV' => [['--format' => 'tsv'], 'demo.tsv'],
    'Markdown for pt-PT' => [['--format' => 'markdown', '--locale' => 'pt-PT'], 'demo.pt-PT.md'],
]);

it('writes the movements under -q too', function () {
    $tester = runCommand('export', ['provider' => 'demo'], ['verbosity' => OutputInterface::VERBOSITY_QUIET]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(file_get_contents(base_path('tests/Fixtures/golden/demo.csv')));
});

it('takes the locale from --locale, else EXTRATO_LOCALE, and an empty one as none', function (array $args, string $environment, string $golden) {
    putenv("EXTRATO_LOCALE={$environment}");

    $tester = runCommand('export', ['provider' => 'demo', ...$args]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(file_get_contents(base_path("tests/Fixtures/golden/{$golden}")));
})->with([
    'EXTRATO_LOCALE' => [[], 'pt-PT', 'demo.pt-PT.csv'],
    '--locale over EXTRATO_LOCALE' => [['--locale' => 'pt-PT'], 'xx-NOPE', 'demo.pt-PT.csv'],
    'an empty --locale over EXTRATO_LOCALE' => [['--locale' => ''], 'pt-PT', 'demo.csv'],
    'an empty EXTRATO_LOCALE' => [[], '', 'demo.csv'],
]);

it('exports only the account --account names, by its last 4 digits or its label in any case', function (string $account, string $label, int $count) {
    $tester = runCommand('export', ['provider' => 'demo', '--format' => 'json', '--account' => $account]);
    $movements = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

    expect($tester->getStatusCode())->toBe(0)
        ->and(array_values(array_unique(array_column($movements, 'account'))))->toBe([$label])
        ->and($movements)->toHaveCount($count);
})->with([
    ['4321', 'Demo credit …4321', 4],
    ['demo debit …8765', 'Demo debit …8765', 1],
]);

it('asks for the full label when --account matches more than one account', function () {
    $this->fakeAccounts = [new Account('1111222233334444', 'Fake gold …4444'), new Account('9999888877774444', 'Fake blue …4444')];

    $tester = runCommand('export', ['provider' => 'fake', '--account' => '4444']);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("--account matches more than one account; give the full label of one of: \"Fake gold …4444\", \"Fake blue …4444\".\n")
        ->and($this->fake->ranges)->toBe([]);
});

it('asks for each account in turn, with the same range', function () {
    $this->fakeAccounts = [new Account('1111222233334444', 'Fake gold …4444'), new Account('9999888877775555', 'Fake blue …5555')];

    $tester = runCommand('export', ['provider' => 'fake', '--from' => '2026-12-01', '--to' => '2026-12-03']);

    expect($tester->getStatusCode())->toBe(0)
        ->and(array_map(fn ($range) => [$range->from->toDateString(), $range->to->toDateString()], $this->fake->ranges))
        ->toBe([['2026-12-01', '2026-12-03'], ['2026-12-01', '2026-12-03']]);
});

it('defaults to the 30 days up to today in Lisbon, even while it is still yesterday in UTC', function () {
    date_default_timezone_set('UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-01 00:30', 'Europe/Lisbon'));

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($this->fake->ranges[0]->from->toDateString())->toBe('2026-06-01')
        ->and($this->fake->ranges[0]->to->toDateString())->toBe('2026-07-01');
});

it('reads --from and --to as days in Lisbon, not shifted by the default timezone', function () {
    date_default_timezone_set('Asia/Tokyo');

    $tester = runCommand('export', ['provider' => 'fake', '--from' => '2026-12-05', '--to' => '2026-12-05']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($this->fake->ranges[0]->from->toDateString())->toBe('2026-12-05')
        ->and($this->fake->ranges[0]->to->toDateString())->toBe('2026-12-05');
});

it('warns once when the range reaches back before the provider history, and still succeeds', function () {
    $tester = runCommand('export', ['provider' => 'demo', '--from' => '2026-09-01']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('Old movement')
        ->and($tester->getErrorOutput())->toBe("Warning: Demo only serves movements from 2026-10-07; earlier days were not fetched.\n");
});

it('writes only the header for a range entirely before the provider history, with a warning', function () {
    $tester = runCommand('export', ['provider' => 'demo', '--from' => '2026-01-01', '--to' => '2026-02-01']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(CSV_HEADER)
        ->and($tester->getErrorOutput())->toBe(
            "Warning: Demo only serves movements from 2026-10-07; earlier days were not fetched.\n"
            ."Warning: no movements from 2026-01-01 to 2026-02-01.\n",
        );
});

it('writes only the header for a range with no movements, with a warning', function () {
    $tester = runCommand('export', ['provider' => 'demo', '--from' => '2026-11-20', '--to' => '2026-11-25']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(CSV_HEADER)
        ->and($tester->getErrorOutput())->toBe("Warning: no movements from 2026-11-20 to 2026-11-25.\n");
});

it('warns that movements before a day may be missing when the provider listed them in part, once, and still succeeds', function () {
    $this->fakeAccounts = [new Account('1111222233334444', 'Fake gold …4444'), new Account('9999888877775555', 'Fake blue …5555')];
    $this->fakeMovements = fn () => new MovementBatch([], CarbonImmutable::parse('2026-11-20', 'Europe/Lisbon'), partial: true);

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toBe(
            "Warning: Fake: movements before 2026-11-20 may be missing, as listing them needs a second approval in the app.\n"
            ."Warning: no movements from 2026-11-06 to 2026-12-06.\n",
        );
});

it('keeps the warning for days not fetched apart from the one for days listed in part', function () {
    $this->fakeAccounts = [new Account('1111222233334444', 'Fake gold …4444'), new Account('9999888877775555', 'Fake blue …5555')];
    $this->fakeMovements = fn (Account $account) => $account->id === '1111222233334444'
        ? new MovementBatch([], CarbonImmutable::parse('2026-11-10', 'Europe/Lisbon'))
        : new MovementBatch([], CarbonImmutable::parse('2026-11-20', 'Europe/Lisbon'), partial: true);

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toBe(
            "Warning: Fake only serves movements from 2026-11-10; earlier days were not fetched.\n"
            ."Warning: Fake: movements before 2026-11-20 may be missing, as listing them needs a second approval in the app.\n"
            ."Warning: no movements from 2026-11-06 to 2026-12-06.\n",
        );
});

it('asks on standard error for the login to be approved in the app, and logs in with no code and no terminal', function () {
    $this->fakeCode = CodePolicy::AppApproval;

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(CSV_HEADER)
        ->and($tester->getErrorOutput())->toBe(
            "Approve the login in the Fake app within 90 seconds.\n"
            ."Warning: no movements from 2026-11-06 to 2026-12-06.\n",
        )
        ->and($this->fake->codeGiven)->toBe('');
});

it('needs a terminal for missing credentials, even when the login is approved in the app', function () {
    $this->fakeCode = CodePolicy::AppApproval;
    putenv('FAKE_PASSWORD');

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toBe("Fake: Set FAKE_PASSWORD, or run with a terminal (docker run -it …) to type it.\n")
        ->and($this->fake->credentials)->toBeNull();
});

it('ends a wrong code with one line and exit code 1', function () {
    putenv('EXTRATO_DEMO_CODE=000000');

    $tester = runCommand('export', ['provider' => 'demo']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Demo: Demo did not accept the code.\n");
});

it('writes --output whole, readable by its owner only, and says so on standard error', function () {
    $path = "{$this->dir}/movements.csv";
    file_put_contents($path, 'old');
    chmod($path, 0644);

    $tester = runCommand('export', ['provider' => 'demo', '--output' => $path]);
    clearstatcache();

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Wrote 5 movements to {$path}\n")
        ->and(file_get_contents($path))->toBe(file_get_contents(base_path('tests/Fixtures/golden/demo.csv')))
        ->and(fileperms($path) & 0777)->toBe(0600)
        ->and(glob("{$this->dir}/*.tmp-*"))->toBe([]);
});

it('writes --output readable by its owner only, even when a default ACL on its folder would widen it', function () {
    wideningDefaultAcl($this->dir);
    $path = "{$this->dir}/movements.csv";

    $tester = runCommand('export', ['provider' => 'demo', '--output' => $path]);
    clearstatcache();

    expect($tester->getStatusCode())->toBe(0)
        ->and(file_get_contents($path))->toBe(file_get_contents(base_path('tests/Fixtures/golden/demo.csv')))
        ->and(fileperms($path) & 0777)->toBe(0600);
});

it('writes the file -o names, as --output does', function () {
    $path = "{$this->dir}/movements.csv";

    $tester = runCommand('export', ['provider' => 'demo', '-o' => $path]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Wrote 5 movements to {$path}\n")
        ->and(file_get_contents($path))->toBe(file_get_contents(base_path('tests/Fixtures/golden/demo.csv')));
});

it('counts a single movement as one', function () {
    $tester = runCommand('export', ['provider' => 'demo', '--account' => '8765', '--output' => "{$this->dir}/debit.csv"]);

    expect($tester->getErrorOutput())->toBe("Wrote 1 movement to {$this->dir}/debit.csv\n");
});

it('leaves an existing --output file as it was when the export fails', function () {
    file_put_contents("{$this->dir}/movements.csv", 'keep me');
    putenv('EXTRATO_DEMO_CODE=000000');

    $tester = runCommand('export', ['provider' => 'demo', '--output' => "{$this->dir}/movements.csv"]);

    expect($tester->getStatusCode())->toBe(1)
        ->and(file_get_contents("{$this->dir}/movements.csv"))->toBe('keep me')
        ->and(glob("{$this->dir}/*.tmp-*"))->toBe([]);
});

it('fails with one line, and leaves no temporary file, when it cannot write --output', function () {
    mkdir("{$this->dir}/folder");
    $path = "{$this->dir}/folder";

    $tester = runCommand('export', ['provider' => 'demo', '--output' => $path]);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Could not write {$path}.\n")
        ->and("{$this->dir}/folder")->toBeDirectory()
        ->and(glob("{$this->dir}/*.tmp-*"))->toBe([])
        ->and(glob("{$this->dir}/folder/*"))->toBe([]);
});

it('stops before login, and makes no state folder, when the --output folder does not exist', function () {
    $this->fakeCode = CodePolicy::UntilDeviceRemembered;

    $tester = runCommand('export', ['provider' => 'fake', '--output' => "{$this->dir}/missing/movements.csv", '--state-dir' => "{$this->dir}/state"]);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("The --output folder {$this->dir}/missing does not exist.\n")
        ->and("{$this->dir}/state")->not->toBeDirectory()
        ->and($this->fake?->credentials)->toBeNull();
});

it('stops before login when it cannot write to the --output folder', function () {
    $folder = readOnlyFolder("{$this->dir}/read-only");

    $tester = runCommand('export', ['provider' => 'fake', '--output' => "{$folder}/movements.csv"]);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("Could not write to the --output folder {$folder}.\n")
        ->and($this->fake?->credentials)->toBeNull();
});

it('makes no state folder for a provider that keeps no state', function () {
    $tester = runCommand('export', ['provider' => 'demo', '--state-dir' => "{$this->dir}/state"]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toBe('')
        ->and("{$this->dir}/state")->not->toBeDirectory();
});

it('exports from a provider that keeps no state, whatever the state folder', function (string $folder) {
    putenv("EXTRATO_STATE_DIR={$folder}");

    $tester = runCommand('export', ['provider' => 'demo']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(file_get_contents(base_path('tests/Fixtures/golden/demo.csv')))
        ->and($tester->getErrorOutput())->toBe('');
})->with([
    'one it cannot write to' => fn () => readOnlyFolder("{$this->dir}/state"),
    'one it cannot create' => fn () => readOnlyFolder("{$this->dir}/read-only").'/state',
]);

/**
 * Fakes Coverflex for a login that remembers the device: a code is asked
 * for unless the login sends a device token, and the meal pocket has one
 * operation, a purchase of 8.50 on 2026-12-02.
 */
function fakeCoverflex(): void
{
    $api = 'https://menhir-api.coverflex.com/api';

    Http::fake([
        "{$api}/employee/sessions" => fn (Request $request) => isset($request->data()['user_agent_token']) || isset($request->data()['otp'])
            ? Http::response(['token' => 'jwt-login'], 200)
            : Http::response(['otp_channel' => 'sms'], 202),
        "{$api}/employee/sessions/trust-user-agent" => Http::response(['token' => 'jwt-trusted', 'user_agent_token' => 'device-token-2'], 200),
        "{$api}/employee/pockets" => Http::response(['pockets' => [['id' => 'pocket-meal', 'type' => 'meal']]], 200),
        "{$api}/employee/operations*" => Http::response(['operations' => [
            'list' => [[
                'id' => 'c0ffee00-0000-4000-8000-000000000001',
                'status' => 'confirmed',
                'type' => 'benefit_expense',
                'amount' => ['amount' => 850, 'currency' => 'EUR'],
                'is_debit' => true,
                'executed_at' => '2026-12-02T12:00:00Z',
                'merchant_name' => 'Cantina',
                'description_params' => [
                    ['key' => 'meals', 'type' => 'money', 'value' => ['amount' => -850, 'currency' => 'EUR']],
                    ['key' => 'merchant_name', 'value' => 'Cantina'],
                ],
                'description_tag' => 'operations.benefit_expense_label',
                'product_slug' => 'pt-meal-card',
                'category_slug' => 'meals',
            ]],
            'total_pages' => 1,
            'total_results' => 1,
            'current_page' => 1,
            'results_per_page' => 1,
            'has_older' => false,
        ]], 200),
    ]);
}

it('logs in to Coverflex without a code with the device token in a state folder it cannot write to', function () {
    putenv('COVERFLEX_USERNAME=user@example.com');
    putenv('COVERFLEX_PASSWORD=secret');
    $folder = readOnlyFolder("{$this->dir}/state", ['coverflex.user_agent_token' => 'device-token-1']);
    fakeCoverflex();

    // No terminal, so a code asked for would end the run.
    $tester = runCommand('export', ['provider' => 'coverflex', '--state-dir' => $folder, '--from' => '2026-12-01']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toBe(CSV_HEADER."coverflex,Meal,2026-12-02,Cantina,meals,-8.50,EUR,true,c0ffee00-0000-4000-8000-000000000001\r\n")
        ->and($tester->getErrorOutput())->toBe("Warning: Coverflex: the device cannot be remembered in {$folder}, as it can't be written to.\n")
        ->and(file_get_contents("{$folder}/coverflex.user_agent_token"))->toBe('device-token-1');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://menhir-api.coverflex.com/api/employee/sessions'
        && $request->data() === ['email' => 'user@example.com', 'password' => 'secret', 'user_agent_token' => 'device-token-1']);
});

it('asks for a Coverflex code, with one warning naming the key and the folder, when it cannot read the device token', function () {
    putenv('COVERFLEX_USERNAME=user@example.com');
    putenv('COVERFLEX_PASSWORD=secret');
    mkdir("{$this->dir}/state", 0700);
    unreadableFile("{$this->dir}/state/coverflex.user_agent_token", 'device-token-1');
    fakeCoverflex();

    // No terminal, so the code Coverflex asks for ends the run.
    $tester = runCommand('export', ['provider' => 'coverflex', '--state-dir' => "{$this->dir}/state", '--from' => '2026-12-01']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe(
            "Warning: Coverflex: the device counts as not remembered. Could not read coverflex.user_agent_token from the state folder {$this->dir}/state.\n"
            ."Coverflex: Coverflex sent a code; run with a terminal (docker run -it …) to type it.\n",
        );

    Http::assertSent(fn (Request $request) => $request->url() === 'https://menhir-api.coverflex.com/api/employee/sessions'
        && $request->data() === ['email' => 'user@example.com', 'password' => 'secret']);
});

it('warns before Coverflex asks for a code, and still exports, when it cannot keep the device in the state folder', function (string $folder, string $reason, bool $triesToWrite) {
    putenv('COVERFLEX_USERNAME=user@example.com');
    putenv('COVERFLEX_PASSWORD=secret');
    terminal(true);
    fakeCoverflex();

    $command = $this->artisan('export', ['provider' => 'coverflex', '--state-dir' => $folder, '--from' => '2026-12-01'])
        ->expectsOutputToContain("Warning: Coverflex: the device cannot be remembered in {$folder}, as it {$reason}.")
        ->expectsQuestion('Code for Coverflex', '123456')
        ->expectsOutputToContain('coverflex,Meal,2026-12-02,Cantina,meals,-8.50,EUR,true,c0ffee00-0000-4000-8000-000000000001')
        ->assertExitCode(0);

    // A folder that exists is still written to, and Coverflex warns when
    // the write fails; one that couldn't be made is not.
    $afterLogin = "Warning: Coverflex: the device could not be remembered, so the next run asks for a code again. Could not write coverflex.user_agent_token to the state folder {$folder}.";
    $triesToWrite ? $command->expectsOutputToContain($afterLogin) : $command->doesntExpectOutputToContain($afterLogin);
    $command->run();

    expect(is_dir($folder) ? scandir($folder) : [])->not->toContain('coverflex.user_agent_token');
})->with([
    'one it cannot write to' => [fn () => readOnlyFolder("{$this->dir}/state"), "can't be written to", true],
    'one it cannot create' => [fn () => readOnlyFolder("{$this->dir}/read-only").'/state', "can't be created", false],
]);

it('never shows a response body or the password when a provider answers with an error', function (int $verbosity) {
    putenv('FAKE_PASSWORD=S3cret!');
    Http::fake(['https://fake.test/*' => Http::response('{"echo":"S3cret!"}', 500)]);
    $this->fakeMovements = fn () => Http::get('https://fake.test/movements')->throw();

    $tester = runCommand('export', ['provider' => 'fake'], ['verbosity' => $verbosity]);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toBe("Fake answered HTTP 500.\n")
        ->and($tester->getDisplay().$tester->getErrorOutput())->not->toContain('S3cret!');
})->with([
    'normally' => [OutputInterface::VERBOSITY_NORMAL],
    'under -v' => [OutputInterface::VERBOSITY_VERBOSE],
]);

it('sums up an error from movements() in one line', function (Throwable $error, string $summary) {
    $this->fakeMovements = fn () => throw $error;

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toBe("{$summary}\n");
})->with([
    'no connection, never with its message' => [new ConnectionException('cURL error 6: S3cret!'), 'Could not reach Fake.'],
    'a refused login' => [new LoginFailed('Fake wants a new password.'), 'Fake: Fake wants a new password.'],
    'a changed response' => [new ProviderResponseChanged('Fake answered without its movements.'), 'Fake: Fake answered without its movements.'],
    'maintenance' => [new ProviderUnderMaintenance('under maintenance; try again later.'), 'Fake: under maintenance; try again later.'],
    'missing input' => [MissingInput::code('Fake'), 'Fake: Fake sent a code; run with a terminal (docker run -it …) to type it.'],
    'anything else, never with its message' => [new RuntimeException('S3cret!'), 'Fake: unexpected error (RuntimeException)'],
]);

it('sums up an error from accounts() in one line', function () {
    $this->fakeAccounts = fn () => throw new ConnectionException('cURL error 6: S3cret!');

    $tester = runCommand('export', ['provider' => 'fake']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toBe("Could not reach Fake.\n");
});

it('shows no trace for maintenance under -v', function () {
    $this->fakeMovements = fn () => throw new ProviderUnderMaintenance('under maintenance; try again later.');

    $tester = runCommand('export', ['provider' => 'fake'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toBe("Fake: under maintenance; try again later.\n");
});

it('shows the trace of an unexpected error under -v, still without its message', function () {
    $this->fakeMovements = fn () => throw new RuntimeException('S3cret!');

    $tester = runCommand('export', ['provider' => 'fake'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->toStartWith("Fake: unexpected error (RuntimeException)\n")
        ->and($tester->getErrorOutput())->toContain('#0 ')
        ->and($tester->getErrorOutput())->not->toContain('S3cret!');
});

it('shows no argument in the -v trace, whatever zend.exception_ignore_args says', function () {
    $fetchStatement = fn (string $accountId) => throw new RuntimeException('Statement unavailable.');
    $this->fakeMovements = fn () => $fetchStatement('1234567890123456');

    // PHP's built-in defaults, which the release image keeps: a trace
    // records each call's arguments, and shows 15 characters of a string.
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $stringLength = ini_set('zend.exception_string_param_max_len', '15');

    try {
        $tester = runCommand('export', ['provider' => 'fake'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        ini_set('zend.exception_string_param_max_len', (string) $stringLength);
    }

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getErrorOutput())->not->toContain('1234567890')
        ->and($tester->getErrorOutput())->toMatch('/^#0 \S+:\d+ .*\{closure.*\}\(\)$/m');
});

it('sends prompts to standard error', function () {
    $tester = runCommand('export', ['provider' => 'demo']);

    expect(promptOutput())->toBe($tester->getOutput()->getErrorOutput());
});
