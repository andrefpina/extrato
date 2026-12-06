<?php

namespace App\Output;

use App\Cards\Movement;

interface Formatter
{
    /**
     * The whole file: every movement, in Movement::COLUMNS order.
     *
     * @param  list<Movement>  $movements
     */
    public function format(array $movements): string;
}
