<?php

namespace App\Output;

use App\Cards\Movement;

/**
 * A GitHub-flavoured table, with the amount column aligned right. A `|`
 * inside a field is escaped and each CR or LF becomes a space, so a field
 * never breaks the table.
 */
final readonly class MarkdownFormatter implements Formatter
{
    public function __construct(private NumberStyle $style) {}

    public function format(array $movements): string
    {
        $lines = [
            self::row(Movement::COLUMNS),
            '|'.implode('|', array_map(fn (string $column) => $column === 'amount' ? '---:' : '---', Movement::COLUMNS)).'|',
        ];

        foreach ($movements as $movement) {
            $lines[] = self::row(array_map(
                fn (string $cell) => str_replace('|', '\|', strtr($cell, "\r\n", '  ')),
                Formats::cells($movement, $this->style),
            ));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $cells
     */
    private static function row(array $cells): string
    {
        return '| '.implode(' | ', $cells).' |';
    }
}
