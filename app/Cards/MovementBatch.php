<?php

namespace App\Cards;

use Carbon\CarbonImmutable;

final readonly class MovementBatch
{
    /**
     * @param  list<Movement>  $movements
     * @param  CarbonImmutable|null  $unfetchedBefore  the first day the provider could serve, when the range reached further back
     */
    public function __construct(public array $movements, public ?CarbonImmutable $unfetchedBefore = null) {}
}
