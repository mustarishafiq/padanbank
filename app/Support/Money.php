<?php

namespace App\Support;

use InvalidArgumentException;

/** Semua duit disimpan sebagai integer sen. Float tak digunakan langsung. */
final class Money
{
    /** "1,300.50" / "RM 1300.5" -> 130050 */
    public static function parse(string $value): int
    {
        $clean = preg_replace('/^(RM|MYR)\s*/i', '', trim($value));

        if (! preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/', $clean, $m)) {
            throw new InvalidArgumentException("Jumlah \"{$value}\" tak dapat dibaca. Contoh yang betul: 1,300.50");
        }

        $ringgit = str_replace(',', '', $m[1]);
        if (strlen($ringgit) > 12) {
            throw new InvalidArgumentException("Jumlah \"{$value}\" terlalu besar.");
        }

        return (int) $ringgit * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function format(int $sen): string
    {
        return ($sen < 0 ? '-' : '').'RM'.number_format(intdiv(abs($sen), 100)).'.'.str_pad((string) (abs($sen) % 100), 2, '0', STR_PAD_LEFT);
    }
}
