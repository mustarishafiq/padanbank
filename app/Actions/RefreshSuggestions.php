<?php

namespace App\Actions;

use App\Matching\Bill;
use App\Matching\MatchingEngine;
use App\Matching\Txn;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Runs the engine on everything undecided and updates the suggestions. A suggestion that has not changed keeps
 * its id, so details someone has open do not go stale each time another person confirms something. */
final class RefreshSuggestions
{
    public function __construct(private readonly MatchingEngine $engine, private readonly SplitAlerts $splits) {}

    /** @param null|callable(float): void $progress 0.0 - 1.0 */
    public function run(?callable $progress = null): void
    {
        $txns = BankTransaction::undecided()->orderBy('id')->get()
            ->map(fn ($t) => new Txn($t->id, $t->date, $t->description, $t->amount_sen))->all();
        $bills = Invoice::available()->orderBy('id')->get()
            ->map(fn ($i) => new Bill($i->id, $i->number, $i->customer, $i->date, $i->balanceSen()))->all();
        $settled = Invoice::where('balance_sen', 0)->pluck('number')->all();
        $aliases = PayerAlias::all()->groupBy('payer_key')->map(fn ($g) => $g->pluck('customer')->all())->all();

        $total = max(1, count($txns));
        $proposals = $this->engine->match($txns, $bills, $aliases, $this->rejected(), $settled,
            fn (int $n) => $progress && $progress($n / $total));

        DB::transaction(function () use ($proposals) {
            // The engine runs without locks. Before writing, hold back new decisions for a moment and
            // drop suggestions that went stale while the engine was running.
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [Ledger::LOCK, Tenant::id()]);

            $waiting = BankTransaction::undecided()->pluck('id')->flip();
            $balance = Invoice::available()->pluck('balance_sen', 'id');
            $amount = BankTransaction::pluck('amount_sen', 'id');
            $rejected = $this->rejected();

            $old = Pairing::where('status', 'suggested')->with('invoices:id')->get()->toBase()
                ->keyBy(fn ($p) => self::key($p->bank_transaction_id, $p->invoices->pluck('id')->all(), $p->difference_sen));

            $fresh = array_filter($proposals, function ($p) use ($waiting, $balance, $amount, $rejected) {
                $open = array_sum(array_map(fn ($id) => $balance[$id] ?? 0, $p->billIds));

                return isset($waiting[$p->txnId])
                    && $p->differenceSen === $amount[$p->txnId] - $open
                    && ! in_array(implode(',', $p->billIds), $rejected[$p->txnId] ?? [], true);
            });
            $keys = array_map(fn ($p) => self::key($p->txnId, $p->billIds, $p->differenceSen), $fresh);
            Pairing::whereKey($old->except($keys)->pluck('id'))->delete();

            foreach ($fresh as $i => $p) {
                $now = ['band' => $p->band->value, 'score' => $p->score, 'reasons' => $p->reasons, 'by_model' => $p->byModel];
                if ($same = $old->get($keys[$i])) {
                    $same->update($now);

                    continue;
                }
                Pairing::create([
                    ...$now, 'bank_transaction_id' => $p->txnId, 'status' => 'suggested', 'difference_sen' => $p->differenceSen,
                ])->invoices()->attach($p->billIds);
            }
            $this->splits->refresh();
        });
    }

    /** @param list<int> $billIds */
    private static function key(int $txnId, array $billIds, int $differenceSen): string
    {
        sort($billIds);

        return $txnId.':'.implode(',', $billIds).':'.$differenceSen;
    }

    /** @return array<int, list<string>> */
    private function rejected(): array
    {
        $out = [];
        foreach (Pairing::where('status', 'rejected')->with('invoices:id')->get() as $p) {
            $out[$p->bank_transaction_id][] = $p->invoices->pluck('id')->sort()->implode(',');
        }

        return $out;
    }
}
