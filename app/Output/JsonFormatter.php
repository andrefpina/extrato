<?php

namespace App\Output;

use App\Cards\Movement;

/**
 * A pretty-printed array of movement objects. It ignores the locale: it's
 * for programs, so amounts are always strings with a point.
 */
final readonly class JsonFormatter implements Formatter
{
    public function format(array $movements): string
    {
        return json_encode(
            array_map(fn (Movement $movement) => $movement->toArray(), $movements),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
    }
}
