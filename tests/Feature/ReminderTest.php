<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\CustomerContact;
use App\Models\Invoice;
use App\Models\Reminder;
use App\Models\User;
use App\Support\Phone;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    /** The last bank day is 30 June 2026, so with 30 days to pay an invoice of 31 May is due that day and not yet late. */
    private function data(string $payments = "30/06/2026,INTEREST PAID,X9,0.55\n"): void
    {
        $this->upload('invoice', "invoice no,customer,date,amount\nR-1,Kedai Awan,31/05/2026,100.00\nR-2,Kedai Awan,30/05/2026,250.50\nR-3,Kedai Awan,01/03/2026,1000.00\nR-4,Syarikat Batu,10/05/2026,700.00\nR-5,Baru Sdn Bhd,20/06/2026,50.00\n");
        $this->upload('bank', "date,description,reference,credit\n{$payments}");
    }

    private function page(string $query = ''): array
    {
        return $this->actingAs($this->user)->get("/reminders{$query}")->assertOk()->viewData('page')['props'];
    }

    private function send(array $more = [])
    {
        return $this->actingAs($this->user)->from('/reminders')->post('/reminders', ['customer' => 'Kedai Awan', 'tone' => 1, 'channel' => 'whatsapp', 'message' => 'Please pay', 'sen' => 125050, ...$more]);
    }

    public function test_only_invoices_past_their_due_date_are_listed_with_true_words(): void
    {
        $this->data();
        $props = $this->page();
        $this->assertSame(['now' => 2, 'waiting' => 0, 'check' => 0], $props['counts']);
        $this->assertSame([95050, 0, 0, 100000], array_column($props['bands'], 'sen'));
        [$awan, $batu] = $props['rows']['data'];
        $this->assertSame(['Kedai Awan', 125050, 91, ['R-3', 'R-2'], 1], [$awan['customer'], $awan['sen'], $awan['days'], array_column($awan['invoices'], 'number'), $awan['tone']]);
        $this->assertSame(['Syarikat Batu', 21], [$batu['customer'], $batu['days']]);
        $this->assertStringContainsString("Hi Kedai Awan,\n", $awan['messages'][0]);
        $this->assertStringContainsString("R-3, due 31 Mar 2026: RM1,000.00\nR-2, due 29 Jun 2026: RM250.50\n\nTotal: RM1,250.50\n\nThis counts payments we received up to 30 Jun 2026.", $awan['messages'][0]);
        $this->assertStringNotContainsString('R-1', implode($awan['messages']));
        $this->assertDoesNotMatchRegularExpression('/\{\w+\}/', implode($awan['messages']));

        $this->company->update(['payment_terms_days' => 0]);
        $this->assertSame(3, $this->page()['counts']['now']);
        $this->assertCount(1, $this->page('?q=batu')['rows']['data']);
        $this->assertCount(0, $this->page('?q=%25')['rows']['data']);
    }

    public function test_an_invoice_with_a_waiting_payment_is_left_out(): void
    {
        $this->data("28/06/2026,IBG SYARIKAT BATU R-4,X1,700.00\n30/06/2026,IBG KEDAI AWAN R-2,X2,250.50\n");
        $props = $this->page();
        $this->assertSame(['now' => 1, 'waiting' => 0, 'check' => 1], $props['counts']);
        $this->assertSame([100000, ['sen' => 25050, 'count' => 1, 'in' => 'certain']], [$props['rows']['data'][0]['sen'], $props['rows']['data'][0]['maybe']]);
        $this->assertStringNotContainsString('R-2', implode($props['rows']['data'][0]['messages']));
        [$batu] = $this->page('?tab=check')['rows']['data'];
        $this->assertSame([0, []], [$batu['sen'], $batu['messages']]);

        // Confirmed: paid, so gone. Rejected: owed again.
        $this->post('/matches/'.BankTransaction::firstWhere('reference', 'X1')->pairing->id.'/confirm');
        $this->post('/matches/'.BankTransaction::firstWhere('reference', 'X2')->pairing->id.'/reject');
        $this->assertSame(['now' => 1, 'waiting' => 0, 'check' => 0], $this->page()['counts']);
        $this->assertSame(125050, $this->page()['rows']['data'][0]['sen']);
    }

    public function test_a_reminder_is_recorded_once_and_the_customer_rests(): void
    {
        $this->data();
        $this->send()->assertSessionHasNoErrors();
        $this->send();
        $this->assertSame([1, 1], [Reminder::count(), AuditLog::where('action', 'remind')->count()]);
        $this->assertSame('Reminded Kedai Awan about RM1,250.50 by WhatsApp (friendly)', AuditLog::firstWhere('action', 'remind')->summary);
        $this->assertEqualsCanonicalizing(['R-2', 'R-3'], Reminder::first()->invoices);
        $this->assertSame(['now' => 1, 'waiting' => 1, 'check' => 0], $this->page()['counts']);

        $this->travel(6)->days();
        $this->assertSame(1, $this->page()['counts']['waiting']);
        $this->travel(1)->days();
        [$awan] = $this->page()['rows']['data'];
        $this->assertSame(['Kedai Awan', 2], [$awan['customer'], $awan['tone']]);
        $this->send(['tone' => 2]);
        $this->travel(8)->days();
        $this->send(['tone' => 3]);
        $this->assertSame(3, $this->page('?tab=waiting')['rows']['data'][0]['tone']);

        // New debt after the old one is paid starts friendly again.
        Invoice::whereIn('number', ['R-2', 'R-3'])->get()->each(fn ($i) => $i->update(['paid_sen' => $i->amount_sen]));
        $this->company->update(['payment_terms_days' => 0]);
        $this->assertSame(1, $this->page('?tab=waiting')['rows']['data'][0]['tone']);
    }

    public function test_a_message_that_was_sent_is_recorded_even_if_the_debt_has_just_changed(): void
    {
        $this->data();
        Invoice::whereIn('number', ['R-2', 'R-3'])->get()->each(fn ($i) => $i->update(['paid_sen' => $i->amount_sen]));
        $this->send()->assertSessionHasNoErrors();
        $this->assertSame([[], 125050], [Reminder::first()->invoices, Reminder::first()->total_sen]);
    }

    public function test_a_pause_lasts_until_its_date_and_the_newest_date_counts(): void
    {
        $this->data();
        $pause = fn (int $days, ?string $note = null) => $this->actingAs($this->user)->from('/reminders')->post('/reminders/pause', ['customer' => 'Kedai Awan', 'until' => today()->addDays($days)->toDateString(), 'note' => $note]);
        $pause(20, 'Promised to pay')->assertSessionHasNoErrors();
        $pause(3)->assertSessionHasNoErrors();
        [$awan] = $this->page('?tab=waiting')['rows']['data'];
        $this->assertSame([today()->addDays(3)->toDateString(), null, 1], [$awan['pause']['until'], $awan['pause']['note'], $awan['tone']]);
        $this->travel(3)->days();
        $this->assertSame(2, $this->page()['counts']['now']);

        $pause(5);
        $this->post('/reminders/resume', ['customer' => 'Kedai Awan']);
        $this->post('/reminders/resume', ['customer' => 'Kedai Awan']);
        $this->assertSame([2, 4], [$this->page()['counts']['now'], AuditLog::where('action', 'pause')->count()]);
        foreach ([0, -1, 181] as $days) {
            $pause($days)->assertSessionHasErrors('until');
        }
    }

    public function test_contact_details_are_checked_and_kept(): void
    {
        $this->data();
        $save = fn (array $data) => $this->actingAs($this->user)->from('/reminders')->post('/reminders/contact', ['customer' => 'Kedai Awan', ...$data]);
        $save(['phone' => '012-345 6789', 'email' => 'akaun@example.com'])->assertSessionHasNoErrors();
        $save(['phone' => '012-345 6789', 'email' => 'akaun@example.com']);
        $this->assertSame(['60123456789', 'akaun@example.com'], array_values(CustomerContact::sole()->only('phone', 'email')));
        $this->assertSame(1, AuditLog::where('action', 'contact')->count());
        $this->assertStringNotContainsString('6789', AuditLog::firstWhere('action', 'contact')->summary);
        $save(['phone' => '12345'])->assertSessionHasErrors('phone');
        $save(['email' => 'not an email'])->assertSessionHasErrors('email');
        $save([])->assertSessionHasNoErrors();
        $this->assertNull(CustomerContact::sole()->phone);
    }

    public function test_phone_numbers(): void
    {
        foreach (['012-345 6789' => '60123456789', '011 2345 6789' => '601123456789', '+60 12 345 6789' => '60123456789', '03-1234 5678' => '60312345678', '60123456789' => '60123456789', '+65 9123 4567' => '6591234567', '0065 9123 4567' => '6591234567'] as $in => $out) {
            $this->assertSame($out, Phone::parse((string) $in), (string) $in);
        }
        foreach (['', '12', '0', '012-34', '9123 4567', 'abc', '012345678901234', '+60 012 345 6789', "0123456789\n<b>"] as $bad) {
            $this->assertNull(Phone::parse($bad), $bad);
        }
    }

    public function test_bad_requests_and_other_companies_are_refused(): void
    {
        $this->data();
        $this->send(['customer' => 'Nobody'])->assertSessionHasErrors('customer');
        $this->send(['tone' => 4])->assertSessionHasErrors('tone');
        $this->send(['channel' => 'sms'])->assertSessionHasErrors('channel');
        $this->send(['message' => ' '])->assertSessionHasErrors('message');
        $this->send();
        auth()->logout();
        $this->get('/reminders')->assertRedirect('/login');

        $this->user = User::factory()->member(Role::Admin)->create();
        $this->actingAs($this->user)->post('/companies/new', ['name' => 'Second'])->assertRedirect('/upload');
        $this->assertSame([null, 0], [$this->page()['as_of'], $this->page()['rows']['total']]);
        $this->send()->assertSessionHasErrors('customer');
        $this->assertSame(0, Reminder::count());
    }

    public function test_an_admin_changes_the_days_and_the_words(): void
    {
        $this->data();
        $admin = User::factory()->member(Role::Admin)->create();
        $old = $this->company->refresh()->reminder_messages;
        $save = fn (array $data) => $this->actingAs($admin)->from('/settings')->post('/settings', $data);
        $save(['payment_terms_days' => 14, 'reminder_gap_days' => 3])->assertSessionHasNoErrors();
        $save(['reminder_messages' => [$old[0], "Dear {customer}\r\n{total}, {company}", $old[2]]])->assertSessionHasNoErrors();
        $this->assertSame(['Changed the days between reminders from 7 to 3', 'Changed the payment terms from 30 to 14 days', 'Changed the reminder messages: Firm'], AuditLog::where('action', 'settings')->pluck('summary')->sort()->values()->all());
        $this->assertSame("Dear Kedai Awan\nRM1,350.50, {$this->company->name}", $this->page()['rows']['data'][0]['messages'][1]);

        foreach (['No amount', '{total} {nama}', ''] as $bad) {
            $save(['reminder_messages' => [$bad, $old[1], $old[2]]])->assertSessionHasErrors('reminder_messages.0');
        }
        $save(['reminder_messages' => [$old[0]]])->assertSessionHasErrors('reminder_messages');
        $save(['payment_terms_days' => 181])->assertSessionHasErrors('payment_terms_days');
        $save(['reminder_gap_days' => 0])->assertSessionHasErrors('reminder_gap_days');
    }
}
