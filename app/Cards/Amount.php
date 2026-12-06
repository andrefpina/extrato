<?php

namespace App\Cards;

final class Amount
{
    /**
     * Cents as a decimal string, so no float ever rounds it: -123456 is
     * '-1234.56'. Built from the digits, so even PHP_INT_MIN is exact.
     */
    public static function fromCents(int $cents): string
    {
        $digits = str_pad(ltrim((string) $cents, '-'), 3, '0', STR_PAD_LEFT);

        return ($cents < 0 ? '-' : '').substr($digits, 0, -2).'.'.substr($digits, -2);
    }
}
