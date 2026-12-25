<?php

namespace App\Matching;

/** Extracts the payer name from statement text, and measures how similar names are. */
final class PayerName
{
    private const NOISE = [
        'IBG', 'IBFT', 'TRF', 'TRANSFER', 'DUITNOW', 'FPX', 'INSTANT', 'CR', 'CREDIT', 'PAYMENT', 'PYMT', 'BAYARAN',
        'INVOIS', 'INVOICE', 'INV', 'REF', 'FROM', 'DARIPADA', 'DR', 'QR', 'GIRO', 'CDM', 'CASH', 'DEPOSIT', 'TO', 'FUND', 'RM',
        'BHD', 'BERHAD', 'SDN', 'ENTERPRISE', 'ENT', 'TRADING', 'RESOURCES', 'PLT', 'SYARIKAT', 'THE', 'CO', 'AND', 'M',
    ];

    /** A stable key for learned names: capitals, without numbers or common words. */
    public static function key(string $text): string
    {
        $text = preg_replace("/['’`.]/u", '', mb_strtoupper($text));
        // A token mixed with digits is a reference, not a name.
        $text = preg_replace('/[^\s]*\d[^\s]*/u', ' ', $text);
        $tokens = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_values(array_filter($tokens, fn ($t) => ! in_array($t, self::NOISE, true))));
    }

    /** Customer identity. "Ali Trading" and "Ali Enterprise" stay two different customers. */
    public static function customer(string $name): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * 0.0 - 1.0. Each word is matched with the most similar word on the other side,
     * so order does not matter and names cut off by the bank ("KEDAI RUNCIT MAJ") are still recognised.
     */
    public static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        $left = explode(' ', $a);
        $right = explode(' ', $b);

        return round((self::coverage($left, $right) + self::coverage($right, $left)) / 2, 4);
    }

    /** @param list<string> $from @param list<string> $in */
    private static function coverage(array $from, array $in): float
    {
        $total = $matched = 0.0;
        foreach ($from as $word) {
            $weight = strlen($word);
            $best = 0.0;
            foreach ($in as $other) {
                if ($word === $other) {
                    $best = 1.0;
                    break;
                }
                $short = min(strlen($word), strlen($other));
                if ($short >= 3 && (str_starts_with($word, $other) || str_starts_with($other, $word))) {
                    $best = max($best, 0.9);

                    continue;
                }
                $long = max(strlen($word), strlen($other));
                $ratio = 1 - levenshtein(substr($word, 0, 255), substr($other, 0, 255)) / $long;
                // Below 0.7 they are usually different words.
                $best = max($best, $ratio >= 0.7 ? $ratio : 0.0);
            }
            $total += $weight;
            $matched += $weight * $best;
        }

        return $matched / $total;
    }
}
