<?php

namespace App\Http\Controllers;

use App\Export\ReconciliationWorkbook;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\PayerAlias;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewController extends Controller
{
    private const TABS = ['kuning', 'hijau', 'merah', 'sah'];

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'kuning';

        return Inertia::render('Review', [
            'tab' => $tab,
            'counts' => fn () => collect(self::TABS)->mapWithKeys(fn ($t) => [$t => [
                'count' => $this->tab($t)->count(),
                'sen' => (int) $this->tab($t)->sum('amount_sen'),
            ]]),
            'working' => fn () => Import::whereIn('status', ['queued', 'reading', 'matching'])->exists(),
            'rows' => fn () => $this->tab($tab)
                ->with(['pairing.invoices', 'pairing.decider:id,name'])
                ->orderBy('date')->orderBy('id')
                ->paginate(40)->withQueryString()
                ->through(fn (BankTransaction $t) => [
                    ...$t->only('id', 'description', 'reference', 'amount_sen'),
                    'date' => self::date($t->date),
                    'pairing' => $t->pairing ? [
                        ...$t->pairing->only('id', 'band', 'score', 'reasons', 'difference_sen', 'status'),
                        'decided' => $t->pairing->decided_at ? $t->pairing->decider->name.', '.$t->pairing->decided_at->format('d/m/Y H:i') : null,
                        'invoices' => $t->pairing->invoices->map(self::invoice(...)),
                    ] : null,
                ]),
        ]);
    }

    public function openInvoices(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:100', 'sen' => 'required|integer|min:1']);
        $like = '%'.addcslashes($data['q'] ?? '', '%_\\').'%';

        return response()->json(Invoice::open()
            ->where(fn ($q) => $q->where('number', 'ilike', $like)->orWhere('customer', 'ilike', $like))
            // Baki paling hampir dengan bayaran di atas.
            ->orderByRaw('abs(amount_sen - paid_sen - ?)', [$data['sen']])->orderBy('id')
            ->limit(20)->get()->map(self::invoice(...)));
    }

    public function aliases(): Response
    {
        return Inertia::render('Aliases', ['most' => (int) PayerAlias::max('times'), 'aliases' => PayerAlias::orderByDesc('times')->orderBy('payer_key')->paginate(50)
            ->through(fn ($a) => $a->only('id', 'payer_key', 'customer', 'times'))]);
    }

    public function history(): Response
    {
        return Inertia::render('History', ['logs' => AuditLog::with('user:id,name')->latest('id')->paginate(50)
            ->through(fn ($l) => [...$l->only('id', 'action', 'summary'), 'by' => $l->user->name, 'day' => $l->created_at->format('d/m/Y'), 'time' => $l->created_at->format('H:i')])]);
    }

    public function export(): BinaryFileResponse
    {
        return response()->download(ReconciliationWorkbook::write(), 'padanbank-'.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
    }

    private function tab(string $tab): Builder
    {
        return match ($tab) {
            'sah' => BankTransaction::whereHas('pairing', fn ($p) => $p->where('status', 'confirmed')),
            'merah' => BankTransaction::whereDoesntHave('pairing'),
            default => BankTransaction::whereHas('pairing', fn ($p) => $p->where(['status' => 'suggested', 'band' => $tab])),
        };
    }

    private static function invoice(Invoice $i): array
    {
        return [
            ...$i->only('id', 'number', 'customer', 'amount_sen'), 'date' => self::date($i->date),
            'balance_sen' => $i->balanceSen(), 'allocated_sen' => (int) ($i->pivot->allocated_sen ?? 0),
        ];
    }

    private static function date(string $date): string
    {
        return date('d/m/Y', strtotime($date));
    }
}
