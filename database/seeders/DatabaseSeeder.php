<?php

namespace Database\Seeders;

use App\Demo\DemoDataset;
use App\Jobs\ProcessImport;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** Akaun demo sahaja. Jangan jalankan di server sebenar. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Yang pertama kosong, supaya boleh dicuba dari mula. Yang kedua dah ada data.
        // Peranan Badrul berbeza di setiap syarikat. Had rendah, supaya ada bayaran yang perlu kelulusan.
        $teams = [
            'Kedai Harapan' => [400_000, ['Aina' => Role::Staff, 'Badrul' => Role::Supervisor, 'Citra' => Role::Admin]],
            'Butik Seri Laut' => [300_000, ['Aina' => Role::Staff, 'Badrul' => Role::Staff, 'Citra' => Role::Admin]],
        ];
        foreach ($teams as $name => [$limit, $people]) {
            $company = Company::firstOrCreate(['name' => $name], ['approval_limit_sen' => $limit]);
            foreach ($people as $person => $role) {
                $user = User::firstOrCreate(['email' => strtolower($person).'@contoh.test'], ['name' => $person, 'password' => 'padanbank']);
                $company->memberships()->updateOrCreate(['user_id' => $user->id], ['role' => $role, 'active' => true]);
            }
        }
        Tenant::run($company->id, fn () => $this->fill($user));
    }

    private function fill(User $user): void
    {
        if (Import::exists()) {
            return;
        }
        $data = new DemoDataset(23, 1, 60);
        foreach (['invoice' => ['invois-butik.csv', $data->invoicesCsv()], 'bank' => ['bank-butik.csv', $data->bankCsv()]] as $kind => [$filename, $csv]) {
            Storage::put($path = 'imports/'.Tenant::id().'/'.$filename, $csv);
            ProcessImport::dispatchSync(Import::create(['user_id' => $user->id, 'kind' => $kind, 'filename' => $filename, 'path' => $path]));
        }
    }
}
