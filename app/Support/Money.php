<?php

namespace App\Support;

use InvalidArgumentException;

/** All money is stored as integer sen. Floats are never used. */
final class Money
{
    /** "1,300.50" / "RM 1300.5" -> 130050 */
    public static function parse(string $value): int
    {
        $clean = preg_replace('/^(RM|MYR)\s*/i', '', trim($value));

        if (! preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/', $clean, $m)) {
            throw new InvalidArgumentException("The amount \"{$value}\" cannot be read. Write it like 1,300.50.");
        }

        $ringgit = str_replace(',', '', $m[1]);
        if (strlen($ringgit) > 12) {
            throw new InvalidArgumentException("The amount \"{$value}\" is too large.");
        }

        return (int) $ringgit * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function format(int $sen): string
    {
        return ($sen < 0 ? '-' : '').'RM'.number_format(intdiv(abs($sen), 100)).'.'.str_pad((string) (abs($sen) % 100), 2, '0', STR_PAD_LEFT);
    }
}
