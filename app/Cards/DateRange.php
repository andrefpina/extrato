<?php

namespace App\Cards;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Calendar dates in Lisbon, inclusive at both ends.
 */
final readonly class DateRange
{
    /** Where extrato reads every day: Lisbon, whatever PHP's default timezone. */
    public const string TIMEZONE = 'Europe/Lisbon';

    public CarbonImmutable $from;

    public CarbonImmutable $to;

    /**
     * @throws InvalidArgumentException when $from is after $to
     */
    public function __construct(CarbonImmutable $from, CarbonImmutable $to)
    {
        $this->from = self::day($from);
        $this->to = self::day($to);

        if ($this->from->greaterThan($this->to)) {
            throw new InvalidArgumentException('The range starts after it ends.');
        }
    }

    public function contains(CarbonInterface $moment): bool
    {
        $day = self::day($moment);

        return $day->greaterThanOrEqualTo($this->from) && $day->lessThanOrEqualTo($this->to);
    }

    /**
     * The part of this range from $earliest on, or null when none of it is.
     */
    public function clampedTo(CarbonImmutable $earliest): ?self
    {
        $earliest = self::day($earliest);

        if ($this->to->lessThan($earliest)) {
            return null;
        }

        return new self($this->from->max($earliest), $this->to);
    }

    private static function day(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->startOfDay();
    }
}
