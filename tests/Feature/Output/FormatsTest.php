<?php

use App\Output\Formats;
use App\Output\NumberStyle;
use App\Output\UnknownFormat;
use Opis\JsonSchema\Validator;

it('matches the golden file', function (string $format, ?string $locale, string $file) {
    $style = $locale ? NumberStyle::forLocale($locale) : NumberStyle::neutral();

    expect(Formats::make($format, $style)->format(demoMovements()))
        ->toBe(file_get_contents(base_path("tests/Fixtures/golden/{$file}")));
})->with([
    ['json', null, 'demo.json'], ['csv', null, 'demo.csv'], ['tsv', null, 'demo.tsv'], ['markdown', null, 'demo.md'],
    ['json', 'pt-PT', 'demo.json'], ['csv', 'pt-PT', 'demo.pt-PT.csv'], ['tsv', 'pt-PT', 'demo.pt-PT.tsv'], ['markdown', 'pt-PT', 'demo.pt-PT.md'],
]);

it('writes only the header for no movements', function (string $format, string $expected) {
    expect(Formats::make($format, NumberStyle::neutral())->format([]))->toBe($expected);
})->with([
    ['json', "[]\n"],
    ['csv', "provider,account,date,description,details,amount,currency,settled,id\r\n"],
    ['tsv', "provider\taccount\tdate\tdescription\tdetails\tamount\tcurrency\tsettled\tid\n"],
    ['markdown', "| provider | account | date | description | details | amount | currency | settled | id |\n|---|---|---|---|---|---:|---|---|---|\n"],
]);

it('refuses a format it does not know', function () {
    expect(fn () => Formats::make('xml', NumberStyle::neutral()))->toThrow(UnknownFormat::class, 'Unknown format "xml".');
});

it('validates JSON output against the published schema', function () {
    $validator = new Validator;
    $result = $validator->validate(
        json_decode(Formats::make('json', NumberStyle::neutral())->format(demoMovements())),
        file_get_contents(base_path('docs/movement.schema.json')),
    );

    expect($result->isValid())->toBeTrue();
});

it('has a schema that rejects a movement out of shape', function (Closure $change) {
    $movement = json_decode(Formats::make('json', NumberStyle::neutral())->format(demoMovements()))[0];
    $change($movement);

    $result = (new Validator)->validate([$movement], file_get_contents(base_path('docs/movement.schema.json')));

    expect($result->isValid())->toBeFalse();
})->with([
    'an extra key' => [fn (stdClass $movement) => $movement->extra = 'x'],
    'a missing key' => [function (stdClass $movement) {
        unset($movement->id);
    }],
    'a number for the amount' => [fn (stdClass $movement) => $movement->amount = -12.0],
    'an amount with one decimal' => [fn (stdClass $movement) => $movement->amount = '-12.0'],
    'a date with the time' => [fn (stdClass $movement) => $movement->date = '2026-12-06T12:00'],
    'a currency in lower case' => [fn (stdClass $movement) => $movement->currency = 'eur'],
    'a null description' => [fn (stdClass $movement) => $movement->description = null],
]);
