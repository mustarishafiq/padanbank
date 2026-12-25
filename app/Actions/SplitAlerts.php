<?php

namespace App\Actions;

use App\Matching\PayerName;
use App\Matching\SplitFinder;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SplitAlert;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Keeps the warnings about split payments up to date, and records who checked them. */
final class SplitAlerts
{
    /** Names shorter than this are too common to stand for a longer one that the bank cut off. */
    private const SHORT = 10;

    /** Run inside the transaction and lock of RefreshSuggestions. An alert that is still true keeps its id. */
    public function refresh(): void
    {
        $limit = Company::approvalLimit();
        $groups = SplitFinder::find($this->payments($limit), $limit);

        $open = SplitAlert::open()->with('payments:id')->orderBy('id')->get()->toBase()->keyBy('id');
        $checked = DB::table('split_alert_payments')->join('split_alerts', 'split_alerts.id', '=', 'split_alert_id')
            ->whereNotNull('checked_at')->pluck('bank_transaction_id')->flip()->all();

        foreach ($groups as $g) {
            // One new payment is enough to open the group again.
            if (array_diff_key(array_flip($g['ids']), $checked) === []) {
                continue;
            }
            $now = [
                'payer' => $g['who'], 'reason' => $g['reason'], 'total_sen' => $g['sen'], 'limit_sen' => $limit,
                'first_date' => $g['first'], 'last_date' => $g['last'],
            ];
            $same = $open->first(fn ($a) => $a->payments->pluck('id')->intersect($g['ids'])->isNotEmpty());
            if ($same) {
                $open->forget($same->id);
                $same->update($now);
            }
            if ($same?->payments->pluck('id')->sort()->values()->all() !== collect($g['ids'])->sort()->values()->all()) {
                ($same ?? SplitAlert::create($now))->payments()->sync($g['ids']);
            }
        }
        SplitAlert::whereKey($open->keys())->delete();
    }

    /** @param int $seenSen the total on the screen, so nobody clears a payment they never saw */
    public function check(int $id, int $seenSen, string $note, User $user): void
    {
        DB::transaction(function () use ($id, $seenSen, $note, $user) {
            DB::select('SELECT pg_advisory_xact_lock_shared(?, ?)', [Ledger::LOCK, Tenant::id()]);
            $alert = SplitAlert::open()->lockForUpdate()->find($id);
            if (! $alert || $alert->total_sen !== $seenSen) {
                throw new LedgerConflict('This warning has changed or someone else already checked it. The list is now up to date.');
            }
            if (! $user->refresh()->active || ! $user->role->canApprove()) {
                throw new LedgerConflict('Only a supervisor or admin can check this warning.');
            }
            if ($alert->payments()->decidedBy($user)->exists()) {
                throw new LedgerConflict('You decided one of these payments. Someone else must check this warning.');
            }
            $alert->update(['checked_by' => $user->id, 'checked_at' => now(), 'note' => $note]);
            AuditLog::create(['user_id' => $user->id, 'action' => 'check split', 'summary' => sprintf(
                'Checked %d payments from %s, %s in total: %s', $alert->payments()->count(), $alert->payer, Money::format($alert->total_sen), $note)]);
        });
    }

    /**
     * Every payment under the limit, with who it may be from: the payer in the text, and the customer of its match.
     * Both are used, so matching one part to another customer does not hide it. Set-aside payments count too.
     */
    private function payments(int $limit): array
    {
        // Two plain queries: right after a large import PostgreSQL has no statistics, and one joined query took 20 seconds.
        $matches = [];
        foreach (DB::select("
            SELECT p.bank_transaction_id AS id, p.requested_by, i.id AS invoice, i.customer
            FROM pairings p JOIN invoice_pairing ip ON ip.pairing_id = p.id JOIN invoices i ON i.id = ip.invoice_id
            WHERE p.status IN ('pending', 'confirmed') OR (p.status = 'suggested' AND p.band = 'certain')") as $m) {
            $matches[$m->id][] = $m;
        }
        $rows = array_filter(
            DB::select('SELECT id, date::text AS date, description, amount_sen FROM bank_transactions WHERE amount_sen < ? ORDER BY id', [$limit]),
            fn ($r) => ($matches[$r->id][0]->requested_by ?? null) === null, // two people already saw a requested one
        );
        $resolve = $this->resolver();

        return array_map(function ($r) use ($resolve, $matches) {
            $found = $matches[$r->id] ?? [];
            $customers = array_unique(array_map(fn ($m) => PayerName::customer($m->customer), $found));
            $payer = $resolve(PayerName::key($r->description));

            return [
                'id' => $r->id, 'date' => $r->date, 'sen' => $r->amount_sen,
                'who' => array_values(array_filter([$payer, count($customers) === 1 ? reset($customers) : null])),
                'invoices' => array_column($found, 'invoice'),
            ];
        }, array_values($rows));
    }

    /** @return callable(string): ?string payer text => customer if only one fits, otherwise the payer's own name */
    private function resolver(): callable
    {
        $customers = [];
        foreach (DB::table('invoices')->distinct()->pluck('customer') as $name) {
            $customers[PayerName::customer($name)] = PayerName::key($name);
        }
        $aliases = DB::table('payer_aliases')->get()->groupBy('payer_key')->map(fn ($g) => $g->pluck('customer')->all());
        $known = [];

        return function (string $key) use ($customers, $aliases, &$known) {
            if ($key === '') {
                return null;
            }

            return $known[$key] ??= (function () use ($key, $customers, $aliases) {
                $exact = array_keys($customers, $key, true);
                $fits = $exact ?: (strlen($key) >= self::SHORT ? array_keys(array_filter($customers, fn ($c) => str_starts_with($c, $key))) : []);
                $fits = $fits ?: ($aliases[$key] ?? []);

                return count($fits) === 1 ? $fits[0] : $key;
            })();
        };
    }
}
