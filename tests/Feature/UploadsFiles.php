<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

trait UploadsFiles
{
    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->company = Company::create(['name' => 'Test Shop']);
        Tenant::use($this->company->id);
        $this->user = User::factory()->member()->create();
    }

    private function upload(string $kind, string $csv): Import
    {
        $this->actingAs($this->user)->post('/upload', ['kind' => $kind, 'file' => UploadedFile::fake()->createWithContent('file.csv', $csv)])
            ->assertSessionHasNoErrors()->assertRedirect('/upload');

        return Import::latest('id')->first();
    }

    private function invoices(string ...$rows): Import
    {
        return $this->upload('invoice', "Invoice No,Customer,Date,Amount\n".implode("\n", $rows));
    }

    private function bank(string ...$rows): Import
    {
        return $this->upload('bank', "Date,Description,Credit\n".implode("\n", $rows));
    }
}
