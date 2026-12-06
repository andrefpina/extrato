<?php

use App\Cards\Amount;

it('writes cents as a decimal string', function (int $cents, string $amount) {
    expect(Amount::fromCents($cents))->toBe($amount);
})->with([
    [-123456, '-1234.56'],
    [5, '0.05'],
    [-5, '-0.05'],
    [0, '0.00'],
    [150000, '1500.00'],
    [-100, '-1.00'],
    [99, '0.99'],
    [PHP_INT_MIN, '-92233720368547758.08'],
]);
