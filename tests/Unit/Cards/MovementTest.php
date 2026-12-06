<?php

use App\Cards\Movement;

it('lists its fields in the column order of every format', function () {
    $movement = new Movement('demo', 'CARD …7890', '2026-11-03', 'Grocer', 'Food', '-12.34', 'EUR', true, 'mv-1');

    expect(array_keys($movement->toArray()))->toBe(Movement::COLUMNS)
        ->and(Movement::COLUMNS)->toBe(['provider', 'account', 'date', 'description', 'details', 'amount', 'currency', 'settled', 'id']);
});

it('puts each field under its own column', function () {
    $movement = new Movement('demo', 'CARD …7890', '2026-11-03', 'Grocer', 'Food', '-12.34', 'EUR', true, 'mv-1');

    expect($movement->toArray())->toBe([
        'provider' => 'demo',
        'account' => 'CARD …7890',
        'date' => '2026-11-03',
        'description' => 'Grocer',
        'details' => 'Food',
        'amount' => '-12.34',
        'currency' => 'EUR',
        'settled' => true,
        'id' => 'mv-1',
    ]);
});

it('keeps missing details and id as null', function () {
    $movement = new Movement('demo', 'CARD …7890', '2026-11-03', 'Grocer', null, '-12.34', 'EUR', false, null);

    expect($movement->toArray())
        ->details->toBeNull()
        ->id->toBeNull()
        ->settled->toBeFalse();
});
