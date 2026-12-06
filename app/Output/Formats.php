<?php

namespace App\Output;

use App\Cards\Movement;

final class Formats
{
    /**
     * The names make() accepts.
     */
    public const array NAMES = ['json', 'csv', 'tsv', 'markdown'];

    /**
     * @throws UnknownFormat when $format is not one of NAMES
     */
    public static function make(string $format, NumberStyle $style): Formatter
    {
        return match ($format) {
            'json' => new JsonFormatter,
            'csv' => new CsvFormatter($style),
            'tsv' => new TsvFormatter($style),
            'markdown' => new MarkdownFormatter($style),
            default => throw new UnknownFormat(sprintf('Unknown format "%s".', $format)),
        };
    }

    /**
     * A movement's fields as text for the text formats, in Movement::COLUMNS
     * order: the amount in $style, booleans as `true` or `false`, and null
     * as an empty string.
     *
     * @return list<string>
     */
    public static function cells(Movement $movement, NumberStyle $style): array
    {
        $fields = $movement->toArray();
        $fields['amount'] = $style->amount($fields['amount']);

        return array_values(array_map(fn (string|bool|null $value): string => match ($value) {
            true => 'true',
            false => 'false',
            null => '',
            default => $value,
        }, $fields));
    }
}
