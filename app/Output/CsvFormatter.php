<?php

namespace App\Output;

use App\Cards\Movement;
use RuntimeException;

/**
 * RFC 4180 with a header row and CRLF line ends. A field is quoted when it
 * holds the separator, a quote, a tab, a space or a line break, and quotes
 * inside it are doubled. With a locale, the file starts with a UTF-8 BOM and
 * the separator is `;` when the decimal mark is a comma, as Excel expects.
 */
final readonly class CsvFormatter implements Formatter
{
    private const string BOM = "\xEF\xBB\xBF";

    public function __construct(private NumberStyle $style) {}

    public function format(array $movements): string
    {
        $separator = $this->style->decimalMark() === ',' ? ';' : ',';
        $handle = fopen('php://temp', 'r+') ?: throw new RuntimeException('Could not open a buffer for the CSV.');

        try {
            fputcsv($handle, Movement::COLUMNS, $separator, '"', '', "\r\n");

            foreach ($movements as $movement) {
                fputcsv($handle, Formats::cells($movement, $this->style), $separator, '"', '', "\r\n");
            }

            rewind($handle);
            $csv = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if ($csv === false) {
            throw new RuntimeException('Could not read the CSV back from its buffer.');
        }

        return ($this->style->isLocalized() ? self::BOM : '').$csv;
    }
}
