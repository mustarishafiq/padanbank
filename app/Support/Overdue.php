<?php

namespace App\Support;

use App\Models\Company;
use App\Models\CustomerContact;
use App\Models\Reminder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who has invoices past their due date.
 *
 * Lateness is counted to the last date in the bank statements, not to today: after that date nobody knows who has paid.
 * An invoice that a waiting payment may settle is kept out of the reminder until someone has reviewed that payment.
 */
final class Overdue
{
    public const TABS = ['now', 'waiting', 'check'];

    public readonly ?string $asOf;

    private readonly Company $company;

    public function __construct()
    {
        $this->company = Company::current();
        $this->asOf = DB::scalar('SELECT max(date)::text FROM bank_transactions');
    }

    /** One row per overdue invoice, with "maybe" when a payment for it is waiting, and where that payment is. */
    private function invoices(): Builder
    {
        $held = DB::table('invoice_pairing as ip')->join('pairings as p', 'p.id', '=', 'ip.pairing_id')->whereIn('p.status', ['suggested', 'pending'])
            ->selectRaw("ip.invoice_id, min(CASE WHEN p.status = 'pending' THEN 'pending' ELSE p.band END) AS maybe_in")->groupBy('ip.invoice_id');

        return DB::table('invoices as i')->leftJoinSub($held, 'h', 'h.invoice_id', '=', 'i.id')->where('i.balance_sen', '>', 0)
            ->whereRaw('i.date + ?::int < ?::date', [$this->company->payment_terms_days, $this->asOf])
            ->selectRaw('i.id, i.number, i.customer, i.amount_sen, i.balance_sen, (i.date + ?::int) AS due, ?::date - (i.date + ?::int) AS days, h.maybe_in, h.maybe_in IS NOT NULL AS maybe',
                [$this->company->payment_terms_days, $this->asOf, $this->company->payment_terms_days]);
    }

    /** One row per customer, with the tab it belongs to. */
    public function customers(): Builder
    {
        $rest = DB::table('reminders')->selectRaw("customer, max(CASE WHEN kind = 'pause' THEN until ELSE (created_at + ? * interval '1 day')::date END) AS rest_until", [$this->company->reminder_gap_days])->groupBy('customer');
        $sums = DB::query()->fromSub($this->invoices(), 'o')->groupBy('customer')->selectRaw('customer,
            COALESCE(sum(balance_sen) FILTER (WHERE NOT maybe), 0)::bigint AS sen, count(*) FILTER (WHERE NOT maybe) AS count,
            COALESCE(sum(balance_sen) FILTER (WHERE maybe), 0)::bigint AS maybe_sen, count(*) FILTER (WHERE maybe) AS maybe_count, max(days) AS days');

        return DB::query()->fromSub(
            DB::query()->fromSub($sums, 's')->leftJoinSub($rest, 'r', 'r.customer', '=', 's.customer')
                ->selectRaw("s.*, r.rest_until, CASE WHEN s.sen = 0 THEN 'check' WHEN r.rest_until > ?::date THEN 'waiting' ELSE 'now' END AS tab", [today()->toDateString()]),
            'c');
    }

    /** Overdue money by how late it is, for the picture at the top. Customers in the "check" tab count under maybe. */
    public function summary(): array
    {
        $bands = $this->asOf === null ? [] : DB::query()->fromSub($this->invoices(), 'o')->groupBy('band')
            ->selectRaw('CASE WHEN days <= 30 THEN 0 WHEN days <= 60 THEN 1 WHEN days <= 90 THEN 2 ELSE 3 END AS band, sum(balance_sen)::bigint AS sen, count(*) AS count, COALESCE(sum(balance_sen) FILTER (WHERE maybe), 0)::bigint AS maybe_sen')
            ->get()->keyBy('band')->all();

        return array_map(fn (string $label, int $b) => ['label' => $label, 'sen' => $bands[$b]->sen ?? 0, 'count' => $bands[$b]->count ?? 0, 'maybe_sen' => $bands[$b]->maybe_sen ?? 0],
            ['1-30 days', '31-60 days', '61-90 days', 'Over 90 days'], range(0, 3));
    }

    /**
     * Everything needed to write to these customers.
     *
     * @param  Collection<int, object>  $customers  rows from customers()
     */
    public function details(Collection $customers): array
    {
        $names = $customers->pluck('customer')->all();
        $invoices = DB::query()->fromSub($this->invoices(), 'o')->whereIn('customer', $names)->orderBy('due')->orderBy('number')->get()->groupBy('customer');
        $past = Reminder::with('user:id,name')->whereIn('customer', $names)->latest('id')->get()->groupBy('customer');
        $contacts = CustomerContact::whereIn('customer', $names)->get()->keyBy('customer');

        return $customers->map(function ($c) use ($invoices, $past, $contacts) {
            $all = $invoices[$c->customer] ?? collect();
            $list = $all->where('maybe', false)->values();
            $before = $past[$c->customer] ?? collect();
            $told = $before->filter(fn (Reminder $r) => $r->kind === 'sent' && array_intersect($r->invoices, $list->pluck('number')->all()) !== [])->count();
            $pause = $before->first(fn (Reminder $r) => $r->kind === 'pause' && $r->until->gt(today()));

            return [
                'customer' => $c->customer, 'tab' => $c->tab, 'sen' => $c->sen, 'days' => $c->days,
                'invoices' => $all->take(60)->map(fn ($i) => ['number' => $i->number, 'due' => $i->due, 'days' => $i->days, 'sen' => $i->balance_sen, 'maybe' => $i->maybe])->values(),
                'count' => $c->count, 'maybe' => ['sen' => $c->maybe_sen, 'count' => $c->maybe_count, 'in' => $all->firstWhere('maybe', true)?->maybe_in],
                'phone' => $contacts[$c->customer]->phone ?? null, 'email' => $contacts[$c->customer]->email ?? null,
                'tone' => min(3, $told + 1),
                'messages' => $list->isEmpty() ? [] : array_map(fn ($text) => $this->fill($text, $c->customer, $list), $this->company->reminder_messages),
                'pause' => $pause ? ['id' => $pause->id, 'until' => $pause->until->toDateString(), 'note' => $pause->note, 'by' => $pause->user->name] : null,
                'rest_until' => $c->tab === 'waiting' ? $c->rest_until : null,
                'past' => $before->where('kind', 'sent')->take(5)->map(fn (Reminder $r) => ['id' => $r->id, 'tone' => Reminder::TONES[$r->tone], 'channel' => $r->channel, 'sen' => $r->total_sen, 'by' => $r->user->name, 'at' => $r->created_at->format('j M Y')])->values(),
            ];
        })->all();
    }

    /** @return list<string> the invoices a reminder to this customer asks for */
    public function numbers(string $customer): array
    {
        return $this->asOf === null ? [] : DB::query()->fromSub($this->invoices(), 'o')->where('customer', $customer)->whereRaw('NOT maybe')->orderBy('id')->pluck('number')->all();
    }

    private function fill(string $text, string $customer, Collection $list): string
    {
        $date = fn (string $iso) => date('j M Y', strtotime($iso));
        // A link to WhatsApp or email can only carry a short text, so a long list is cut.
        $lines = $list->take(12)->map(fn ($i) => "{$i->number}, due {$date($i->due)}: ".Money::format($i->balance_sen).($i->balance_sen < $i->amount_sen ? ' left of '.Money::format($i->amount_sen) : ''));
        if ($list->count() > 12) {
            $lines->push('and '.($list->count() - 12).' more');
        }

        return strtr($text, [
            '{customer}' => $customer, '{company}' => $this->company->name, '{invoices}' => $lines->implode("\n"),
            '{total}' => Money::format((int) $list->sum('balance_sen')), '{date}' => $date($this->asOf),
        ]);
    }
}
