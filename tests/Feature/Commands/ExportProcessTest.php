<?php

use Symfony\Component\Process\Process;

/**
 * Runs extrato in its own PHP process, as a user would, with standard input
 * a pipe rather than a terminal. The process gets no EXTRATO_ variable and
 * no credential from this one, only those in $environment.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function runExtrato(array $arguments, array $environment = []): Process
{
    $inherited = array_filter(
        array_keys(getenv() + $_SERVER + $_ENV),
        fn ($name) => is_string($name) && preg_match('/\A(EXTRATO_\w+|\w+_(USERNAME|PASSWORD))\z/', $name) === 1,
    );

    $process = new Process([PHP_BINARY, 'extrato', ...$arguments], base_path(), [...array_fill_keys($inherited, false), ...$environment]);
    $process->setInput('');
    $process->run();

    return $process;
}

it('writes only the movements to standard output, with no terminal', function () {
    $process = runExtrato(['export', 'demo', '--format', 'json'], ['EXTRATO_DEMO_CODE' => '123456']);
    $movements = json_decode($process->getOutput(), flags: JSON_THROW_ON_ERROR);

    expect($process->getExitCode())->toBe(0)
        ->and($movements)->toBeArray()->not->toBeEmpty()
        ->and(array_column($movements, 'provider'))->each->toBe('demo');
});

it('writes the file -o names, with nothing on standard output', function () {
    $path = sys_get_temp_dir().'/extrato-o-'.bin2hex(random_bytes(4)).'.json';

    try {
        $process = runExtrato(['export', 'demo', '--format', 'json', '-o', $path], ['EXTRATO_DEMO_CODE' => '123456']);

        expect($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toBe("Wrote 5 movements to {$path}\n")
            ->and(array_column(json_decode((string) file_get_contents($path), flags: JSON_THROW_ON_ERROR), 'provider'))->each->toBe('demo');
    } finally {
        @unlink($path);
    }
});

it('fails without a terminal to type the code in, with nothing on standard output', function () {
    $process = runExtrato(['export', 'demo', '--format', 'json']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('terminal');
});

it('writes the movements under -q too', function () {
    $process = runExtrato(['export', 'demo', '--format', 'json', '-q'], ['EXTRATO_DEMO_CODE' => '123456']);

    expect($process->getExitCode())->toBe(0)
        ->and(json_decode($process->getOutput(), flags: JSON_THROW_ON_ERROR))->toBeArray()->not->toBeEmpty();
});

it('exits 2 for bad usage the console itself catches, as for its own, with the error on standard error only', function (array $arguments, string $error) {
    $process = runExtrato($arguments);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain($error);
})->with([
    'no provider' => [['export'], 'Not enough arguments (missing: "provider").'],
    'an unknown option' => [['export', 'demo', '--fromm=2026-01-01'], 'The "--fromm" option does not exist.'],
    'one argument too many' => [['export', 'demo', 'cetelem'], 'Too many arguments'],
    'no provider for accounts' => [['accounts'], 'Not enough arguments (missing: "provider").'],
]);
