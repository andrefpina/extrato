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

it('fails without a terminal to type the code in, with nothing on standard output', function () {
    $process = runExtrato(['export', 'demo', '--format', 'json']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('terminal');
});
