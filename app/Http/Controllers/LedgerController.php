<?php

namespace App\Http\Controllers;

use App\Actions\Ledger;
use App\Actions\LedgerConflict;
use App\Jobs\RefreshSuggestionsJob;
use App\Models\BankTransaction;
use App\Models\Pairing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LedgerController extends Controller
{
    public function __construct(private readonly Ledger $ledger) {}

    public function confirm(Request $request, int $id): RedirectResponse
    {
        $this->ledger->confirm($this->pairing($id), $request->user());

        return $this->done('Padanan disahkan. Nama pembayar akan diingati.');
    }

    public function confirmAll(Request $request): RedirectResponse
    {
        [$done, $failed] = $this->ledger->confirmAllCertain($request->user());

        return $this->done("{$done} padanan disahkan.".($failed ? " {$failed} dilangkau sebab dah berubah." : ''));
    }

    public function reject(Request $request, int $id): RedirectResponse
    {
        $this->ledger->reject($this->pairing($id), $request->user());

        return $this->done('Padanan ditolak. Ia tak akan dicadangkan lagi untuk bayaran ini.');
    }

    public function undo(Request $request, int $id): RedirectResponse
    {
        $this->ledger->undo($this->pairing($id), $request->user());

        return $this->done('Pengesahan dibatalkan. Baki invois dikembalikan.');
    }

    public function pair(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $data = $request->validate(
            ['invoices' => 'required|array|min:1|max:20', 'invoices.*' => 'integer|distinct|exists:invoices,id'],
            ['invoices.*' => 'Pilih sekurang-kurangnya satu invois.'],
        );
        $this->ledger->pairManually($transaction, array_map(intval(...), $data['invoices']), $request->user());

        return $this->done('Bayaran dipadankan. Nama pembayar akan diingati.');
    }

    private function pairing(int $id): Pairing
    {
        return Pairing::find($id) ?? throw new LedgerConflict('Padanan ini dah berubah atau dah diputuskan orang lain. Senarai telah dikemas kini.');
    }

    private function done(string $notice): RedirectResponse
    {
        // Setiap keputusan mengubah apa yang enjin tahu.
        RefreshSuggestionsJob::dispatch();

        return back()->with('notice', $notice);
    }
}
