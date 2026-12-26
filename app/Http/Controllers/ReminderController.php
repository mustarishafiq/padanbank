<?php

namespace App\Http\Controllers;

use App\Actions\Reminders;
use App\Models\Company;
use App\Models\Invoice;
use App\Support\Overdue;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReminderController extends Controller
{
    /** Longest pause. Longer than this is a debt to settle in another way. */
    private const MAX_PAUSE_DAYS = 180;

    public function __construct(private readonly Reminders $reminders) {}

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), Overdue::TABS, true) ? $request->query('tab') : 'now';
        $q = mb_substr(trim((string) $request->string('q')), 0, 100);
        $overdue = new Overdue;
        $company = Company::current();

        return Inertia::render('Reminders', [
            'tab' => $tab,
            'q' => $q,
            'as_of' => $overdue->asOf,
            'old_days' => $overdue->asOf ? max(0, (int) Carbon::parse($overdue->asOf)->diffInDays(today())) : null,
            'terms' => $company->payment_terms_days,
            'gap' => $company->reminder_gap_days,
            'max_pause' => self::MAX_PAUSE_DAYS,
            'bands' => fn () => $overdue->summary(),
            'counts' => fn () => array_replace(array_fill_keys(Overdue::TABS, 0), $overdue->asOf === null ? [] : $overdue->customers()->groupBy('tab')->selectRaw('tab, count(*) AS n')->pluck('n', 'tab')->all()),
            'rows' => function () use ($overdue, $tab, $q) {
                $page = $overdue->customers()->where('tab', $tab)
                    ->when($q !== '', fn ($c) => $c->where('customer', 'ilike', '%'.addcslashes($q, '%_\\').'%'))
                    ->when($tab === 'waiting', fn ($c) => $c->orderBy('rest_until'))
                    ->orderByDesc('days')->orderByDesc('sen')->orderBy('customer')->paginate(20)->withQueryString();

                return $page->setCollection(collect($overdue->details($page->getCollection())));
            },
        ]);
    }

    public function sent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tone' => 'required|integer|between:1,3', 'channel' => ['required', Rule::in(array_keys(Reminders::CHANNELS))],
            'message' => 'required|string|max:8000', 'sen' => 'required|integer|min:1|max:9000000000000000',
        ]);
        $customer = $this->customer($request);
        $this->reminders->sent($customer, (int) $data['tone'], $data['channel'], $data['message'], (int) $data['sen'], $request->user());
        $days = Company::current()->reminder_gap_days;

        return back()->with('notice', "Recorded. {$customer} comes back to this list in ".$days.($days === 1 ? ' day' : ' days').' if still unpaid.');
    }

    public function pause(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'until' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.today()->addDays(self::MAX_PAUSE_DAYS)->toDateString()], 'note' => 'nullable|string|max:200',
        ], ['until.*' => 'Choose a date from tomorrow up to '.self::MAX_PAUSE_DAYS.' days from now.']);
        $this->reminders->pause($this->customer($request), Carbon::parse($data['until']), $data['note'] ?? null, $request->user());

        return back()->with('notice', 'Paused until '.Carbon::parse($data['until'])->format('j M Y').'.');
    }

    public function resume(Request $request): RedirectResponse
    {
        $this->reminders->resume($this->customer($request), $request->user());

        return back()->with('notice', 'The pause has ended.');
    }

    public function contact(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => 'nullable|string|max:30', 'email' => 'nullable|email:rfc|max:255'], ['email.*' => 'Enter an email address such as name@example.com.']);
        $phone = isset($data['phone']) ? Phone::parse($data['phone']) : null;
        if (isset($data['phone']) && $phone === null) {
            throw ValidationException::withMessages(['phone' => 'Enter a number such as 012-345 6789, or with a country code such as +65 9123 4567.']);
        }
        $this->reminders->contact($this->customer($request), $phone, $data['email'] ?? null, $request->user());

        return back()->with('notice', 'Contact details saved.');
    }

    private function customer(Request $request): string
    {
        $customer = $request->validate(['customer' => 'required|string|max:255'])['customer'];

        return Invoice::where('customer', $customer)->exists() ? $customer : throw ValidationException::withMessages(['customer' => 'This customer has no invoices here.']);
    }
}
