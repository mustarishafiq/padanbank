<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\User;
use App\Support\Role;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function person(Role $role): User
    {
        return User::factory()->member($role)->create();
    }

    /** Had RM1,000. Satu bayaran RM5,000 dimohon oleh staff. */
    private function pending(): Pairing
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,5000.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,5000.00');
        $this->post('/padanan/'.Pairing::oldest('id')->first()->id.'/sahkan')->assertSessionHas('notice');

        return Pairing::sole();
    }

    public function test_large_payment_waits_and_moves_no_money(): void
    {
        $pairing = $this->pending();
        $this->assertSame(['pending', $this->user->id], [$pairing->status, $pairing->requested_by]);
        $this->assertSame(500_000, Invoice::oldest('id')->first()->balance_sen);
        $this->assertSame(0, PayerAlias::count());
        $this->get('/')->assertInertia(fn ($p) => $p->where('flow.tunggu.sen', 500_000)->where('flow.sah.sen', 0));
        $this->get('/kelulusan')->assertInertia(fn ($p) => $p->where('total.count', 1)->where('rows.data.0.pairing.request.mine', true)->where('to_approve', 0));
    }

    public function test_exactly_the_limit_needs_approval_and_one_sen_less_does_not(): void
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,1000.00', 'INV-1002,Bakeri Seri,01/10/2026,999.99');
        $this->bank('05/10/2026,IBG INV1001,1000.00', '05/10/2026,IBG INV1002,999.99');
        $this->post('/padanan/sahkan-hijau')->assertSessionHas('notice', '1 padanan disahkan. 1 menunggu kelulusan.');
        $this->assertSame([100_000, 0], Invoice::orderBy('id')->pluck('balance_sen')->all());
    }

    public function test_supervisor_approves_and_both_names_are_kept(): void
    {
        $pairing = $this->pending();
        $boss = $this->person(Role::Supervisor);
        $this->actingAs($boss)->get('/kelulusan')->assertInertia(fn ($p) => $p->where('to_approve', 1));
        $this->post("/padanan/{$pairing->id}/lulus")->assertSessionHas('notice');

        $pairing->refresh();
        $this->assertSame(['confirmed', $this->user->id, $boss->id], [$pairing->status, $pairing->requested_by, $pairing->decided_by]);
        $this->assertSame(0, Invoice::oldest('id')->first()->balance_sen);
        $this->assertSame(1, PayerAlias::count());
        $this->from('/')->post("/padanan/{$pairing->id}/lulus")->assertSessionHas('problem');
        $this->assertSame(500_000, Invoice::oldest('id')->first()->paid_sen);
    }

    public function test_nobody_approves_their_own_request_not_even_an_admin(): void
    {
        $this->user->membership->update(['role' => Role::Admin]);
        $pairing = $this->pending();
        $this->from('/')->post("/padanan/{$pairing->id}/lulus")->assertSessionHas('problem');
        $this->from('/')->post("/padanan/{$pairing->id}/pulangkan", ['nota' => 'x'])->assertSessionHas('problem');
        $this->assertSame('pending', $pairing->refresh()->status);
    }

    public function test_database_refuses_self_approval_even_if_the_code_is_wrong(): void
    {
        $pairing = $this->pending();
        $this->expectException(QueryException::class);
        $pairing->update(['status' => 'confirmed', 'decided_by' => $this->user->id]);
    }

    public function test_staff_cannot_approve(): void
    {
        $pairing = $this->pending();
        $this->actingAs($this->person(Role::Staff))->from('/')->post("/padanan/{$pairing->id}/lulus")->assertSessionHas('problem');
        $this->assertSame('pending', $pairing->refresh()->status);
    }

    public function test_sent_back_request_shows_its_reason_and_frees_the_invoice(): void
    {
        $pairing = $this->pending();
        $this->actingAs($this->person(Role::Supervisor));
        $this->post("/padanan/{$pairing->id}/pulangkan", ['nota' => ''])->assertSessionHasErrors('nota');
        $this->post("/padanan/{$pairing->id}/pulangkan", ['nota' => 'Pelanggan salah'])->assertSessionHas('notice');

        $this->actingAs($this->user)->get('/semakan?tab=merah')->assertInertia(fn ($p) => $p->where('rows.data.0.returned.note', 'Pelanggan salah'));
        $this->get('/invois-terbuka?sen=500000')->assertJsonCount(1);
        // Boleh dimohon semula secara manual.
        $this->post('/bayaran/'.BankTransaction::oldest('id')->first()->id.'/padan', ['invoices' => [Invoice::oldest('id')->first()->id]])->assertSessionHas('notice');
        $this->assertSame(1, Pairing::where('status', 'pending')->count());
    }

    public function test_only_the_requester_withdraws(): void
    {
        $pairing = $this->pending();
        $this->actingAs($this->person(Role::Admin))->from('/')->post("/padanan/{$pairing->id}/tarik-balik")->assertSessionHas('problem');
        $this->actingAs($this->user)->post("/padanan/{$pairing->id}/tarik-balik")->assertSessionHas('notice');
        $this->assertSame('hijau', Pairing::sole()->band); // dicadangkan semula
    }

    public function test_waiting_invoice_is_held_from_other_payments(): void
    {
        $this->pending();
        $this->bank('06/10/2026,IBG LAIN INV1001,500.00');
        $other = BankTransaction::latest('id')->first();
        $this->assertNull($other->pairing);
        $this->get('/invois-terbuka?sen=50000')->assertJsonCount(0);
        $this->from('/')->post("/bayaran/{$other->id}/padan", ['invoices' => [Invoice::oldest('id')->first()->id]])->assertSessionHas('problem');
        $this->assertSame(0, Invoice::oldest('id')->first()->paid_sen);
        $this->from('/')->post('/bayaran/'.BankTransaction::oldest('id')->first()->id.'/asingkan', ['sebab' => 'lain'])->assertSessionHas('problem');
    }

    public function test_small_balance_choice_survives_until_approval(): void
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,5000.00');
        $this->bank('05/10/2026,IBG INV1001,4999.00');
        $id = Pairing::oldest('id')->first()->id;
        $this->post("/padanan/{$id}/sahkan", ['tutup_baki' => true]);
        $this->assertSame(0, Invoice::oldest('id')->first()->written_off_sen);
        $this->actingAs($this->person(Role::Supervisor))->post("/padanan/{$id}/lulus")->assertSessionHas('notice');
        $this->assertSame([0, 100], [Invoice::oldest('id')->first()->balance_sen, Invoice::oldest('id')->first()->written_off_sen]);
    }

    public function test_staff_cannot_hide_or_reverse_a_large_payment(): void
    {
        $pairing = $this->pending();
        $boss = $this->person(Role::Supervisor);
        $this->actingAs($boss)->post("/padanan/{$pairing->id}/lulus");
        $this->actingAs($this->user)->from('/')->post("/padanan/{$pairing->id}/batal")->assertSessionHas('problem');
        $this->assertSame(0, Invoice::oldest('id')->first()->balance_sen);

        $this->bank('07/10/2026,CDM TUNAI,9000.00');
        $cash = BankTransaction::latest('id')->first();
        $this->from('/')->post("/bayaran/{$cash->id}/asingkan", ['sebab' => 'lain'])->assertSessionHas('problem');
        $this->actingAs($boss)->post("/bayaran/{$cash->id}/asingkan", ['sebab' => 'lain'])->assertSessionHas('notice');
        $this->post("/padanan/{$pairing->id}/batal")->assertSessionHas('notice');
        $this->assertSame(500_000, Invoice::oldest('id')->first()->balance_sen);
    }

    public function test_only_admin_manages_people_and_the_limit(): void
    {
        foreach ([Role::Staff, Role::Supervisor] as $role) {
            $this->actingAs($this->person($role))->get('/pengguna')->assertRedirect('/');
            $this->post('/pengguna/had', ['limit' => '1'])->assertRedirect('/');
        }
        $this->assertSame(1_000_000, Company::approvalLimit());

        $admin = $this->person(Role::Admin);
        $this->actingAs($admin)->get('/pengguna')->assertOk();
        foreach (['', '0', '-5', 'banyak', '1.300,50'] as $bad) {
            $this->post('/pengguna/had', ['limit' => $bad])->assertSessionHasErrors('limit');
        }
        $this->post('/pengguna/had', ['limit' => 'RM2,500.00'])->assertSessionHas('notice');
        $this->assertSame(250_000, Company::approvalLimit());
        $this->assertStringContainsString('RM10,000.00 kepada RM2,500.00', AuditLog::sole()->summary);
    }

    public function test_admin_cannot_lock_everyone_out(): void
    {
        $admin = $this->person(Role::Admin);
        $this->actingAs($admin)->from('/')->post("/pengguna/{$admin->id}", ['role' => 'staff', 'active' => true])->assertSessionHas('problem');
        $this->from('/')->post("/pengguna/{$admin->id}", ['role' => 'admin', 'active' => false])->assertSessionHas('problem');
        $this->assertSame([Role::Admin, true], [$admin->refresh()->role, $admin->active]);
    }

    public function test_disabled_account_is_out_at_once(): void
    {
        $staff = $this->person(Role::Staff);
        $this->actingAs($this->person(Role::Admin))->post("/pengguna/{$staff->id}", ['role' => 'staff', 'active' => false])->assertSessionHas('notice');
        $this->actingAs($staff->refresh())->get('/semakan')->assertRedirect('/masuk');
        $this->assertGuest();
        $this->post('/masuk', ['email' => $staff->email, 'password' => 'password'])->assertSessionHasErrors('email');
    }

    public function test_new_person_must_replace_the_temporary_password(): void
    {
        $this->actingAs($this->person(Role::Admin));
        $this->post('/pengguna', ['name' => 'Dina', 'email' => 'dina@contoh.test', 'role' => 'penyelia', 'password' => 'pendek'])->assertSessionHasErrors('password');
        $this->post('/pengguna', ['name' => 'Dina', 'email' => 'dina@contoh.test', 'role' => 'penyelia', 'password' => 'sementara-123'])->assertSessionHas('notice');
        $dina = User::firstWhere('email', 'dina@contoh.test');

        $this->actingAs($dina)->get('/semakan')->assertRedirect('/kata-laluan');
        $new = ['password' => 'rahsia-dina-99', 'password_confirmation' => 'rahsia-dina-99'];
        $this->post('/kata-laluan', ['current' => 'salah', ...$new])->assertSessionHasErrors('current');
        $this->post('/kata-laluan', ['current' => 'sementara-123', ...$new])->assertRedirect('/');
        $this->get('/semakan')->assertOk();
    }
}
