<?php

use App\Output\NumberStyle;
use App\Output\UnknownLocale;

it('keeps the point and is not localized when neutral', function () {
    $style = NumberStyle::neutral();

    expect($style->isLocalized())->toBeFalse()
        ->and($style->decimalMark())->toBe('.')
        ->and($style->amount('-1234.56'))->toBe('-1234.56');
});

it('uses the decimal comma of pt-PT, without grouping', function () {
    $style = NumberStyle::forLocale('pt-PT');

    expect($style->isLocalized())->toBeTrue()
        ->and($style->decimalMark())->toBe(',')
        ->and($style->amount('-1234.56'))->toBe('-1234,56');
});

it('uses the decimal point of en-US, without grouping', function () {
    $style = NumberStyle::forLocale('en-US');

    expect($style->isLocalized())->toBeTrue()
        ->and($style->amount('-1234.56'))->toBe('-1234.56');
});

it('refuses a locale it does not know', function () {
    expect(fn () => NumberStyle::forLocale('xx-NOPE'))->toThrow(UnknownLocale::class, 'Unknown locale "xx-NOPE".');
});
