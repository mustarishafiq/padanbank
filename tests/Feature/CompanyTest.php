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
        return Company::firstOrCreate(['name' => 'Other Shop']);
    }

    /** One match in each company, with the same invoice number and payment. */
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

    /** A new table with a company_id but no policy fails here. */
    public function test_every_company_table_is_protected(): void
    {
        $open = DB::select("
            SELECT c.relname FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'company_id' AND NOT a.attisdropped
            WHERE c.relkind = 'r' AND c.relnamespace = 'public'::regnamespace
              AND NOT (c.relrowsecurity AND c.relforcerowsecurity AND EXISTS (SELECT 1 FROM pg_policy p WHERE p.polrelid = c.oid))
            ORDER BY 1");
        // These two are read to find out which company to use, so the code filters them itself.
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

        $this->assertSame(0, Invoice::whereKey($theirs->id)->update(['customer' => 'Stolen']));
        $this->assertSame(0, DB::delete('DELETE FROM invoices WHERE id = ?', [$theirs->id]));
        $tries = [
            'move to another company' => fn () => DB::update('UPDATE invoices SET company_id = ?', [$this->other()->id]),
            'create for another company' => fn () => PayerAlias::create(['company_id' => $this->other()->id, 'payer_key' => 'x', 'customer' => 'y']),
            // Foreign keys are not subject to RLS, so the composite key is what stops this.
            'point to another company\'s invoice' => fn () => Pairing::sole()->invoices()->attach($theirs->id),
        ];
        foreach ($tries as $name => $try) {
            try {
                DB::transaction($try);
                $this->fail("The database allowed: {$name}");
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['42501', '23503'], $name);
            }
        }
        Tenant::use(null);
        $this->expectException(QueryException::class);
        AuditLog::create(['action' => 'x', 'summary' => 'no company']);
    }

    public function test_ids_from_another_company_do_nothing(): void
    {
        $this->twoCompanies();
        [$pairing, $txn, $invoice] = Tenant::run($this->other()->id, fn () => [Pairing::sole(), BankTransaction::sole(), Invoice::sole()]);
        $this->actingAs($this->user);

        foreach (['confirm', 'reject', 'undo', 'approve', 'withdraw', 'close-balance'] as $do) {
            $this->from('/')->post("/matches/{$pairing->id}/{$do}")->assertSessionHas('problem');
        }
        $this->post("/payments/{$txn->id}/set-aside", ['reason' => 'Other'])->assertNotFound();
        $this->post("/payments/{$txn->id}/match", ['invoices' => [$invoice->id]])->assertNotFound();
        $mine = BankTransaction::sole();
        $this->from('/')->post("/payments/{$mine->id}/match", ['invoices' => [$invoice->id]])->assertSessionHasErrors();
        $this->assertSame(['suggested', 0], Tenant::run($this->other()->id, fn () => [Pairing::sole()->status, Invoice::sole()->paid_sen]));
    }

    public function test_every_page_shows_one_company_only(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,500.00');
        $spy = User::factory()->member(Role::Admin, $this->other())->create();
        foreach (['/', '/review?tab=certain', '/approvals', '/upload', '/names', '/reminders', '/history', '/people', '/integrations', '/companies', '/open-invoices?sen=50000'] as $path) {
            $page = $this->actingAs($spy)->get($path)->assertOk()->getContent();
            foreach (['KEDAI MAJU', 'Kedai Maju', 'INV-1001', 'Test Shop', $this->user->email] as $secret) {
                $this->assertStringNotContainsString($secret, $page, $path);
            }
        }
    }

    public function test_switching_company_and_its_role(): void
    {
        $this->twoCompanies();
        $this->user->memberships()->create(['company_id' => $this->other()->id, 'role' => Role::Admin]);
        $this->actingAs($this->user)->get('/people')->assertRedirect('/');
        $this->post("/companies/{$this->other()->id}/choose")->assertRedirect('/');
        $this->get('/people')->assertOk()->assertInertia(fn ($p) => $p->where('company.name', 'Other Shop')->where('user.role', 'Admin')->has('users', 2));

        $stranger = Company::create(['name' => 'Not Mine']);
        $this->post("/companies/{$stranger->id}/choose")->assertNotFound();
        $this->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Other Shop'));

        // Access withdrawn: the next request falls back to a company that is still allowed.
        $this->user->memberships()->where('company_id', $this->other()->id)->update(['active' => false]);
        $this->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Test Shop'));
    }

    public function test_an_old_tab_cannot_save_into_the_new_company(): void
    {
        $this->user->memberships()->create(['company_id' => $this->other()->id, 'role' => Role::Staff]);
        $this->actingAs($this->user)->post("/companies/{$this->other()->id}/choose");

        $old = ['X-Company' => (string) $this->company->id, 'X-Inertia' => 'true'];
        $this->from('/upload')->post('/upload', ['kind' => 'invoice'], $old)->assertRedirect('/upload')->assertSessionHas('problem')->assertSessionHasNoErrors();
        $this->get('/upload', $old)->assertStatus(409)->assertHeader('X-Inertia-Location')->assertSessionHas('problem');
        $this->assertSame(0, Import::count());
    }

    public function test_new_company_starts_empty_with_its_creator_as_admin(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->post('/companies/new', ['name' => 'New'])->assertForbidden();
        $this->user->membership->update(['role' => Role::Admin]);
        $this->post('/companies/new', ['name' => 'New'])->assertRedirect('/upload');
        $this->get('/people')->assertInertia(fn ($p) => $p->where('company.name', 'New')->has('users', 1));
        $this->get('/settings')->assertInertia(fn ($p) => $p->where('settings.approval_limit_sen', 1_000_000)->where('settings.split_days', 7));
        $this->assertSame(0, Invoice::count());
    }

    public function test_admin_cannot_take_over_someone_shared_with_another_company(): void
    {
        $shared = User::factory()->member(Role::Admin, $this->other())->create(['email' => 'shared@example.test', 'name' => 'First Name']);
        $outsider = User::factory()->member(Role::Staff, $this->other())->create();
        $before = $shared->password;
        $admin = User::factory()->member(Role::Admin)->create();
        $this->actingAs($admin)->post('/people', ['name' => 'Other Name', 'email' => 'shared@example.test', 'role' => 'staff', 'password' => 'temporary-123'])->assertSessionHas('notice');
        $this->from('/')->post('/people', ['name' => 'x', 'email' => 'shared@example.test', 'role' => 'staff', 'password' => 'temporary-123'])->assertSessionHasErrors('email');
        $this->from('/')->post("/people/{$shared->id}/password", ['password' => 'take-over-123'])->assertSessionHas('problem');
        $this->post("/people/{$outsider->id}/password", ['password' => 'take-over-123'])->assertNotFound();
        $this->post("/people/{$outsider->id}", ['role' => 'admin', 'active' => true])->assertNotFound();
        $this->assertSame([$before, 'First Name', false], [$shared->refresh()->password, $shared->name, $shared->must_change_password]);

        // Turned off here, their other workplace is not affected.
        $this->post("/people/{$shared->id}", ['role' => 'staff', 'active' => false])->assertSessionHas('notice');
        $this->actingAs($shared)->get('/')->assertInertia(fn ($p) => $p->where('company.name', 'Other Shop'));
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

        Tenant::use(null); // the worker starts without a company
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count() + DB::table('failed_jobs')->count());
        Tenant::use($this->company->id);
        $this->assertSame(['done', 1], [Import::sole()->status, Invoice::count()]);
        $this->assertSame(0, Tenant::run($this->other()->id, fn () => Invoice::count()));
    }
}
