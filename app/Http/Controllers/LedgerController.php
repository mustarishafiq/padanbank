<?php

namespace App\Http\Controllers;

use App\Actions\Ledger;
use App\Actions\LedgerConflict;
use App\Jobs\RefreshSuggestionsJob;
use App\Models\BankTransaction;
use App\Models\Pairing;
use App\Support\PaymentFilter;
use App\Support\SetAsideReason;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LedgerController extends Controller
{
    private const WAITING = 'Dihantar untuk kelulusan. Seorang lagi perlu meluluskan bayaran sebesar ini.';

    public function __construct(private readonly Ledger $ledger) {}

    public function confirm(Request $request, int $id): RedirectResponse
    {
        if (! $this->ledger->confirm($this->pairing($id), $request->user(), $request->boolean('tutup_baki'))) {
            return $this->done(self::WAITING);
        }

        return $this->done($request->boolean('tutup_baki') ? 'Padanan disahkan dan baki kecil ditutup.' : 'Padanan disahkan. Nama pembayar akan diingati.');
    }

    public function confirmAll(Request $request): RedirectResponse
    {
        [$done, $waiting, $failed] = $this->ledger->confirmAllCertain($request->user(), PaymentFilter::from($request));

        return $this->done("{$done} padanan disahkan.".($waiting ? " {$waiting} menunggu kelulusan." : '').($failed ? " {$failed} dilangkau sebab dah berubah." : ''));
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
        if (! $this->ledger->pairManually($transaction, array_map(intval(...), $data['invoices']), $request->user(), $request->boolean('tutup_baki'))) {
            return $this->done(self::WAITING);
        }

        return $this->done('Bayaran dipadankan. Nama pembayar akan diingati.');
    }

    public function approve(Request $request, int $id): RedirectResponse
    {
        $this->ledger->approve($this->pairing($id), $request->user());

        return $this->done('Bayaran diluluskan. Nama pembayar akan diingati.');
    }

    public function sendBack(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['nota' => 'required|string|max:200'], ['nota.*' => 'Tulis sebab, tak lebih 200 aksara.']);
        $this->ledger->sendBack($this->pairing($id), $data['nota'], $request->user());

        return $this->done('Permohonan dipulangkan. Pemohon akan nampak sebabnya.');
    }

    public function withdraw(Request $request, int $id): RedirectResponse
    {
        $this->ledger->withdraw($this->pairing($id), $request->user());

        return $this->done('Permohonan ditarik balik.');
    }

    public function closeBalance(Request $request, int $id): RedirectResponse
    {
        $this->ledger->closeBalance($this->pairing($id), $request->user());

        return $this->done('Baki kecil ditutup. Invois dah selesai.');
    }

    public function setAside(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $data = $request->validate(
            ['sebab' => ['required', Rule::enum(SetAsideReason::class)], 'nota' => 'nullable|string|max:200'],
            ['sebab.*' => 'Pilih satu sebab.', 'nota.*' => 'Nota melebihi 200 aksara.'],
        );
        $this->ledger->setAside($transaction, SetAsideReason::from($data['sebab']), $data['nota'] ?? null, $request->user());

        return $this->done('Bayaran diasingkan. Ia tak akan dipadankan dengan invois.');
    }

    public function restore(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $this->ledger->restore($transaction, $request->user());

        return $this->done('Bayaran dikembalikan ke semakan.');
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
