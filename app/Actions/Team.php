<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Money;
use App\Support\Role;
use Illuminate\Support\Facades\DB;

/** Perubahan pada pengguna dan had kelulusan. Setiap satu direkod dalam audit log. */
final class Team
{
    public function add(string $name, string $email, Role $role, string $password, User $by): User
    {
        return DB::transaction(function () use ($name, $email, $role, $password, $by) {
            $user = User::create(['name' => $name, 'email' => $email, 'role' => $role, 'password' => $password, 'must_change_password' => true]);
            $this->log($by, 'pengguna', "Tambah {$name} sebagai {$role->label()}");

            return $user;
        });
    }

    public function change(User $user, Role $role, bool $active, User $by): void
    {
        DB::transaction(function () use ($user, $role, $active, $by) {
            // Kunci semua admin, supaya dua admin tak boleh menurunkan pangkat satu sama lain serentak.
            $admins = User::where(['role' => Role::Admin, 'active' => true])->orderBy('id')->lockForUpdate()->pluck('id');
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
                $user->update(['role' => $role, 'active' => $active]);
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
            $user->forceFill(['password' => $password, 'must_change_password' => true, 'remember_token' => null])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->log($by, 'pengguna', "Set semula kata laluan {$user->name}");
        });
    }

    public function setLimit(int $sen, User $by): void
    {
        DB::transaction(function () use ($sen, $by) {
            $setting = Setting::lockForUpdate()->findOrFail(1);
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
