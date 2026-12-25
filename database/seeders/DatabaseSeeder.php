<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use App\Support\Role;
use Illuminate\Database\Seeder;

/** Akaun demo sahaja. Jangan jalankan di server sebenar. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Aina' => Role::Staff, 'Badrul' => Role::Supervisor, 'Citra' => Role::Admin] as $name => $role) {
            $user = User::firstOrCreate(['email' => strtolower($name).'@contoh.test'], ['name' => $name, 'password' => 'padanbank']);
            $user->update(['role' => $role]);
        }
        // Had rendah, supaya data contoh ada beberapa bayaran yang perlu kelulusan.
        Setting::whereKey(1)->update(['approval_limit_sen' => 400_000]);
    }
}
