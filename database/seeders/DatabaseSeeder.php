<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/** Akaun demo sahaja. Jangan jalankan di server sebenar. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Aina' => 'aina@contoh.test', 'Badrul' => 'badrul@contoh.test'] as $name => $email) {
            User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'padanbank']);
        }
    }
}
