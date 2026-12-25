<?php

namespace App\Actions;

use App\Matching\Bill;
use App\Matching\MatchingEngine;
use App\Matching\Txn;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use Illuminate\Support\Facades\DB;

/** Jalankan enjin pada semua yang belum diputuskan, dan gantikan cadangan lama. */
final class RefreshSuggestions
{
    public function __construct(private readonly MatchingEngine $engine) {}

    /** @param null|callable(float): void $progress 0.0 - 1.0 */
    public function run(?callable $progress = null): void
    {
        $txns = BankTransaction::unconfirmed()->orderBy('id')->get()
            ->map(fn ($t) => new Txn($t->id, $t->date, $t->description, $t->amount_sen))->all();
        $bills = Invoice::open()->orderBy('id')->get()
            ->map(fn ($i) => new Bill($i->id, $i->number, $i->customer, $i->date, $i->balanceSen()))->all();
        $settled = Invoice::whereColumn('paid_sen', 'amount_sen')->pluck('number')->all();
        $aliases = PayerAlias::all()->groupBy('payer_key')->map(fn ($g) => $g->pluck('customer')->all())->all();

        $total = max(1, count($txns));
        $proposals = $this->engine->match($txns, $bills, $aliases, $this->rejected(), $settled,
            fn (int $n) => $progress && $progress($n / $total));

        DB::transaction(function () use ($proposals) {
            // Enjin berjalan tanpa kunci. Sebelum menulis, tahan keputusan baru sekejap dan
            // buang cadangan yang dah lapuk sementara enjin berjalan.
            DB::select('SELECT pg_advisory_xact_lock(?)', [Ledger::LOCK]);
            Pairing::where('status', 'suggested')->delete();

            $confirmed = Pairing::where('status', 'confirmed')->pluck('bank_transaction_id')->flip();
            $balance = Invoice::open()->get()->mapWithKeys(fn ($i) => [$i->id => $i->balanceSen()]);
            $amount = BankTransaction::pluck('amount_sen', 'id');
            $rejected = $this->rejected();

            foreach ($proposals as $p) {
                $open = array_sum(array_map(fn ($id) => $balance[$id] ?? 0, $p->billIds));
                if (isset($confirmed[$p->txnId])
                    || $p->differenceSen !== $amount[$p->txnId] - $open
                    || in_array(implode(',', $p->billIds), $rejected[$p->txnId] ?? [], true)) {
                    continue;
                }
                Pairing::create([
                    'bank_transaction_id' => $p->txnId, 'status' => 'suggested', 'band' => $p->band->value,
                    'score' => $p->score, 'reasons' => $p->reasons, 'difference_sen' => $p->differenceSen,
                ])->invoices()->attach($p->billIds);
            }
        });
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
