<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Pairing;
use App\Models\SplitAlert;
use App\Models\User;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SplitAlertTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function person(Role $role): User
    {
        return User::factory()->member($role)->create();
    }

    /** The limit is RM1,000. One RM1,800 invoice is paid in two parts of RM900. */
    private function split(): SplitAlert
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->invoices('INV-1001,Kedai Maju Bestari,01/10/2026,1800.00', 'INV-1002,Bakeri Seri Murni,01/10/2026,900.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU BESTARI,900.00', '07/10/2026,TRF KEDAI MAJU BE,900.00');

        return SplitAlert::sole();
    }

    private function check(SplitAlert $alert, array $data = [])
    {
        return $this->from('/approvals')->post("/splits/{$alert->id}/check", ['note' => 'Called the customer', 'total_sen' => $alert->total_sen, ...$data]);
    }

    public function test_split_is_found_even_when_the_bank_cuts_the_name_off(): void
    {
        $alert = $this->split();
        $this->assertSame([180_000, 100_000, 'near', 2], [$alert->total_sen, $alert->limit_sen, $alert->reason, $alert->payments()->count()]);
        $this->actingAs($this->person(Role::Supervisor))->get('/approvals')->assertInertia(fn ($p) => $p
            ->where('to_check', 1)->where('split_count', 1)->where('splits.0.days', 3)->where('splits.0.can_check', true)->has('splits.0.payments', 2));
        $this->get('/review?tab=unmatched')->assertOk();
        $this->actingAs($this->user)->get('/approvals')->assertInertia(fn ($p) => $p->where('to_check', 0)->where('splits.0.can_check', false));
    }

    public function test_staff_cannot_check_and_a_supervisor_needs_a_note(): void
    {
        $alert = $this->split();
        $this->check($alert)->assertSessionHas('problem');
        $boss = $this->person(Role::Supervisor);
        $this->actingAs($boss);
        $this->check($alert, ['note' => ' '])->assertSessionHasErrors('note');
        $this->check($alert, ['total_sen' => 1])->assertSessionHas('problem');
        $this->assertNull($alert->refresh()->checked_at);
        $this->check($alert)->assertSessionHas('notice');
        $this->assertSame([$boss->id, 'Called the customer'], [$alert->refresh()->checked_by, $alert->note]);
        $this->assertStringContainsString('RM1,800.00 in total: Called the customer', AuditLog::where('action', 'check split')->sole()->summary);
        $this->check($alert)->assertSessionHas('problem');
    }

    public function test_the_person_who_confirmed_a_part_cannot_check_the_group(): void
    {
        $alert = $this->split();
        $this->actingAs($boss = $this->person(Role::Admin));
        $this->post('/payments/'.$alert->payments()->first()->id.'/match', ['invoices' => [Invoice::firstWhere('number', 'INV-1001')->id]])->assertSessionHas('notice');
        $this->check($alert)->assertSessionHas('problem');
        $this->get('/approvals')->assertInertia(fn ($p) => $p->where('to_check', 0)->where('splits.0.mine', true)->where('splits.0.can_check', false));
        $this->actingAs($this->person(Role::Supervisor));
        $this->check($alert)->assertSessionHas('notice');
    }

    public function test_staff_cannot_make_the_warning_go_away(): void
    {
        $alert = $this->split();
        [$first, $second] = $alert->payments()->get();
        // Put one part aside, and match the other to a different customer.
        $this->post("/payments/{$first->id}/set-aside", ['reason' => 'other'])->assertSessionHas('notice');
        $this->post("/payments/{$second->id}/match", ['invoices' => [Invoice::firstWhere('number', 'INV-1002')->id]])->assertSessionHas('notice');
        $this->assertSame($alert->id, SplitAlert::open()->sole()->id);
        $this->post('/matches/'.Pairing::where('status', 'confirmed')->sole()->id.'/undo')->assertSessionHas('notice');
        $this->assertSame($alert->id, SplitAlert::open()->sole()->id);
    }

    public function test_checked_stays_checked_until_a_new_payment_arrives(): void
    {
        $alert = $this->split();
        $this->actingAs($boss = $this->person(Role::Supervisor));
        $this->check($alert);
        $this->bank('30/10/2026,IBG KEDAI MAJU BESTARI,900.00');
        $this->assertSame(0, SplitAlert::open()->count());

        $this->bank('08/10/2026,IBG KEDAI MAJU BESTARI,50.00');
        $again = SplitAlert::open()->sole();
        $this->assertSame([3, 185_000], [$again->payments()->count(), $again->total_sen]);
        $this->actingAs($boss)->get('/approvals')->assertInertia(fn ($p) => $p->where('splits.0.earlier.count', 2)->where('splits.0.earlier.note', 'Called the customer'));
    }

    public function test_parts_of_one_invoice_are_found_once_they_are_matched(): void
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->invoices('INV-1001,Kedai Maju Bestari,01/10/2026,1200.00');
        $this->bank('05/10/2026,IBG AHMAD,600.00', '06/10/2026,IBG SITI,600.00');
        $this->assertSame(0, SplitAlert::count());
        foreach (BankTransaction::orderBy('id')->pluck('id') as $id) {
            $this->post("/payments/{$id}/match", ['invoices' => [Invoice::sole()->id]])->assertSessionHas('notice');
        }
        $this->assertSame('invoice', SplitAlert::sole()->reason);
    }

    public function test_changing_the_limit_judges_the_payments_again(): void
    {
        $this->split();
        $this->user->membership->update(['role' => Role::Admin]);
        $this->actingAs($this->user->refresh())->post('/people/limit', ['limit' => '5000'])->assertSessionHas('notice');
        $this->assertSame(0, SplitAlert::count());
        $this->post('/people/limit', ['limit' => '1000']);
        $this->assertSame(1, SplitAlert::count());
    }

    public function test_warnings_stay_inside_their_company(): void
    {
        $alert = $this->split();
        $other = Company::create(['name' => 'Other']);
        $outsider = User::factory()->create();
        Tenant::run($other->id, fn () => Membership::create(['company_id' => $other->id, 'user_id' => $outsider->id, 'role' => Role::Admin]));
        $this->actingAs($outsider);
        $this->check($alert)->assertSessionHas('problem');
        Tenant::run($other->id, function () use ($alert) {
            $this->assertSame([0, 0], [SplitAlert::count(), DB::table('split_alert_payments')->count()]);
            $this->assertNull(SplitAlert::find($alert->id));
        });
        Tenant::use($this->company->id);
        $this->assertNull($alert->refresh()->checked_at);
    }

    public function test_database_refuses_a_check_without_a_note(): void
    {
        $alert = $this->split();
        $this->expectException(QueryException::class);
        $alert->update(['checked_by' => $this->user->id, 'checked_at' => now()]);
    }

    public function test_a_background_poll_does_not_swallow_the_message_about_a_click(): void
    {
        $alert = $this->split();
        $this->check($alert, ['total_sen' => 1]);
        $version = $this->actingAs($this->person(Role::Supervisor))->get('/names')->viewData('page')['version'];
        $this->check($alert, ['total_sen' => 1])->assertSessionHas('problem');
        $poll = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'Approvals', 'X-Inertia-Partial-Data' => 'rows'];
        $this->get('/approvals', $poll)->assertOk()->assertJsonMissingPath('props.flash');
        $this->flushHeaders()->get('/approvals')->assertInertia(fn ($p) => $p->has('flash.problem'));
        $this->get('/approvals')->assertInertia(fn ($p) => $p->where('flash', null));
    }
}
