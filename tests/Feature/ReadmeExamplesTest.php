<?php

use App\Output\Formats;
use Symfony\Component\Process\Process;

/*
| The README's examples are run, so they can't drift from the tool. Every line
| of a block fenced as ```bash tested is an `extrato …` command against the
| demo. Each one runs as `php extrato …` in its own process, with no terminal
| and the demo's public code in EXTRATO_DEMO_CODE, and must exit 0 with
| something on standard output.
*/

/**
 * The lines of the README's ```bash tested blocks, or none when there is no
 * README.
 *
 * @return list<string>
 */
function readmeTestedLines(): array
{
    $readme = @file_get_contents(base_path('README.md'));

    if ($readme === false) {
        return [];
    }

    preg_match_all('/^```bash tested\n(.*?)^```$/ms', $readme, $blocks);

    $lines = [];

    foreach ($blocks[1] as $block) {
        array_push($lines, ...explode("\n", trim($block)));
    }

    return $lines;
}

it('has at least five tested examples', function () {
    expect(count(readmeTestedLines()))->toBeGreaterThanOrEqual(5);
});

it('tests every format and a locale', function () {
    $lines = implode("\n", readmeTestedLines());

    foreach (Formats::NAMES as $format) {
        expect($lines)->toContain("--format {$format}");
    }

    expect($lines)->toContain('--locale pt-PT');
});

it('runs each tested example against the demo, with no terminal', function () {
    // The process gets no EXTRATO_ variable and no credential from this one.
    $lines = readmeTestedLines();
    $inherited = array_filter(
        array_keys(getenv() + $_SERVER + $_ENV),
        fn ($name) => is_string($name) && preg_match('/\A(EXTRATO_\w+|\w+_(USERNAME|PASSWORD))\z/', $name) === 1,
    );

    expect($lines)->not->toBeEmpty();

    foreach ($lines as $line) {
        // Plain words only, so splitting on spaces gives the arguments a shell would.
        expect($line)->toMatch('/\Aextrato( [\w.=:\/-]+)+\z/');

        $process = new Process(
            [PHP_BINARY, 'extrato', ...array_slice(explode(' ', $line), 1)],
            base_path(),
            [...array_fill_keys($inherited, false), 'EXTRATO_DEMO_CODE' => '123456'],
        );
        $process->setInput('');
        $process->run();

        expect($process->getExitCode())->toBe(0, "{$line}\n{$process->getErrorOutput()}")
            ->and(trim($process->getOutput()))->not->toBe('', "{$line} wrote nothing to standard output.");
    }
});
