<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Support\Money;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Changes to people and the approval limit in the current company. Each one is recorded in the audit log. */
final class Team
{
    public function add(string $name, string $email, Role $role, string $password, User $by): User
    {
        return DB::transaction(function () use ($name, $email, $role, $password, $by) {
            // Someone who already has an account in another company only gets access. Their name and password do not belong to this admin.
            $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => $password, 'must_change_password' => true]);
            Membership::create(['company_id' => Tenant::id(), 'user_id' => $user->id, 'role' => $role]);
            $this->log($by, 'people', "Added {$user->name} as {$role->label()}");

            return $user;
        });
    }

    public function change(User $user, Role $role, bool $active, User $by): void
    {
        DB::transaction(function () use ($user, $role, $active, $by) {
            // Lock every admin, so two admins cannot demote each other at the same moment.
            $admins = Membership::where(['company_id' => Tenant::id(), 'role' => Role::Admin, 'active' => true])->orderBy('id')->lockForUpdate()->pluck('user_id');
            if (! $admins->contains($by->id)) {
                throw new LedgerConflict('You are no longer an admin. The change was not saved.');
            }
            if ($user->is($by)) {
                throw new LedgerConflict('You cannot change your own role or status. Ask another admin.');
            }
            $user->refresh();
            $changes = array_filter([
                $user->role !== $role ? "role from {$user->role->label()} to {$role->label()}" : null,
                $user->active !== $active ? ($active ? 'account turned on' : 'account turned off') : null,
            ]);
            if ($changes) {
                $user->membership->update(['role' => $role, 'active' => $active]);
                $this->log($by, 'people', "Changed {$user->name}: ".implode(', ', $changes));
            }
        });
    }

    public function resetPassword(User $user, string $password, User $by): void
    {
        DB::transaction(function () use ($user, $password, $by) {
            if ($user->is($by)) {
                throw new LedgerConflict('Use "Change password" for your own account.');
            }
            // Otherwise the admin of one company could take over that person's account in another.
            if ($user->memberships()->where('company_id', '!=', Tenant::id())->exists()) {
                throw new LedgerConflict("{$user->name} also works for another company, so only they can change their password.");
            }
            $user->forceFill(['password' => $password, 'must_change_password' => true, 'remember_token' => null])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->log($by, 'people', "Reset the password of {$user->name}");
        });
    }

    public function setLimit(int $sen, User $by): void
    {
        DB::transaction(function () use ($sen, $by) {
            $setting = Company::lockForUpdate()->findOrFail(Tenant::id());
            if ($setting->approval_limit_sen !== $sen) {
                $this->log($by, 'limit', 'Changed the approval limit from '.Money::format($setting->approval_limit_sen).' to '.Money::format($sen));
                $setting->update(['approval_limit_sen' => $sen]);
            }
        });
    }

    private function log(User $by, string $action, string $summary): void
    {
        AuditLog::create(['user_id' => $by->id, 'action' => $action, 'summary' => $summary]);
    }
}
