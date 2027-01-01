<?php

namespace App\Cards;

final readonly class Account
{
    public function __construct(public string $id, public string $label) {}

    /**
     * The number as it may be shown: its last 4 characters, written `…1234`.
     */
    public static function masked(string $number): string
    {
        return '…'.mb_substr($number, -4);
    }

    /**
     * Whether `--account` names this account: the last 4 characters of its
     * id, the last 4 its label ends in as `…1234`, which is how an opaque id
     * is still found by its card number, or its whole label in any case.
     */
    public function matches(string $needle): bool
    {
        return mb_substr($this->id, -4) === $needle
            || str_ends_with($this->label, '…'.$needle)
            || mb_strtolower($this->label) === mb_strtolower($needle);
    }
}
