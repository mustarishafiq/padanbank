<?php

namespace App\Http\Controllers;

use App\Actions\Ledger;
use App\Actions\LedgerConflict;
use App\Actions\SplitAlerts;
use App\Jobs\RefreshSuggestionsJob;
use App\Models\BankTransaction;
use App\Models\Pairing;
use App\Support\PaymentFilter;
use App\Support\SetAsideReason;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LedgerController extends Controller
{
    private const WAITING = 'Sent for approval. A second person must approve a payment this large.';

    public function __construct(private readonly Ledger $ledger) {}

    public function confirm(Request $request, int $id): RedirectResponse
    {
        if (! $this->ledger->confirm($this->pairing($id), $request->user(), $request->boolean('close_balance'))) {
            return $this->done(self::WAITING);
        }

        return $this->done($request->boolean('close_balance') ? 'Match confirmed and the small balance closed.' : 'Match confirmed. The payer name will be remembered.');
    }

    public function confirmAll(Request $request): RedirectResponse
    {
        [$done, $waiting, $failed] = $this->ledger->confirmAllCertain($request->user(), PaymentFilter::from($request));

        return $this->done("{$done} ".Str::plural('match', $done).' confirmed.'.($waiting ? " {$waiting} waiting for approval." : '').($failed ? " {$failed} skipped because something changed." : ''));
    }

    public function reject(Request $request, int $id): RedirectResponse
    {
        $this->ledger->reject($this->pairing($id), $request->user());

        return $this->done('Match rejected. It will not be suggested for this payment again.');
    }

    public function undo(Request $request, int $id): RedirectResponse
    {
        $this->ledger->undo($this->pairing($id), $request->user());

        return $this->done('Confirmation undone. The invoice balance is back.');
    }

    public function pair(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $data = $request->validate(
            ['invoices' => 'required|array|min:1|max:20', 'invoices.*' => 'integer|distinct|exists:invoices,id'],
            ['invoices.*' => 'Choose at least one invoice.'],
        );
        if (! $this->ledger->pairManually($transaction, array_map(intval(...), $data['invoices']), $request->user(), $request->boolean('close_balance'))) {
            return $this->done(self::WAITING);
        }

        return $this->done('Payment matched. The payer name will be remembered.');
    }

    public function approve(Request $request, int $id): RedirectResponse
    {
        $this->ledger->approve($this->pairing($id), $request->user());

        return $this->done('Payment approved. The payer name will be remembered.');
    }

    public function sendBack(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['note' => 'required|string|max:200'], ['note.*' => 'Write a reason of up to 200 characters.']);
        $this->ledger->sendBack($this->pairing($id), $data['note'], $request->user());

        return $this->done('Request sent back. The requester will see your reason.');
    }

    public function withdraw(Request $request, int $id): RedirectResponse
    {
        $this->ledger->withdraw($this->pairing($id), $request->user());

        return $this->done('Request withdrawn.');
    }

    public function closeBalance(Request $request, int $id): RedirectResponse
    {
        $this->ledger->closeBalance($this->pairing($id), $request->user());

        return $this->done('Small balance closed. The invoice is settled.');
    }

    public function setAside(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $data = $request->validate(
            ['reason' => ['required', Rule::enum(SetAsideReason::class)], 'note' => 'nullable|string|max:200'],
            ['reason.*' => 'Choose a reason.', 'note.*' => 'The note is over 200 characters.'],
        );
        $this->ledger->setAside($transaction, SetAsideReason::from($data['reason']), $data['note'] ?? null, $request->user());

        return $this->done('Payment set aside. It will not be matched to an invoice.');
    }

    public function restore(Request $request, BankTransaction $transaction): RedirectResponse
    {
        $this->ledger->restore($transaction, $request->user());

        return $this->done('Payment returned to review.');
    }

    public function checkSplit(Request $request, SplitAlerts $splits, int $id): RedirectResponse
    {
        $data = $request->validate(['note' => 'required|string|max:200', 'total_sen' => 'required|integer'], ['note.*' => 'Write what you found, in up to 200 characters.']);
        $splits->check($id, (int) $data['total_sen'], $data['note'], $request->user());

        return back()->with('notice', 'Marked as checked. A new payment from the same payer opens it again.');
    }

    private function pairing(int $id): Pairing
    {
        return Pairing::find($id) ?? throw new LedgerConflict('This match has changed or someone else already decided it. The list is now up to date.');
    }

    private function done(string $notice): RedirectResponse
    {
        // Every decision changes what the engine knows.
        RefreshSuggestionsJob::dispatch();

        return back()->with('notice', $notice);
    }
}
