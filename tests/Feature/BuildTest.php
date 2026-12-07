<?php

use Symfony\Component\Process\Process;

/*
| Builds the PHAR and runs it, as the Docker image and a release do. It needs
| no network, but it takes seconds, writes builds/extrato and, while it
| builds, rewrites config/app.php and box.json, so it runs only when
| EXTRATO_BUILD_TEST=1.
*/

it('builds a PHAR that exports the demo as JSON', function () {
    $build = new Process([PHP_BINARY, 'extrato', 'app:build', 'extrato', '--build-version=test'], base_path(), timeout: 600);
    $build->setInput('');
    $build->run();

    expect($build->getExitCode())->toBe(0, $build->getOutput().$build->getErrorOutput());

    $export = new Process([PHP_BINARY, base_path('builds/extrato'), 'export', 'demo', '--format', 'json'], sys_get_temp_dir(), ['EXTRATO_DEMO_CODE' => '123456']);
    $export->setInput('');
    $export->run();

    expect($export->getExitCode())->toBe(0, $export->getErrorOutput())
        ->and(json_decode($export->getOutput(), flags: JSON_THROW_ON_ERROR))->toBeArray()->not->toBeEmpty();
})->skip(getenv('EXTRATO_BUILD_TEST') !== '1', 'Set EXTRATO_BUILD_TEST=1 to build the PHAR.');
