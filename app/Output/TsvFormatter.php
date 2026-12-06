<?php

namespace App\Output;

use App\Cards\Movement;

/**
 * A header row and one line per movement, with LF line ends. Each tab, CR
 * or LF inside a field becomes a space, so a field never splits a row.
 */
final readonly class TsvFormatter implements Formatter
{
    public function __construct(private NumberStyle $style) {}

    public function format(array $movements): string
    {
        $lines = [implode("\t", Movement::COLUMNS)];

        foreach ($movements as $movement) {
            $lines[] = implode("\t", array_map(
                fn (string $cell) => strtr($cell, "\t\r\n", '   '),
                Formats::cells($movement, $this->style),
            ));
        }

        return implode("\n", $lines)."\n";
    }
}
