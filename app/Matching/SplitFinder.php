<?php

namespace App\Matching;

/**
 * Finds payments that may be one large payment, split to stay under the approval limit.
 *
 * A group is one payer, within a few days, where every payment is under the limit but the total reaches it.
 * That alone is common in honest trade, so a group also needs a sign: two payments just under the limit,
 * or enough money for one invoice to reach the limit.
 */
final class SplitFinder
{
    /** The defaults. Each company can choose its own. */
    public const DAYS = 7;

    /** "Just under" means at least this share of the limit, in percent. */
    public const NEAR = 80;

    /**
     * @param  list<array{id: int, date: string, sen: int, who: list<string>, invoices: list<int>}>  $payments  who: every identity this payment may belong to
     * @return list<array{who: string, ids: list<int>, sen: int, first: string, last: string, reason: string}>
     */
    public static function find(array $payments, int $limitSen, int $days = self::DAYS, int $near = self::NEAR): array
    {
        $byPayer = [];
        foreach ($payments as $p) {
            if ($p['sen'] < $limitSen) {
                foreach (array_unique($p['who']) as $who) {
                    $byPayer[$who][] = $p;
                }
            }
        }

        $groups = [];
        foreach ($byPayer as $who => $list) {
            usort($list, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
            for ($i = 0; $i < count($list);) {
                $end = date('Y-m-d', strtotime($list[$i]['date'].' UTC +'.($days - 1).' days'));
                $group = [];
                for ($j = $i; $j < count($list) && $list[$j]['date'] <= $end; $j++) {
                    $group[] = $list[$j];
                }
                $reason = self::reason($group, $limitSen, $near);
                if ($reason === null) {
                    $i++;

                    continue;
                }
                $groups[] = [
                    'who' => (string) $who, 'ids' => array_column($group, 'id'), 'sen' => array_sum(array_column($group, 'sen')),
                    'first' => $group[0]['date'], 'last' => end($group)['date'], 'reason' => $reason,
                ];
                $i = $j;
            }
        }

        // The same payments can be found by payer and by customer. Keep the larger group.
        usort($groups, fn ($a, $b) => [count($b['ids']), $a['first'], $a['who']] <=> [count($a['ids']), $b['first'], $b['who']]);
        $kept = [];
        foreach ($groups as $g) {
            if (! array_any($kept, fn ($k) => array_diff($g['ids'], $k['ids']) === [])) {
                $kept[] = $g;
            }
        }

        return $kept;
    }

    private static function reason(array $group, int $limitSen, int $near): ?string
    {
        if (count(array_filter($group, fn ($p) => $limitSen * $near <= $p['sen'] * 100)) >= 2) {
            return 'near';
        }
        $perInvoice = $times = [];
        foreach ($group as $p) {
            foreach ($p['invoices'] as $invoice) {
                $perInvoice[$invoice] = ($perInvoice[$invoice] ?? 0) + $p['sen'];
                $times[$invoice] = ($times[$invoice] ?? 0) + 1;
            }
        }
        foreach ($perInvoice as $invoice => $sen) {
            if ($times[$invoice] >= 2 && $sen >= $limitSen) {
                return 'invoice';
            }
        }

        return null;
    }
}
