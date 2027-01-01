<?php

namespace App\Cards;

use Carbon\CarbonImmutable;

final readonly class MovementBatch
{
    /**
     * @param  list<Movement>  $movements
     * @param  CarbonImmutable|null  $unfetchedBefore  the first day the provider could serve, when the range reached further back
     * @param  bool  $partial  whether the days before unfetchedBefore were listed in part, and may be incomplete, rather than not fetched at all
     */
    public function __construct(
        public array $movements,
        public ?CarbonImmutable $unfetchedBefore = null,
        public bool $partial = false,
    ) {}
}
