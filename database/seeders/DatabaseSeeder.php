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

/** Demo accounts only. Do not run this on a real server. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The first is empty, to try from the start. The second already has data.
        // Badrul's role differs in each company. The limits are low, so some payments need approval.
        $teams = [
            'Kedai Harapan' => [400_000, ['Aina' => Role::Staff, 'Badrul' => Role::Supervisor, 'Citra' => Role::Admin]],
            'Butik Seri Laut' => [300_000, ['Aina' => Role::Staff, 'Badrul' => Role::Staff, 'Citra' => Role::Admin]],
        ];
        foreach ($teams as $name => [$limit, $people]) {
            $company = Company::firstOrCreate(['name' => $name], ['approval_limit_sen' => $limit]);
            foreach ($people as $person => $role) {
                $user = User::firstOrCreate(['email' => strtolower($person).'@example.test'], ['name' => $person, 'password' => 'padanbank']);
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
        foreach (['invoice' => ['invoices-butik.csv', $data->invoicesCsv()], 'bank' => ['bank-butik.csv', $data->bankCsv()]] as $kind => [$filename, $csv]) {
            Storage::put($path = 'imports/'.Tenant::id().'/'.$filename, $csv);
            ProcessImport::dispatchSync(Import::create(['user_id' => $user->id, 'kind' => $kind, 'filename' => $filename, 'path' => $path]));
        }
    }
}
