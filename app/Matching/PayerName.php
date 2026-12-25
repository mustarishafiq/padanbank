<?php

namespace App\Matching;

/** Keluarkan nama pembayar daripada teks penyata, dan ukur keserupaan nama. */
final class PayerName
{
    private const NOISE = [
        'IBG', 'IBFT', 'TRF', 'TRANSFER', 'DUITNOW', 'FPX', 'INSTANT', 'CR', 'CREDIT', 'PAYMENT', 'PYMT', 'BAYARAN',
        'INVOIS', 'INVOICE', 'INV', 'REF', 'FROM', 'DARIPADA', 'DR', 'QR', 'GIRO', 'CDM', 'CASH', 'DEPOSIT', 'TO', 'FUND', 'RM',
        'BHD', 'BERHAD', 'SDN', 'ENTERPRISE', 'ENT', 'TRADING', 'RESOURCES', 'PLT', 'SYARIKAT', 'THE', 'CO', 'AND', 'M',
    ];

    /** Kunci stabil untuk kamus nama: huruf besar, tanpa nombor dan perkataan am. */
    public static function key(string $text): string
    {
        $text = preg_replace("/['’`.]/u", '', mb_strtoupper($text));
        // Token bercampur nombor ialah rujukan, bukan nama.
        $text = preg_replace('/[^\s]*\d[^\s]*/u', ' ', $text);
        $tokens = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_values(array_filter($tokens, fn ($t) => ! in_array($t, self::NOISE, true))));
    }

    /** Identiti pelanggan. "Ali Trading" dan "Ali Enterprise" kekal dua pelanggan berlainan. */
    public static function customer(string $name): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * 0.0 - 1.0. Setiap perkataan dipadankan dengan perkataan paling serupa di sebelah sana,
     * jadi susunan tak penting dan nama yang dipotong bank ("KEDAI RUNCIT MAJ") masih dikenali.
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
                // Bawah 0.7 biasanya perkataan yang memang berlainan.
                $best = max($best, $ratio >= 0.7 ? $ratio : 0.0);
            }
            $total += $weight;
            $matched += $weight * $best;
        }

        return $matched / $total;
    }
}
