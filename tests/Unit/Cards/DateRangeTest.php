<?php

use App\Cards\DateRange;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

it('starts both ends at midnight in Lisbon', function () {
    $range = new DateRange(
        CarbonImmutable::parse('2026-07-01T15:45:00', 'Europe/Lisbon'),
        CarbonImmutable::parse('2026-07-31T08:10:00', 'Europe/Lisbon'),
    );

    expect($range->from->toIso8601String())->toBe('2026-07-01T00:00:00+01:00')
        ->and($range->to->toIso8601String())->toBe('2026-07-31T00:00:00+01:00');
});

it('reads each end as a Lisbon calendar date', function () {
    // 23:30 UTC on 31 July is already 1 August in Lisbon.
    $range = new DateRange(CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31T23:30:00Z'));

    expect($range->to->toIso8601String())->toBe('2026-08-01T00:00:00+01:00');
});

it('contains the Lisbon calendar dates from start to end, inclusive', function () {
    // Lisbon is UTC+1 in summer, so 23:30 UTC is already the next day there.
    $july = new DateRange(CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31'));

    expect($july->contains(CarbonImmutable::parse('2026-07-31T23:30:00Z')))->toBeFalse()   // 1 August in Lisbon
        ->and($july->contains(CarbonImmutable::parse('2026-06-30T23:30:00Z')))->toBeTrue()  // 1 July in Lisbon
        ->and($july->contains(CarbonImmutable::parse('2026-07-31T22:59:59Z')))->toBeTrue()  // 31 July, 23:59:59 in Lisbon
        ->and($july->contains(CarbonImmutable::parse('2026-06-30T22:59:59Z')))->toBeFalse() // 30 June, 23:59:59 in Lisbon
        ->and($july->contains(CarbonImmutable::parse('2026-07-15T12:00:00Z')))->toBeTrue();
});

it('does not change the moment it is given', function () {
    $july = new DateRange(CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31'));
    $moment = Carbon::parse('2026-07-15T12:00:00Z');

    $july->contains($moment);

    expect($moment->toIso8601String())->toBe('2026-07-15T12:00:00+00:00');
});

it('may be a single day', function () {
    $day = new DateRange(
        CarbonImmutable::parse('2026-11-01T20:00:00', 'Europe/Lisbon'),
        CarbonImmutable::parse('2026-11-01T08:00:00', 'Europe/Lisbon'),
    );

    expect($day->contains(CarbonImmutable::parse('2026-11-01T23:59:59', 'Europe/Lisbon')))->toBeTrue()
        ->and($day->contains(CarbonImmutable::parse('2026-11-02T00:00:00', 'Europe/Lisbon')))->toBeFalse();
});

it('refuses a start after its end', function () {
    expect(fn () => new DateRange(CarbonImmutable::parse('2026-11-02'), CarbonImmutable::parse('2026-11-01')))->toThrow(InvalidArgumentException::class);
});

it('clamps its start to the earliest date a provider serves', function () {
    $r = new DateRange(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

    $clamped = $r->clampedTo(CarbonImmutable::parse('2026-11-10'));

    expect($clamped?->from->toDateString())->toBe('2026-11-10')
        ->and($clamped?->to->toDateString())->toBe('2026-11-30');
});

it('clamps to the Lisbon calendar date of the earliest moment', function () {
    $r = new DateRange(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

    expect($r->clampedTo(CarbonImmutable::parse('2026-11-10T15:30:00', 'Europe/Lisbon'))?->from->toIso8601String())->toBe('2026-11-10T00:00:00+00:00');
});

it('keeps its start when the earliest date is before it', function () {
    $r = new DateRange(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

    expect($r->clampedTo(CarbonImmutable::parse('2026-10-01'))?->from->toDateString())->toBe('2026-11-01');
});

it('keeps its last day when the earliest date is that day', function () {
    $r = new DateRange(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

    $clamped = $r->clampedTo(CarbonImmutable::parse('2026-11-30'));

    expect($clamped?->from->toDateString())->toBe('2026-11-30')
        ->and($clamped?->to->toDateString())->toBe('2026-11-30');
});

it('is empty when it ends before the earliest date', function () {
    $r = new DateRange(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

    expect($r->clampedTo(CarbonImmutable::parse('2026-12-01')))->toBeNull();
});
