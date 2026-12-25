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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class PadanBankTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->user = User::factory()->create();
    }

    private function upload(string $kind, string $csv): Import
    {
        $this->actingAs($this->user)->post('/muat-naik', ['kind' => $kind, 'file' => UploadedFile::fake()->createWithContent('fail.csv', $csv)])
            ->assertSessionHasNoErrors()->assertRedirect('/muat-naik');

        return Import::latest('id')->first();
    }

    private function invoices(string ...$rows): Import
    {
        return $this->upload('invoice', "No Invois,Pelanggan,Tarikh,Jumlah\n".implode("\n", $rows));
    }

    private function bank(string ...$rows): Import
    {
        return $this->upload('bank', "Tarikh,Keterangan,Kredit\n".implode("\n", $rows));
    }

    public function test_guest_is_sent_to_login(): void
    {
        foreach (['/', '/semakan', '/export', '/invois-terbuka?sen=1', '/sejarah'] as $path) {
            $this->get($path)->assertRedirect('/masuk');
        }
        $this->post('/padanan/1/sahkan')->assertRedirect('/masuk');
    }

    public function test_login(): void
    {
        $this->post('/masuk', ['email' => $this->user->email, 'password' => 'salah'])->assertSessionHasErrors('email');
        $this->post('/masuk', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect('/');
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
        $this->assertSame(5000, Invoice::first()->amount_sen);
    }

    public function test_wrong_file_fails_with_a_reason(): void
    {
        $import = $this->upload('bank', "apa,ini\n1,2\n");
        $this->assertSame('failed', $import->status);
        $this->assertStringContainsString('Lajur tak dijumpai', $import->failure);
    }

    public function test_confirm_pays_invoice_learns_name_and_lifts_the_next_payment(): void
    {
        $this->invoices('INV-1001,Kedai Maju Enterprise,01/10/2026,500.00', 'INV-1002,Kedai Maju Enterprise,01/10/2026,730.00');
        $this->bank('05/10/2026,IBG SITI ROSNAH INV1001,500.00', '09/10/2026,IBG SITI ROSNAH,730.00');
        $this->assertSame(1, Pairing::count());

        $this->post('/padanan/'.Pairing::first()->id.'/sahkan')->assertSessionHas('notice');

        $this->assertSame(0, Invoice::firstWhere('number', 'INV-1001')->balanceSen());
        $this->assertSame('hijau', Pairing::where('status', 'suggested')->sole()->band);
        $this->assertStringContainsString('INV-1001', AuditLog::sole()->summary);
    }

    public function test_undo_restores_everything(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG SITI INV1001,500.00');
        $id = Pairing::first()->id;
        $this->post("/padanan/{$id}/sahkan");
        $this->post("/padanan/{$id}/batal")->assertSessionHas('notice');

        $this->assertSame(0, Invoice::first()->paid_sen);
        $this->assertSame(0, PayerAlias::count());
        $this->assertSame('suggested', Pairing::sole()->status);
        $this->assertSame(2, AuditLog::count());
    }

    public function test_rejected_suggestion_does_not_return(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $this->post('/padanan/'.Pairing::first()->id.'/tolak');
        $this->assertSame(0, Pairing::where('status', 'suggested')->count());
    }

    public function test_partial_payments_settle_an_invoice(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG X,200.00', '06/10/2026,IBG Y,300.00');
        $invoice = Invoice::first();
        foreach (BankTransaction::orderBy('id')->get() as $n => $t) {
            $this->post("/bayaran/{$t->id}/padan", ['invoices' => [$invoice->id]])->assertSessionHas('notice');
            $this->assertSame([30000, 0][$n], $invoice->refresh()->balanceSen());
        }
    }

    public function test_second_person_gets_a_message_not_a_double_payment(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00');
        $stale = Pairing::first();
        $this->post("/padanan/{$stale->id}/sahkan");

        $this->from('/')->post("/padanan/{$stale->id}/sahkan")->assertRedirect('/')->assertSessionHas('problem');
        $this->assertSame(50000, Invoice::first()->paid_sen);
    }

    public function test_paid_invoice_cannot_be_used_again(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001,500.00', '06/10/2026,LAIN,500.00');
        $this->post('/padanan/'.Pairing::first()->id.'/sahkan');
        $other = BankTransaction::firstWhere('description', 'LAIN');

        $this->expectException(LedgerConflict::class);
        try {
            app(Ledger::class)->pairManually($other, [Invoice::first()->id], $this->user);
        } finally {
            $this->assertSame(1, Pairing::count());
        }
    }

    public function test_bulk_confirm_leaves_yellow_alone(): void
    {
        $data = new DemoDataset(7);
        $this->upload('invoice', $data->invoicesCsv());
        $this->upload('bank', $data->bankCsv());
        $yellow = Pairing::where('band', 'kuning')->pluck('bank_transaction_id');
        $this->post('/padanan/sahkan-hijau')->assertSessionHas('notice');
        $this->assertSame(0, Pairing::where('status', 'confirmed')->whereIn('bank_transaction_id', $yellow)->count());
        $this->assertGreaterThan(20, Pairing::where('status', 'confirmed')->count());
    }

    public function test_pages_render(): void
    {
        $data = new DemoDataset(7);
        $this->upload('invoice', $data->invoicesCsv());
        $this->upload('bank', $data->bankCsv());
        foreach (['/', '/?bulan=2026-09', '/?bulan=salah', '/?bulan[]=x', '/semakan', '/semakan?tab=hijau', '/semakan?tab=merah', '/semakan?tab=sah', '/semakan?tab[]=x', '/muat-naik', '/kamus-nama', '/sejarah'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->getJson('/invois-terbuka?sen=5000&q=%25')->assertOk()->assertJsonCount(0);
        $this->get('/export')->assertOk();
    }

    public function test_dashboard_works_before_any_upload(): void
    {
        $this->actingAs($this->user)->get('/')->assertOk()->assertInertia(fn ($page) => $page->component('Dashboard')->where('months', [])->where('incoming.rows', []));
    }

    public function test_dashboard_numbers_add_up(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/09/2026,500.00', 'INV-1002,Kedai Lama,20/06/2026,80.00');
        $this->bank('05/09/2026,IBG INV1001,200.00', '20/09/2026,TIDAK DIKENALI,70.00', '02/10/2026,LAIN,30.00');
        $this->post('/bayaran/'.BankTransaction::first()->id.'/padan', ['invoices' => [Invoice::first()->id]]);

        $this->get('/')->assertInertia(fn ($page) => $page
            ->where('flow.sah', ['count' => 1, 'sen' => 20000])
            ->where('flow.merah', ['count' => 2, 'sen' => 10000])
            ->has('incoming.rows', 5)->where('incoming.rows.1.sah', 0)
            ->where('collection.2', ['date' => '2026-09-05', 'billed' => 58000, 'paid' => 20000])
            ->where('aging.as_of', '2026-10-02')
            ->where('aging.buckets.1.sen', 30000)->where('aging.buckets.3.sen', 8000)
            ->where('debtors.0', ['customer' => 'Kedai Maju', 'sen' => 30000, 'count' => 1])
            ->where('invoices', ['billed' => 58000, 'paid' => 20000, 'open' => 2, 'days_to_pay' => 4]));

        $this->get('/?bulan=2026-09')->assertInertia(fn ($page) => $page
            ->where('flow.merah.sen', 7000)->where('invoices.billed', 50000));
    }

    public function test_bank_text_cannot_become_an_excel_formula(): void
    {
        $this->bank('05/10/2026,"=HYPERLINK(""http://jahat.test"")",500.00');
        $path = ReconciliationWorkbook::write();
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet2.xml').$zip->getFromName('xl/sharedStrings.xml');
        unlink($path);
        $this->assertStringContainsString('HYPERLINK', $xml);
        $this->assertStringNotContainsString('<f>', $xml);
    }
}
