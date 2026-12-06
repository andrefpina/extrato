<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

arch('the core does not depend on the command line')
    ->expect('App\Cards')
    ->not->toUse(['App\Commands', 'App\Output', 'Laravel\Prompts', 'LaravelZero']);

arch('the core never logs')->expect('App\Cards')->not->toUse('Illuminate\Support\Facades\Log');

arch('no debugging calls')->expect(['dd', 'dump', 'ray', 'var_dump'])->not->toBeUsed();

test('stray HTTP requests are refused', function () {
    expect(fn () => Http::get('https://example.com'))->toThrow(StrayRequestException::class);
});
