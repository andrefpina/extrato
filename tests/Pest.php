<?php

use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Movement;
use App\Cards\ProviderRegistry;
use App\Cards\State\NullStateStore;
use App\Cli\Terminal;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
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
 * Makes a folder its owner can read but not write to, empty or holding
 * $files, and returns its path. Skips the test when the folder is writable
 * all the same, as every folder is to root.
 *
 * @param  array<string, string>  $files  the content of each file, by name
 */
function readOnlyFolder(string $path, array $files = []): string
{
    mkdir($path, 0700, true);

    foreach ($files as $name => $content) {
        file_put_contents("{$path}/{$name}", $content);
    }

    chmod($path, 0500);
    clearstatcache();

    if (is_writable($path)) {
        test()->markTestSkipped('This user can write to a read-only folder.');
    }

    return $path;
}

/**
 * Writes $content to a file its owner can't read, and returns its path.
 * Skips the test when the file is readable all the same, as every file is
 * to root.
 */
function unreadableFile(string $path, string $content): string
{
    file_put_contents($path, $content);
    chmod($path, 0200);
    clearstatcache();

    if (is_readable($path)) {
        test()->markTestSkipped('This user can read a file it may not read.');
    }

    return $path;
}

/**
 * Gives $folder a default ACL that lets anyone read and write the files
 * made in it, so the umask counts for nothing there. Skips the test when
 * setfacl is not installed, or the filesystem has no POSIX ACLs.
 */
function wideningDefaultAcl(string $folder): void
{
    $acl = new Process(['setfacl', '-d', '-m', 'u::rw,g::rw,o::rw', $folder]);
    $acl->run();

    // A file made under a umask of 0077 comes out as open as the ACL says.
    $probe = "{$folder}/.acl-probe";
    $umask = umask(0077);
    touch($probe);
    umask($umask);
    clearstatcache();
    $widened = (fileperms($probe) & 0077) !== 0;
    unlink($probe);

    if (! $acl->isSuccessful() || ! $widened) {
        test()->markTestSkipped('setfacl is not installed, or this filesystem has no POSIX ACLs.');
    }
}

/**
 * Unsets the environment variables the commands read, so a test neither
 * inherits them from the shell nor leaves them to the next test.
 */
function unsetEnvironment(): void
{
    foreach (['EXTRATO_DEMO_CODE', 'EXTRATO_STATE_DIR', 'EXTRATO_LOCALE', 'FAKE_USERNAME', 'FAKE_PASSWORD', 'COVERFLEX_USERNAME', 'COVERFLEX_PASSWORD'] as $name) {
        putenv($name);
    }
}

/**
 * The page Universo answers every URL with while it is down for
 * maintenance: HTML, with an error status.
 */
function universoMaintenancePage(int $status = 403): PromiseInterface
{
    return Http::response(
        (string) file_get_contents(base_path('tests/Fixtures/universo/maintenance.html')),
        $status,
        ['Content-Type' => 'text/html; charset=UTF-8'],
    );
}

/**
 * A synthetic Novobanco page from the fixtures. It is read from beside
 * this file, not base_path(), so that datasets can read one before the
 * application starts.
 */
function novobancoFixture(string $name): string
{
    return (string) file_get_contents(__DIR__."/Fixtures/novobanco/{$name}");
}

/**
 * The fields of a form body, without PHP's renaming of dots and spaces in names.
 *
 * @return array<string, string>
 */
function novobancoFormFields(Request $request): array
{
    $fields = [];

    foreach (explode('&', $request->body()) as $pair) {
        [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
        $fields[urldecode($name)] = urldecode($value);
    }

    return $fields;
}

/**
 * Fakes the Novobanco login from the synthetic fixtures, step by step. As
 * on the real site, the login page holds the form with selo only when the
 * request comes with the public site as its Referer.
 *
 * @param  array<string, PromiseInterface|ResponseSequence|Closure>  $overrides  responses by step name
 * @param  list<int>  $approvals  the Estado each poll of the push handler answers, in order
 */
function fakeNovobancoLogin(array $overrides = [], array $approvals = [1, 3]): void
{
    $page = fn (string $name, array $headers = []): PromiseInterface => Http::response(novobancoFixture($name), 200, ['Content-Type' => 'text/html; charset=utf-8', ...$headers]);
    $redirect = fn (string $location, array $headers = []): PromiseInterface => Http::response('', 302, ['Location' => $location, ...$headers]);

    $responses = [
        'start' => fn (Request $request): PromiseInterface => $request->header('Referer') === ['https://www.novobanco.pt/']
            ? $page('login.html', ['Set-Cookie' => 'ASP.NET_SessionId=session-cookie-1; path=/; secure; HttpOnly'])
            : $page('login-without-referer.html'),
        'pinForm' => $page('pin-form.html'),
        'pin' => $page('pin-accepted.html', ['Set-Cookie' => 'SYNTHETIC_LOGIN=login-cookie-2; path=/web; secure; HttpOnly']),
        'service' => $page('service.html'),
        'postBack' => $redirect('/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge'),
        'challenge' => $page('challenge.html'),
        'push' => Http::sequence(array_map(fn (int $estado): PromiseInterface => Http::response(['Estado' => $estado, 'SegundosRestantes' => 60]), $approvals)),
        'confirm' => $redirect('/web/PTPW3/Login/Concluido.aspx?__sf=sf-done', ['Set-Cookie' => 'SYNTHETIC_AUTH=auth-cookie-3; path=/; secure; HttpOnly']),
        'finish' => $redirect('https://sec.novobanco.pt/web/PTPW1/tpl.asp?srv=home'),
        'home' => $page('home-redirect.html'),
        'landing' => $page('landing.html'),
        ...$overrides,
    ];

    Http::fake([
        'https://sec.novobanco.pt/web/LoginHandler/Login.aspx' => $responses['start'],
        'https://sec.novobanco.pt/web/PTPW1/tpl.asp' => Http::sequence([$responses['pinForm'], $responses['pin']]),
        'https://sec.novobanco.pt/web/PTPW3/service.aspx/2683?returnLogin=return-1' => $responses['service'],
        'https://sec.novobanco.pt/web/PTPW3/service.aspx/2683' => $responses['postBack'],
        'https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx?__sf=sf-challenge' => $responses['challenge'],
        'https://sec.novobanco.pt/web/PTPW3/Handlers/Push.ashx?op=estado&idPedido=push-token-1' => $responses['push'],
        'https://sec.novobanco.pt/web/PTPW3/Login/LoginDesafio.aspx' => $responses['confirm'],
        'https://sec.novobanco.pt/web/PTPW3/Login/Concluido.aspx?__sf=sf-done' => $responses['finish'],
        'https://sec.novobanco.pt/web/PTPW1/tpl.asp?srv=home' => $responses['home'],
        'https://sec.novobanco.pt/web/PTPW1/Inicio.aspx' => $responses['landing'],
    ]);
}

/**
 * Fakes the Novobanco card list and the pages of credit card movements;
 * use it after fakeNovobancoLogin(), or on its own.
 *
 * @param  list<array<string, mixed>|PromiseInterface>  $pages  the `data` of each movements answer, in order
 */
function fakeNovobancoMovements(array $pages, ?PromiseInterface $cards = null): void
{
    Http::fake([
        'https://sec.novobanco.pt/web/ocb/cartoesconsultas/area-cartoes/cartoes' => $cards ?? Http::response(['data' => ['cartoes' => [
            ['uniqueId' => 'synthetic+card/1=', 'numeroCartao' => '4000 **** **** 1234'],
        ]]]),
        'https://sec.novobanco.pt/web/ocb/cartoesconsultas/movimentos-cartao-credito' => Http::sequence(array_map(
            fn (array|PromiseInterface $page): PromiseInterface => $page instanceof PromiseInterface ? $page : Http::response(['data' => $page]),
            $pages,
        )),
    ]);
}

/**
 * One credit card movement as Novobanco lists it. The description has a
 * fixed width: the merchant in its first 25 characters, then the city and
 * the country.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function novobancoMovement(array $overrides = []): array
{
    return [
        'numeroMovimento' => 101,
        'dataMovimento' => '2026-12-05T00:00:00',
        'descMovimento' => 'LOJA EXEMPLO             LISBOA      PRT',
        'montante' => -12.4,
        'moeda' => 'EUR',
        ...$overrides,
    ];
}
