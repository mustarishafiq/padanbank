<?php

namespace App\Http\Controllers;

use App\Export\ReconciliationWorkbook;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\SplitAlert;
use App\Models\User;
use App\Support\PaymentFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewController extends Controller
{
    private const WITH = ['pairing.invoices', 'pairing.decider:id,name', 'pairing.requester:id,name', 'returned.decider:id,name', 'setAsideBy:id,name', 'splitAlerts'];

    private const TABS = ['review', 'certain', 'unmatched', 'confirmed', 'aside'];

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'review';

        $filter = PaymentFilter::from($request);
        $company = Company::current();
        $sort = $request->query('sort') === 'amount' ? 'amount' : 'date';

        return Inertia::render('Review', [
            'tab' => $tab,
            'filter' => ['q' => $filter->search, 'month' => $filter->month ?? '', 'sort' => $sort],
            'months' => fn () => BankTransaction::selectRaw("DISTINCT to_char(date, 'YYYY-MM') AS month")->orderBy('month')->pluck('month'),
            'reasons' => fn () => $company->set_aside_reasons,
            'waiting' => fn () => Pairing::where('status', 'pending')->count(),
            'large' => fn () => $filter->apply(self::tab('certain'))->where('amount_sen', '>=', $company->approval_limit_sen)->count(),
            'splits' => fn () => SplitAlert::waiting()->count(),
            'in_split' => fn () => $filter->apply(self::tab('certain'))->whereHas('splitAlerts', fn ($a) => $company->split_needs_approval ? $a->holding($request->user()) : $a->waiting())->count(),
            'approval_limit' => fn () => $company->approval_limit_sen,
            'split_rule' => fn () => $company->split_needs_approval,
            'model_rate' => AccuracyController::rate(),
            'write_off_limit' => fn () => $company->write_off_limit_sen,
            'counts' => fn () => collect(self::TABS)->mapWithKeys(fn ($t) => [$t => [
                'count' => $filter->apply(self::tab($t))->count(),
                'sen' => (int) $filter->apply(self::tab($t))->sum('amount_sen'),
            ]]),
            'working' => fn () => Import::whereIn('status', ['queued', 'reading', 'matching'])->exists(),
            'rows' => fn () => $filter->apply(self::tab($tab))
                ->with(self::WITH)
                ->when($sort === 'amount', fn ($q) => $q->orderByDesc('amount_sen'))
                ->orderBy('date')->orderBy('id')
                ->paginate(40)->withQueryString()
                ->through(fn (BankTransaction $t) => self::row($t, $request->user(), $company)),
        ]);
    }

    /** Large payments waiting for a second person, with the longest wait on top, and possible split payments. */
    public function approvals(Request $request): Response
    {
        $company = Company::current();
        $waiting = fn () => BankTransaction::whereHas('pairing', fn ($p) => $p->where('status', 'pending'));

        return Inertia::render('Approvals', [
            'total' => fn () => ['count' => $waiting()->count(), 'sen' => (int) $waiting()->sum('amount_sen')],
            'split_count' => fn () => SplitAlert::waiting()->count(),
            'splits' => fn () => SplitAlert::waiting()->with(array_map(fn ($w) => "payments.{$w}", self::WITH))
                ->orderByDesc('total_sen')->orderBy('id')->limit(20)->get()->map(fn (SplitAlert $a) => self::split($a, $request->user(), $company)),
            'approval_limit' => fn () => $company->approval_limit_sen,
            'split_rule' => fn () => $company->split_needs_approval,
            'model_rate' => AccuracyController::rate(),
            'write_off_limit' => fn () => $company->write_off_limit_sen,
            'rows' => fn () => $waiting()->with(self::WITH)
                ->orderBy(Pairing::select('requested_at')->whereColumn('bank_transaction_id', 'bank_transactions.id')->where('status', 'pending')->limit(1))
                ->orderBy('id')->paginate(40)->through(fn ($t) => self::row($t, $request->user(), $company)),
        ]);
    }

    public function openInvoices(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:100', 'sen' => 'required|integer|min:1']);
        $like = '%'.addcslashes($data['q'] ?? '', '%_\\').'%';

        return response()->json(Invoice::available()
            ->where(fn ($q) => $q->where('number', 'ilike', $like)->orWhere('customer', 'ilike', $like))
            // The balance closest to the payment comes first.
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
            ->through(fn ($l) => [...$l->only('id', 'action', 'summary'), 'by' => $l->user?->name ?? 'Other system', 'day' => $l->created_at->format('d/m/Y'), 'time' => $l->created_at->format('H:i')])]);
    }

    public function export(): BinaryFileResponse
    {
        return response()->download(ReconciliationWorkbook::write(), 'padanbank-'.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
    }

    public static function tab(string $tab): Builder
    {
        return match ($tab) {
            'confirmed' => BankTransaction::whereHas('pairing', fn ($p) => $p->where('status', 'confirmed')),
            'aside' => BankTransaction::whereNotNull('set_aside_at'),
            'unmatched' => BankTransaction::whereNull('set_aside_at')->whereDoesntHave('pairing'),
            default => BankTransaction::whereHas('pairing', fn ($p) => $p->where(['status' => 'suggested', 'band' => $tab])),
        };
    }

    private static function split(SplitAlert $a, User $viewer, Company $company): array
    {
        $ids = $a->payments->pluck('id');
        $earlier = SplitAlert::whereNotNull('checked_at')->whereHas('payments', fn ($p) => $p->whereIn('bank_transactions.id', $ids))
            ->with('checker:id,name')->withCount(['payments' => fn ($p) => $p->whereIn('bank_transactions.id', $ids)])->latest('checked_at')->first();
        $mine = $a->payments->contains(fn (BankTransaction $t) => $t->set_aside_by === $viewer->id
            || ($t->pairing && in_array($viewer->id, [$t->pairing->decided_by, $t->pairing->requested_by], true)));

        return [
            ...$a->only('id', 'payer', 'total_sen', 'limit_sen'), 'days' => self::days($a), 'why' => $a->why(),
            'payments' => $a->payments->map(fn (BankTransaction $t) => self::row($t, $viewer, $company)),
            'earlier' => $earlier ? ['count' => $earlier->payments_count, 'by' => $earlier->checker->name, 'at' => $earlier->checked_at->format('d/m/Y'), 'note' => $earlier->note] : null,
            'can_check' => $viewer->role->canApprove() && ! $mine, 'mine' => $mine,
        ];
    }

    private static function days(SplitAlert $a): int
    {
        return (int) ((strtotime($a->last_date) - strtotime($a->first_date)) / 86400) + 1;
    }

    private static function row(BankTransaction $t, User $viewer, Company $company): array
    {
        return [
            ...$t->only('id', 'description', 'reference', 'amount_sen'),
            'date' => self::date($t->date),
            'aside' => $t->set_aside_at ? [
                'reason' => $t->set_aside_reason, 'note' => $t->set_aside_note,
                'by' => $t->setAsideBy->name.', '.$t->set_aside_at->format('d/m/Y H:i'),
            ] : null,
            'pairing' => $t->pairing ? [
                ...$t->pairing->only('id', 'band', 'score', 'reasons', 'difference_sen', 'status', 'by_model'),
                'decided' => $t->pairing->status === 'confirmed' ? $t->pairing->decider->name.', '.$t->pairing->decided_at->format('d/m/Y H:i') : null,
                'close_balance' => $t->pairing->close_balance,
                'request' => $t->pairing->requested_by ? [
                    'by' => $t->pairing->requester->name, 'at' => $t->pairing->requested_at->format('d/m/Y H:i'),
                    'mine' => $t->pairing->requested_by === $viewer->id,
                ] : null,
                'invoices' => $t->pairing->invoices->map(self::invoice(...)),
            ] : null,
            'needs_second' => $t->needsSecond($viewer, $company),
            'split' => ! ($t->pairing?->status === 'confirmed' && $t->pairing->requested_by) && ($a = $t->splitAlerts->firstWhere('checked_at', null)) ? ['sen' => $a->total_sen, 'days' => self::days($a)] : null,
            'returned' => $t->returned ? ['note' => $t->returned->return_note, 'by' => $t->returned->decider->name] : null,
        ];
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
