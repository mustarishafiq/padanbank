<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\SplitAlert;
use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function admin(): self
    {
        return $this->actingAs(User::factory()->member(Role::Admin)->create())->from('/settings');
    }

    public function test_only_an_admin_opens_and_changes_settings(): void
    {
        foreach ([Role::Staff, Role::Supervisor] as $role) {
            $this->actingAs(User::factory()->member($role)->create())->get('/settings')->assertRedirect('/');
            $this->post('/settings', ['split_days' => 3])->assertRedirect('/');
        }
        $this->assertSame(7, $this->company->refresh()->split_days);
        $this->admin()->get('/settings')->assertOk();
    }

    public static function bad(): array
    {
        return [
            ['split_days', 1], ['split_days', 32], ['split_days', '3.5'], ['split_near_percent', 49], ['split_near_percent', 100],
            ['write_off_limit', '-1'], ['write_off_limit', '100.01'], ['write_off_limit', 'two'], ['set_aside_reasons', []],
            ['set_aside_reasons', 'Other'], ['set_aside_reasons', ['a' => 'Other']], ['set_aside_reasons.1', ['Rent', ' ']], ['set_aside_reasons.1', ['Rent', 'rent']],
            ['set_aside_reasons.0', [str_repeat('x', 61)]], ['set_aside_reasons', array_map(fn ($i) => "R{$i}", range(1, 13))],
        ];
    }

    #[DataProvider('bad')]
    public function test_values_that_make_no_sense_are_refused(string $field, mixed $value): void
    {
        $this->admin()->post('/settings', [explode('.', $field)[0] => $value])->assertSessionHasErrors($field);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_changes_are_logged_once_and_only_when_something_changed(): void
    {
        $this->admin()->post('/settings', ['split_days' => 7, 'split_near_percent' => 90])->assertSessionHas('notice');
        $this->post('/settings', ['write_off_limit' => '5'])->assertSessionHas('notice');
        $this->assertSame(['Changed "just under the limit" from 80% to 90%', 'Changed the largest small balance from RM2.00 to RM5.00'], AuditLog::orderBy('id')->pluck('summary')->all());
    }

    public function test_the_split_period_and_share_decide_what_is_flagged(): void
    {
        $this->company->update(['approval_limit_sen' => 100_000]);
        $this->bank('01/10/2026,IBG KEDAI MAJU BESTARI,700.00', '10/10/2026,IBG KEDAI MAJU BESTARI,700.00');
        $this->admin();
        foreach ([[7, 80, 0], [10, 80, 0], [7, 70, 0], [10, 70, 1], [9, 70, 0]] as [$days, $near, $found]) {
            $this->post('/settings', ['split_days' => $days, 'split_near_percent' => $near])->assertSessionHasNoErrors();
            $this->assertSame($found, SplitAlert::count(), "{$days} days, {$near}%");
        }
        $this->post('/settings', ['split_days' => 10]);
        $this->assertSame('At least two payments are within 30% of the approval limit.', SplitAlert::sole()->why());
    }

    public function test_the_small_balance_limit_decides_what_can_be_closed(): void
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG INV1001 KEDAI MAJU,495.00');
        $match = fn () => $this->post('/payments/'.BankTransaction::sole()->id.'/match', ['invoices' => [Invoice::sole()->id], 'close_balance' => true]);
        $this->admin();
        $match()->assertSessionHas('problem', 'This balance cannot be closed. Only balances up to RM2.00 are allowed.');
        $this->post('/settings', ['write_off_limit' => '0']);
        $match()->assertSessionHas('problem', 'This balance cannot be closed. Closing small balances is turned off.');
        $this->post('/settings', ['write_off_limit' => '5.00']);
        $match()->assertSessionHas('notice');
        $this->assertSame(500, Invoice::sole()->written_off_sen);
        $this->assertSame(1, Pairing::where('status', 'confirmed')->count());
    }

    public function test_own_reasons_are_offered_and_old_payments_keep_theirs(): void
    {
        $this->bank('05/10/2026,IBG A,50.00', '06/10/2026,IBG B,60.00');
        [$a, $b] = BankTransaction::orderBy('id')->pluck('id');
        $this->admin()->post("/payments/{$a}/set-aside", ['reason' => 'Other'])->assertSessionHas('notice');
        $this->post('/settings', ['set_aside_reasons' => [' Rent ', 'Refund from a supplier']])->assertSessionHas('notice');
        $this->assertSame(['Rent', 'Refund from a supplier'], Company::current()->set_aside_reasons);
        $this->assertStringContainsString('Added: Rent', AuditLog::where('action', 'settings')->sole()->summary);
        $this->post("/payments/{$b}/set-aside", ['reason' => 'Other'])->assertSessionHasErrors('reason');
        $this->post("/payments/{$b}/set-aside", ['reason' => 'Rent'])->assertSessionHas('notice');
        $this->get('/review?tab=aside')->assertInertia(fn ($p) => $p->where('reasons', ['Rent', 'Refund from a supplier'])->where('rows.data.0.aside.reason', 'Other')->where('rows.data.1.aside.reason', 'Rent'));
        $this->get('/export')->assertOk();
    }
}
