<?php

namespace App\Output;

use Locale;
use NumberFormatter;
use ResourceBundle;

/**
 * How amounts are written in the text formats: with the decimal mark of a
 * locale, or with a point when no locale was asked for. The system locale
 * is never read, so a command gives the same file on any machine.
 */
final readonly class NumberStyle
{
    private function __construct(private string $decimalMark, private bool $localized) {}

    public static function neutral(): self
    {
        return new self('.', false);
    }

    /**
     * @throws UnknownLocale when the intl extension has no data for $locale
     */
    public static function forLocale(string $locale): self
    {
        $canonical = Locale::canonicalize($locale);
        $known = ResourceBundle::getLocales('');

        if ($canonical === null || $known === false || ! in_array($canonical, $known, true)) {
            throw new UnknownLocale(sprintf('Unknown locale "%s".', $locale));
        }

        $formatter = new NumberFormatter($canonical, NumberFormatter::DECIMAL);

        return new self($formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL), true);
    }

    /**
     * Whether a locale was asked for, rather than the neutral style.
     */
    public function isLocalized(): bool
    {
        return $this->localized;
    }

    public function decimalMark(): string
    {
        return $this->decimalMark;
    }

    /**
     * A decimal string such as '-1234.56' with this style's decimal mark.
     * It never adds a thousands separator.
     */
    public function amount(string $decimal): string
    {
        return str_replace('.', $this->decimalMark, $decimal);
    }
}
