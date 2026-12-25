<?php

namespace Tests\Feature;

use App\Actions\Ledger;
use App\Actions\LedgerConflict;
use App\Demo\DemoDataset;
use App\Export\ReconciliationWorkbook;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class PadanBankTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    public function test_guest_is_sent_to_login(): void
    {
        foreach (['/', '/review', '/export', '/open-invoices?sen=1', '/history'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
        $this->post('/matches/1/confirm')->assertRedirect('/login');
    }

    public function test_login(): void
    {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_same_files_twice_adds_nothing(): void
    {
        $data = new DemoDataset(7);
        $this->upload('invoice', $data->invoicesCsv());
        $first = $this->upload('bank', $data->bankCsv());
        $this->assertSame([count($data->transactions), 0, 2], [$first->added, $first->duplicates, $first->skipped]);

        $again = $this->upload('bank', $data->bankCsv());
        $this->assertSame([0, count($data->transactions)], [$again->added, $again->duplicates]);
        $this->assertSame(0, $this->upload('invoice', $data->invoicesCsv())->added);
        $this->assertSame([], Storage::allFiles());
    }

    public function test_identical_payments_in_one_file_are_both_kept(): void
    {
        $this->assertSame(2, $this->bank('01/10/2026,TUNAI,50.00', '01/10/2026,TUNAI,50.00')->added);
    }

    public function test_changed_invoice_is_reported_not_overwritten(): void
    {
        $this->invoices('INV-1001,Ali,01/10/2026,50.00');
        $import = $this->invoices('INV-1001,Ali,01/10/2026,99.00');
        $this->assertSame([0, 0, 1], [$import->added, $import->duplicates, count($import->row_errors)]);
        $this->assertSame(5000, Invoice::oldest('id')->first()->amount_sen);
    }

    public function test_wrong_file_is_refused_at_once(): void
    {
        $file = UploadedFile::fake()->createWithContent('statement.xls', '<html><table></table></html>');
        $this->actingAs($this->user)->post('/upload', ['kind' => 'bank', 'file' => $file])->assertSessionHasErrors('file');
        $this->assertSame(0, Import::count());
    }

    public function test_confirm_pays_invoice_learns_name_and_lifts_the_next_payment(): void
    {
        $this->invoices('INV-1001,Kedai Maju Enterprise,01/10/2026,500.00', 'INV-1002,Kedai Maju Enterprise,01/10/2026,730.00');
        $this->bank('05/10/2026,IBG SITI ROSNAH INV1001,500.00', '09/10/2026,IBG SITI ROSNAH,730.00');
        // The second payment has no name clue, so only the model dares to suggest.
        $this->assertSame([[false, 'certain'], [true, 'review']], Pairing::orderBy('bank_transaction_id')->get()->map(fn ($p) => [$p->by_model, $p->band])->all());

        $this->post('/matches/'.Pairing::where('by_model', false)->sole()->id.'/confirm')->assertSessionHas('notice');

        $this->assertSame(0, Invoice::firstWhere('number', 'INV-1001')->balanceSen());
        $next = Pairing::where('status', 'suggested')->sole();
        $this->assertSame([false, 'certain'], [$next->by_model, $next->band]);
        $this->assertStringContainsString('INV-1001', AuditLog::sole()->summary);
    }

    public function test_undo_restores_everything(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG SITI INV1001,500.00');
        $id = Pairing::oldest('id')->first()->id;
        $this->post("/matches/{$id}/confirm");
        $this->post("/matches/{$id}/undo")->assertSessionHas('notice');

        $this->assertSame(0, Invoice::oldest('id')->first()->paid_sen);
        $this->assertSame(0, PayerAlias::count());
        $this->assertSame('suggested', Pairing::sole()->status);
        $this->assertSame(2, AuditLog::count());
    }

    public function test_rejected_suggestion_does_not_return(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $this->post('/matches/'.Pairing::oldest('id')->first()->id.'/reject');
        $this->assertSame(0, Pairing::where('status', 'suggested')->count());
    }

    public function test_partial_payments_settle_an_invoice(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG X,200.00', '06/10/2026,IBG Y,300.00');
        $invoice = Invoice::oldest('id')->first();
        foreach (BankTransaction::orderBy('id')->get() as $n => $t) {
            $this->post("/payments/{$t->id}/match", ['invoices' => [$invoice->id]])->assertSessionHas('notice');
            $this->assertSame([30000, 0][$n], $invoice->refresh()->balanceSen());
        }
    }

    public function test_second_person_gets_a_message_not_a_double_payment(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $stale = Pairing::oldest('id')->first();
        $this->post("/matches/{$stale->id}/confirm");

        $this->from('/')->post("/matches/{$stale->id}/confirm")->assertRedirect('/')->assertSessionHas('problem');
        $this->assertSame(50000, Invoice::oldest('id')->first()->paid_sen);
    }

    public function test_paid_invoice_cannot_be_used_again(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00', '06/10/2026,LAIN,500.00');
        $this->post('/matches/'.Pairing::oldest('id')->first()->id.'/confirm');
        $other = BankTransaction::firstWhere('description', 'LAIN');

        $this->expectException(LedgerConflict::class);
        try {
            app(Ledger::class)->pairManually($other, [Invoice::oldest('id')->first()->id], $this->user);
        } finally {
            $this->assertSame(1, Pairing::count());
        }
    }

    public function test_bulk_confirm_leaves_yellow_alone(): void
    {
        $data = new DemoDataset(7);
        $this->upload('invoice', $data->invoicesCsv());
        $this->upload('bank', $data->bankCsv());
        $yellow = Pairing::where('band', 'review')->pluck('bank_transaction_id');
        $this->post('/matches/confirm-all')->assertSessionHas('notice');
        $this->assertSame(0, Pairing::where('status', 'confirmed')->whereIn('bank_transaction_id', $yellow)->count());
        $this->assertGreaterThan(20, Pairing::where('status', 'confirmed')->count());
    }

    public function test_pages_render(): void
    {
        $data = new DemoDataset(7);
        $this->upload('invoice', $data->invoicesCsv());
        $this->upload('bank', $data->bankCsv());
        foreach (['/', '/?month=2026-09', '/?month=wrong', '/?month[]=x', '/review', '/review?tab=certain', '/review?tab=unmatched', '/review?tab=confirmed', '/review?tab[]=x', '/upload', '/names', '/history'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->getJson('/open-invoices?sen=5000&q=%25')->assertOk()->assertJsonCount(0);
        $this->get('/export')->assertOk();
    }

    public function test_open_suggestion_survives_another_decision(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00', 'INV-1002,Bakeri Seri,01/10/2026,700.00');
        $this->bank('05/10/2026,IBG INV1001,500.00', '05/10/2026,IBG INV1002,700.00');
        [$first, $second] = Pairing::orderBy('bank_transaction_id')->pluck('id')->all();
        $this->post("/matches/{$first}/confirm")->assertSessionHas('notice');
        // The second match was opened before the engine ran again.
        $this->post("/matches/{$second}/confirm")->assertSessionHas('notice');
        $this->assertSame(2, Pairing::where('status', 'confirmed')->count());
    }

    public function test_set_aside_payment_leaves_the_queue_and_can_return(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $txn = BankTransaction::oldest('id')->first();
        $this->post("/payments/{$txn->id}/set-aside", ['reason' => 'unknown'])->assertSessionHasErrors('reason');
        $this->post("/payments/{$txn->id}/set-aside", ['reason' => 'Transfer between own accounts', 'note' => 'From savings account'])->assertSessionHas('notice');

        $this->assertSame(0, Pairing::count());
        $this->get('/review?tab=aside')->assertInertia(fn ($p) => $p->where('counts.aside.count', 1)->where('counts.unmatched.count', 0)->where('rows.data.0.aside.note', 'From savings account'));
        $this->get('/')->assertInertia(fn ($p) => $p->where('aside.sen', 50000)->where('flow.unmatched.sen', 0));
        $this->from('/')->post("/payments/{$txn->id}/match", ['invoices' => [Invoice::oldest('id')->first()->id]])->assertSessionHas('problem');
        $this->from('/')->post("/payments/{$txn->id}/set-aside", ['reason' => 'Other'])->assertSessionHas('problem');

        $this->post("/payments/{$txn->id}/restore")->assertSessionHas('notice');
        $this->assertSame('certain', Pairing::sole()->band);
    }

    public function test_confirmed_payment_cannot_be_set_aside(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $this->post('/matches/'.Pairing::oldest('id')->first()->id.'/confirm');
        $this->from('/')->post('/payments/'.BankTransaction::oldest('id')->first()->id.'/set-aside', ['reason' => 'Other'])->assertSessionHas('problem');
        $this->assertNull(BankTransaction::oldest('id')->first()->set_aside_at);
    }

    public function test_small_shortfall_can_be_closed_and_undone(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,499.00');
        $id = Pairing::oldest('id')->first()->id;
        $this->post("/matches/{$id}/confirm", ['close_balance' => true])->assertSessionHas('notice');

        $invoice = Invoice::oldest('id')->first();
        $this->assertSame([49900, 100, 0], [$invoice->paid_sen, $invoice->written_off_sen, $invoice->balance_sen]);
        $this->get('/')->assertInertia(fn ($p) => $p->where('invoices.balance', 0)->where('invoices.open', 0)->where('collection.1.balance', 0));

        $this->post("/matches/{$id}/undo");
        $this->assertSame(50000, $invoice->refresh()->balance_sen);
        $this->assertSame(0, $invoice->written_off_sen);
    }

    public function test_balance_can_be_closed_after_confirming(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,498.00');
        $id = Pairing::oldest('id')->first()->id;
        $this->post("/matches/{$id}/confirm");
        $this->assertSame(200, Invoice::oldest('id')->first()->balance_sen);
        $this->post("/matches/{$id}/close-balance")->assertSessionHas('notice');
        $this->assertSame(0, Invoice::oldest('id')->first()->balance_sen);
        $this->from('/')->post("/matches/{$id}/close-balance")->assertSessionHas('problem');
        $this->assertSame(200, Invoice::oldest('id')->first()->written_off_sen);
    }

    public function test_real_debt_cannot_be_closed_and_nothing_is_half_saved(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,497.99');
        $this->from('/')->post('/matches/'.Pairing::oldest('id')->first()->id.'/confirm', ['close_balance' => true])->assertSessionHas('problem');
        $this->assertSame(0, Invoice::oldest('id')->first()->paid_sen);
        $this->assertSame('suggested', Pairing::sole()->status);
    }

    public function test_search_and_month_narrow_the_list_counts_and_bulk_confirm(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/09/2026,500.00', 'INV-1002,Kedai Lama,01/10/2026,1300.00');
        $this->bank('05/09/2026,IBG INV1001,500.00', '05/10/2026,IBG INV1002,1300.00');
        foreach (['q=lama' => 1, 'q=inv-1001' => 1, 'q=1%2C300' => 1, 'q=ibg' => 2, 'q=%25' => 0, 'month=2026-09' => 1, 'q[]=x' => 2, 'month=2026-99' => 2] as $query => $count) {
            $this->get("/review?tab=certain&{$query}")->assertInertia(fn ($p) => $p->where('counts.certain.count', $count)->has('rows.data', $count));
        }
        $this->get('/review?tab=certain&sort=amount')->assertInertia(fn ($p) => $p->where('rows.data.0.amount_sen', 130000));

        $this->post('/matches/confirm-all', ['q' => 'lama']);
        $this->assertSame([50000, 0], Invoice::orderBy('id')->pluck('balance_sen')->all());
    }

    public function test_dashboard_works_before_any_upload(): void
    {
        $this->actingAs($this->user)->get('/')->assertOk()->assertInertia(fn ($page) => $page->component('Dashboard')->where('months', [])->where('incoming.rows', []));
    }

    public function test_dashboard_numbers_add_up(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/09/2026,500.00', 'INV-1002,Kedai Lama,20/06/2026,80.00');
        $this->bank('05/09/2026,IBG INV1001,200.00', '20/09/2026,TIDAK DIKENALI,70.00', '02/10/2026,LAIN,30.00');
        $this->post('/payments/'.BankTransaction::oldest('id')->first()->id.'/match', ['invoices' => [Invoice::oldest('id')->first()->id]]);

        $this->get('/')->assertInertia(fn ($page) => $page
            ->where('flow.confirmed', ['count' => 1, 'sen' => 20000])
            ->where('flow.unmatched', ['count' => 2, 'sen' => 10000])
            ->has('incoming.rows', 5)->where('incoming.rows.1.confirmed', 0)
            ->where('collection.2', ['date' => '2026-09-05', 'billed' => 58000, 'paid' => 20000, 'balance' => 38000])
            ->where('aging.as_of', '2026-10-02')
            ->where('aging.buckets.1.sen', 30000)->where('aging.buckets.3.sen', 8000)
            ->where('debtors.0', ['customer' => 'Kedai Maju', 'sen' => 30000, 'count' => 1])
            ->where('invoices', ['billed' => 58000, 'paid' => 20000, 'balance' => 38000, 'open' => 2, 'days_to_pay' => 4]));

        $this->get('/?month=2026-09')->assertInertia(fn ($page) => $page
            ->where('flow.unmatched.sen', 7000)->where('invoices.billed', 50000));
    }

    public function test_bank_text_cannot_become_an_excel_formula(): void
    {
        $this->bank('05/10/2026,"=HYPERLINK(""http://evil.test"")",500.00');
        $path = ReconciliationWorkbook::write();
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet2.xml').$zip->getFromName('xl/sharedStrings.xml');
        unlink($path);
        $this->assertStringContainsString('HYPERLINK', $xml);
        $this->assertStringNotContainsString('<f>', $xml);
    }
}
