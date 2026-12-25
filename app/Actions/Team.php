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

/** Perubahan pada orang dan had kelulusan dalam syarikat semasa. Setiap satu direkod dalam audit log. */
final class Team
{
    public function add(string $name, string $email, Role $role, string $password, User $by): User
    {
        return DB::transaction(function () use ($name, $email, $role, $password, $by) {
            // Orang yang dah ada akaun di syarikat lain hanya diberi akses. Nama dan kata laluannya bukan milik admin ini.
            $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => $password, 'must_change_password' => true]);
            Membership::create(['company_id' => Tenant::id(), 'user_id' => $user->id, 'role' => $role]);
            $this->log($by, 'pengguna', "Tambah {$user->name} sebagai {$role->label()}");

            return $user;
        });
    }

    public function change(User $user, Role $role, bool $active, User $by): void
    {
        DB::transaction(function () use ($user, $role, $active, $by) {
            // Kunci semua admin, supaya dua admin tak boleh menurunkan pangkat satu sama lain serentak.
            $admins = Membership::where(['company_id' => Tenant::id(), 'role' => Role::Admin, 'active' => true])->orderBy('id')->lockForUpdate()->pluck('user_id');
            if (! $admins->contains($by->id)) {
                throw new LedgerConflict('Kau bukan admin lagi. Perubahan tak disimpan.');
            }
            if ($user->is($by)) {
                throw new LedgerConflict('Kau tak boleh ubah peranan atau status akaun sendiri. Minta admin lain.');
            }
            $user->refresh();
            $changes = array_filter([
                $user->role !== $role ? "peranan {$user->role->label()} kepada {$role->label()}" : null,
                $user->active !== $active ? ($active ? 'aktifkan akaun' : 'nyahaktifkan akaun') : null,
            ]);
            if ($changes) {
                $user->membership->update(['role' => $role, 'active' => $active]);
                $this->log($by, 'pengguna', "Ubah {$user->name}: ".implode(', ', $changes));
            }
        });
    }

    public function resetPassword(User $user, string $password, User $by): void
    {
        DB::transaction(function () use ($user, $password, $by) {
            if ($user->is($by)) {
                throw new LedgerConflict('Guna "Tukar kata laluan" untuk akaun sendiri.');
            }
            // Kalau tidak, admin satu syarikat boleh mengambil alih akaun orang itu di syarikat lain.
            if ($user->memberships()->where('company_id', '!=', Tenant::id())->exists()) {
                throw new LedgerConflict("{$user->name} turut ada di syarikat lain, jadi hanya mereka boleh menukar kata laluan sendiri.");
            }
            $user->forceFill(['password' => $password, 'must_change_password' => true, 'remember_token' => null])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->log($by, 'pengguna', "Set semula kata laluan {$user->name}");
        });
    }

    public function setLimit(int $sen, User $by): void
    {
        DB::transaction(function () use ($sen, $by) {
            $setting = Company::lockForUpdate()->findOrFail(Tenant::id());
            if ($setting->approval_limit_sen !== $sen) {
                $this->log($by, 'had kelulusan', 'Tukar had kelulusan daripada '.Money::format($setting->approval_limit_sen).' kepada '.Money::format($sen));
                $setting->update(['approval_limit_sen' => $sen]);
            }
        });
    }

    private function log(User $by, string $action, string $summary): void
    {
        AuditLog::create(['user_id' => $by->id, 'action' => $action, 'summary' => $summary]);
    }
}
