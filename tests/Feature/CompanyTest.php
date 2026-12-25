<?php

namespace Tests\Feature;

use App\Jobs\RefreshSuggestionsJob;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\User;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CompanyTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function other(): Company
    {
        return Company::firstOrCreate(['name' => 'Butik Lain']);
    }

    /** Satu padanan dalam setiap syarikat, dengan nombor invois dan bayaran yang sama. */
    private function twoCompanies(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,500.00');
        $here = [$this->user, $this->company];
        Tenant::use($this->other()->id);
        $this->user = User::factory()->member()->create();
        $this->assertSame(1, $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00')->added);
        $this->assertSame(1, $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,500.00')->added);
        [$this->user] = $here;
        Tenant::use($this->company->id);
        $this->flushSession();
    }

    public function test_database_user_cannot_bypass_the_separation(): void
    {
        $this->assertFalse(DB::scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user'));
    }

    /** Jadual baru yang ada company_id tapi lupa polisinya akan gagal di sini. */
    public function test_every_company_table_is_protected(): void
    {
        $open = DB::select("
            SELECT c.relname FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'company_id' AND NOT a.attisdropped
            WHERE c.relkind = 'r' AND c.relnamespace = 'public'::regnamespace
              AND NOT (c.relrowsecurity AND c.relforcerowsecurity AND EXISTS (SELECT 1 FROM pg_policy p WHERE p.polrelid = c.oid))
            ORDER BY 1");
        // Dua ini dibaca untuk mengetahui syarikat mana, jadi kod sendiri yang menapisnya.
        $this->assertSame(['api_tokens', 'memberships'], array_column($open, 'relname'));
    }

    public function test_raw_sql_only_sees_the_current_company_and_nothing_without_one(): void
    {
        $this->twoCompanies();
        foreach (['invoices', 'bank_transactions', 'pairings', 'invoice_pairing', 'imports'] as $table) {
            $count = fn () => DB::scalar("SELECT count(*) FROM {$table}");
            $here = $count();
            $this->assertGreaterThan(0, $here);
            $this->assertSame($here, Tenant::run($this->other()->id, $count));
            $this->assertSame([$this->company->id], DB::table($table)->distinct()->pluck('company_id')->all());
            Tenant::use(null);
            $this->assertSame(0, $count(), $table);
            Tenant::use($this->company->id);
        }
    }

    public function test_writes_cannot_cross_companies(): void
    {
        $this->twoCompanies();
        $theirs = Tenant::run($this->other()->id, fn () => Invoice::sole());

        $this->assertSame(0, Invoice::whereKey($theirs->id)->update(['customer' => 'Dicuri']));
        $this->assertSame(0, DB::delete('DELETE FROM invoices WHERE id = ?', [$theirs->id]));
        $tries = [
            'pindah ke syarikat lain' => fn () => DB::update('UPDATE invoices SET company_id = ?', [$this->other()->id]),
            'cipta untuk syarikat lain' => fn () => PayerAlias::create(['company_id' => $this->other()->id, 'payer_key' => 'x', 'customer' => 'y']),
            // Kunci asing tak tertakluk pada RLS, jadi ini ditahan oleh kunci gabungan.
            'rujuk invois syarikat lain' => fn () => Pairing::sole()->invoices()->attach($theirs->id),
        ];
        foreach ($tries as $name => $try) {
            try {
                DB::transaction($try);
                $this->fail("Database membenarkan: {$name}");
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['42501', '23503'], $name);
            }
        }
        Tenant::use(null);
        $this->expectException(QueryException::class);
        AuditLog::create(['action' => 'x', 'summary' => 'tanpa syarikat']);
    }

    public function test_ids_from_another_company_do_nothing(): void
    {
        $this->twoCompanies();
        [$pairing, $txn, $invoice] = Tenant::run($this->other()->id, fn () => [Pairing::sole(), BankTransaction::sole(), Invoice::sole()]);
        $this->actingAs($this->user);

        foreach (['sahkan', 'tolak', 'batal', 'lulus', 'tarik-balik', 'tutup-baki'] as $do) {
            $this->from('/')->post("/padanan/{$pairing->id}/{$do}")->assertSessionHas('problem');
        }
        $this->post("/bayaran/{$txn->id}/asingkan", ['sebab' => 'lain'])->assertNotFound();
        $this->post("/bayaran/{$txn->id}/padan", ['invoices' => [$invoice->id]])->assertNotFound();
        $mine = BankTransaction::sole();
        $this->from('/')->post("/bayaran/{$mine->id}/padan", ['invoices' => [$invoice->id]])->assertSessionHasErrors();
        $this->assertSame(['suggested', 0], Tenant::run($this->other()->id, fn () => [Pairing::sole()->status, Invoice::sole()->paid_sen]));
    }

    public function test_every_page_shows_one_company_only(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,500.00');
        $spy = User::factory()->member(Role::Admin, $this->other())->create();
        foreach (['/', '/semakan?tab=hijau', '/kelulusan', '/muat-naik', '/kamus-nama', '/sejarah', '/pengguna', '/sambungan', '/syarikat', '/invois-terbuka?sen=50000'] as $path) {
            $page = $this->actingAs($spy)->get($path)->assertOk()->getContent();
            foreach (['KEDAI MAJU', 'Kedai Maju', 'INV-1001', 'Kedai Ujian', $this->user->email] as $secret) {
                $this->assertStringNotContainsString($secret, $page, $path);
            }
        }
    }

    public function test_switching_company_and_its_role(): void
    {
        $this->twoCompanies();
        $this->user->memberships()->create(['company_id' => $this->other()->id, 'role' => Role::Admin]);
        $this->actingAs($this->user)->get('/pengguna')->assertRedirect('/');
        $this->post("/syarikat/{$this->other()->id}/pilih")->assertRedirect('/');
        $this->get('/pengguna')->assertOk()->assertInertia(fn ($p) => $p->where('company.name', 'Butik Lain')->where('user.role', 'Admin')->has('users', 2));

        $stranger = Company::create(['name' => 'Bukan Aku']);
        $this->post("/syarikat/{$stranger->id}/pilih")->assertNotFound();
        $this->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Butik Lain'));

        // Akses ditarik: permintaan seterusnya kembali ke syarikat yang masih dibenarkan.
        $this->user->memberships()->where('company_id', $this->other()->id)->update(['active' => false]);
        $this->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Kedai Ujian'));
    }

    public function test_an_old_tab_cannot_save_into_the_new_company(): void
    {
        $this->user->memberships()->create(['company_id' => $this->other()->id, 'role' => Role::Staff]);
        $this->actingAs($this->user)->post("/syarikat/{$this->other()->id}/pilih");

        $old = ['X-Company' => (string) $this->company->id, 'X-Inertia' => 'true'];
        $this->from('/muat-naik')->post('/muat-naik', ['kind' => 'invoice'], $old)->assertRedirect('/muat-naik')->assertSessionHas('problem')->assertSessionHasNoErrors();
        $this->get('/muat-naik', $old)->assertStatus(409)->assertHeader('X-Inertia-Location')->assertSessionHas('problem');
        $this->assertSame(0, Import::count());
    }

    public function test_new_company_starts_empty_with_its_creator_as_admin(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->post('/syarikat/baru', ['name' => 'Baru'])->assertForbidden();
        $this->user->membership->update(['role' => Role::Admin]);
        $this->post('/syarikat/baru', ['name' => 'Baru'])->assertRedirect('/muat-naik');
        $this->get('/pengguna')->assertInertia(fn ($p) => $p->where('company.name', 'Baru')->has('users', 1)->where('limit_sen', 1_000_000));
        $this->assertSame(0, Invoice::count());
    }

    public function test_admin_cannot_take_over_someone_shared_with_another_company(): void
    {
        $shared = User::factory()->member(Role::Admin, $this->other())->create(['email' => 'kongsi@contoh.test', 'name' => 'Nama Asal']);
        $outsider = User::factory()->member(Role::Staff, $this->other())->create();
        $before = $shared->password;
        $admin = User::factory()->member(Role::Admin)->create();
        $this->actingAs($admin)->post('/pengguna', ['name' => 'Nama Lain', 'email' => 'kongsi@contoh.test', 'role' => 'staff', 'password' => 'sementara-123'])->assertSessionHas('notice');
        $this->from('/')->post('/pengguna', ['name' => 'x', 'email' => 'kongsi@contoh.test', 'role' => 'staff', 'password' => 'sementara-123'])->assertSessionHasErrors('email');
        $this->from('/')->post("/pengguna/{$shared->id}/kata-laluan", ['password' => 'ambil-alih-123'])->assertSessionHas('problem');
        $this->post("/pengguna/{$outsider->id}/kata-laluan", ['password' => 'ambil-alih-123'])->assertNotFound();
        $this->post("/pengguna/{$outsider->id}", ['role' => 'admin', 'active' => true])->assertNotFound();
        $this->assertSame([$before, 'Nama Asal', false], [$shared->refresh()->password, $shared->name, $shared->must_change_password]);

        // Dinyahaktifkan di sini tak menjejaskan tempat kerja yang lain.
        $this->post("/pengguna/{$shared->id}", ['role' => 'staff', 'active' => false])->assertSessionHas('notice');
        $this->actingAs($shared)->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Butik Lain'));
        $this->assertTrue(Hash::check('password', $before));
    }

    public function test_queued_work_runs_in_the_company_that_sent_it(): void
    {
        config(['queue.default' => 'database']);
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        Tenant::run($this->other()->id, function () {
            RefreshSuggestionsJob::dispatch();
        });
        $this->assertSame([$this->company->id, $this->other()->id], DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn ($p) => json_decode($p)->company_id)->all());

        Tenant::use(null); // worker bermula tanpa syarikat
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count() + DB::table('failed_jobs')->count());
        Tenant::use($this->company->id);
        $this->assertSame(['done', 1], [Import::sole()->status, Invoice::count()]);
        $this->assertSame(0, Tenant::run($this->other()->id, fn () => Invoice::count()));
    }
}
