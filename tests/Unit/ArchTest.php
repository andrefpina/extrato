<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

arch('the core does not depend on the command line')
    ->expect('App\Cards')
    ->not->toUse(['App\Commands', 'App\Output', 'Laravel\Prompts', 'LaravelZero']);

arch('the output formats do not depend on the commands')->expect('App\Output')->not->toUse('App\Commands');

arch('the core never logs')->expect('App\Cards')->not->toUse('Illuminate\Support\Facades\Log');

arch('providers are reached only through the registry')
    ->expect('App\Cards\Providers')
    ->toOnlyBeUsedIn('App\Cards');

arch('no debugging calls')->expect(['dd', 'dump', 'ray', 'var_dump'])->not->toBeUsed();

test('stray HTTP requests are refused', function () {
    expect(fn () => Http::get('https://example.com'))->toThrow(StrayRequestException::class);
});
