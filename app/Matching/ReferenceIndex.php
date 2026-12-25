<?php

namespace App\Matching;

/** Cari nombor invois dalam teks penyata yang bersepah: "INV-1023", "INV 1023 1024", "inv1023/1024". */
final class ReferenceIndex
{
    /** @var array<string, int> */
    private array $full = [];

    /** @var array<string, list<int>> nombor hujung -> id invois */
    private array $tail = [];

    /** @param iterable<Bill> $bills */
    public function __construct(iterable $bills)
    {
        foreach ($bills as $bill) {
            $parts = self::parts($bill->number);
            $this->full[implode('', $parts)] = $bill->id;
            $last = end($parts);
            if ($last !== false && ctype_digit($last) && strlen($last) >= 3) {
                $this->tail[$last][] = $bill->id;
            }
        }
    }

    /** @return array{full: list<int>, loose: list<int>} */
    public function find(string $description): array
    {
        $tokens = self::parts($description);
        $full = $loose = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            // Paling panjang dulu, supaya "INV 2026 0012" tak tersalah baca sebagai "INV2026".
            for ($size = min(5, $count - $i); $size >= 1; $size--) {
                $joined = implode('', array_slice($tokens, $i, $size));
                // Nombor semata-mata terlalu kabur untuk dikira rujukan penuh.
                if (isset($this->full[$joined]) && ! ctype_digit($joined)) {
                    $full[] = $this->full[$joined];
                    $i += $size - 1;

                    continue 2;
                }
            }
            $owners = $this->tail[$tokens[$i]] ?? [];
            if (count($owners) === 1) {
                // "INV1023 1024": nombor selepas rujukan penuh mewarisi awalannya.
                $full !== [] ? $full[] = $owners[0] : $loose[] = $owners[0];
            }
        }

        $full = array_values(array_unique($full));

        return ['full' => $full, 'loose' => array_values(array_diff(array_unique($loose), $full))];
    }

    /** @return list<string> */
    private static function parts(string $text): array
    {
        preg_match_all('/[A-Z]+|\d+/', strtoupper($text), $m);

        return $m[0];
    }
}
