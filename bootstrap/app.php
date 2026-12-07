<?php

use App\Cli\Kernel;
use LaravelZero\Framework\Application;

$app = Application::configure(basePath: dirname(__DIR__))->create();

// Exit code 2 for every bad usage; see App\Cli\Kernel.
$app->singleton(Illuminate\Contracts\Console\Kernel::class, Kernel::class);

return $app;
