<?php

use Illuminate\Support\Facades\Artisan;

it('shows an example in the help of every command', function (string $name) {
    expect(Artisan::all()[$name]->getHelp())->toContain("extrato {$name}");
})->with(['export', 'accounts', 'providers']);
