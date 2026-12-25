<?php

namespace App\Http\Controllers;

use App\Actions\Ledger;
use App\Export\ReconciliationWorkbook;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\PayerAlias;
use App\Support\PaymentFilter;
use App\Support\SetAsideReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewController extends Controller
{
    private const TABS = ['kuning', 'hijau', 'merah', 'sah', 'asing'];

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'kuning';

        $filter = PaymentFilter::from($request);
        $sort = $request->query('susun') === 'jumlah' ? 'jumlah' : 'tarikh';

        return Inertia::render('Review', [
            'tab' => $tab,
            'filter' => ['q' => $filter->search, 'bulan' => $filter->month ?? '', 'susun' => $sort],
            'months' => fn () => BankTransaction::selectRaw("DISTINCT to_char(date, 'YYYY-MM') AS month")->orderBy('month')->pluck('month'),
            'reasons' => fn () => array_map(fn ($r) => ['key' => $r->value, 'label' => $r->label()], SetAsideReason::cases()),
            'write_off_limit' => Ledger::MAX_WRITE_OFF,
            'counts' => fn () => collect(self::TABS)->mapWithKeys(fn ($t) => [$t => [
                'count' => $filter->apply(self::tab($t))->count(),
                'sen' => (int) $filter->apply(self::tab($t))->sum('amount_sen'),
            ]]),
            'working' => fn () => Import::whereIn('status', ['queued', 'reading', 'matching'])->exists(),
            'rows' => fn () => $filter->apply(self::tab($tab))
                ->with(['pairing.invoices', 'pairing.decider:id,name', 'setAsideBy:id,name'])
                ->when($sort === 'jumlah', fn ($q) => $q->orderByDesc('amount_sen'))
                ->orderBy('date')->orderBy('id')
                ->paginate(40)->withQueryString()
                ->through(fn (BankTransaction $t) => [
                    ...$t->only('id', 'description', 'reference', 'amount_sen'),
                    'date' => self::date($t->date),
                    'aside' => $t->set_aside_at ? [
                        'reason' => $t->set_aside_reason->label(), 'note' => $t->set_aside_note,
                        'by' => $t->setAsideBy->name.', '.$t->set_aside_at->format('d/m/Y H:i'),
                    ] : null,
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
            ->orderByRaw('abs(balance_sen - ?)', [$data['sen']])->orderBy('id')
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

    public static function tab(string $tab): Builder
    {
        return match ($tab) {
            'sah' => BankTransaction::whereHas('pairing', fn ($p) => $p->where('status', 'confirmed')),
            'asing' => BankTransaction::whereNotNull('set_aside_at'),
            'merah' => BankTransaction::whereNull('set_aside_at')->whereDoesntHave('pairing'),
            default => BankTransaction::whereHas('pairing', fn ($p) => $p->where(['status' => 'suggested', 'band' => $tab])),
        };
    }

    private static function invoice(Invoice $i): array
    {
        return [
            ...$i->only('id', 'number', 'customer', 'amount_sen'), 'date' => self::date($i->date),
            'balance_sen' => $i->balanceSen(), 'allocated_sen' => (int) ($i->pivot->allocated_sen ?? 0), 'written_off_sen' => (int) ($i->pivot->written_off_sen ?? 0),
        ];
    }

    private static function date(string $date): string
    {
        return date('d/m/Y', strtotime($date));
    }
}
