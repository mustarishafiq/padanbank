<?php

namespace Tests\Feature;

use App\Demo\DemoDataset;
use App\Jobs\DropWaitingFile;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ColumnsTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private const ODD = "Txn Dt,Type,Payer,Side,Amt\n05/10/2026,IBG,KEDAI MAJU INV1001,C,500.00\n06/10/2026,BIL,TNB,D,20.00\n";

    private const PICK = ['date' => [0], 'description' => [1, 2], 'direction' => [3], 'amount' => [4]];

    private function answer(Import $import, array $change = [])
    {
        return $this->actingAs($this->user)->post("/upload/{$import->id}/columns", ['sheet' => 0, 'header' => 1, 'columns' => self::PICK, 'month_first' => false, 'name' => 'Shop bank', ...$change]);
    }

    public function test_unknown_columns_are_asked_once_then_remembered(): void
    {
        $import = $this->upload('bank', self::ODD);
        $this->assertSame(['columns', 0], [$import->status, BankTransaction::count()]);

        $this->getJson("/upload/{$import->id}/columns")->assertOk()->assertJsonPath('read.in', 1)->assertJsonPath('read.out', 1)->assertJsonPath('read.sen', 50000);
        $this->answer($import)->assertSessionHasNoErrors()->assertRedirect('/upload');
        $import->refresh();
        $this->assertSame(['done', 1, 1, 'Shop bank', null], [$import->status, $import->added, $import->skipped, $import->format, $import->path]);
        $this->assertSame('IBG KEDAI MAJU INV1001', BankTransaction::first()->description);
        $this->assertSame([], Storage::allFiles('imports'));

        $next = $this->upload('bank', str_replace('05/10', '07/10', self::ODD));
        $this->assertSame(['done', 1, 'Shop bank'], [$next->status, $next->added, $next->format]);
        $this->assertSame(2, ImportFormat::first()->uses);
    }

    public function test_the_same_statement_as_csv_and_excel_is_added_once(): void
    {
        $data = new DemoDataset(7, 2);
        $added = $this->upload('bank', $data->bankCsv())->added;
        $this->assertGreaterThan(50, $added);

        $path = tempnam(sys_get_temp_dir(), 'x');
        $data->bankXlsx($path);
        $this->post('/upload', ['kind' => 'bank', 'file' => new UploadedFile($path, 'october.xlsx', test: true)])->assertSessionHasNoErrors();
        $import = Import::latest('id')->first();
        $view = $this->getJson("/upload/{$import->id}/columns")->assertOk()->json();
        $this->assertSame([5, $added, 2, 0], [$view['header'], $view['read']['in'], $view['read']['out'], $view['read']['bad']]);

        // The first guess is already right, so it is sent back as it came.
        $this->answer($import, ['header' => $view['header'], 'columns' => $view['columns']])->assertSessionHasNoErrors();
        $import->refresh();
        $this->assertSame(['done', 0, $added], [$import->status, $import->added, $import->duplicates]);
        $this->assertStringContainsString('Summary', $import->note);
    }

    public function test_a_wrong_answer_is_refused_and_the_file_keeps_waiting(): void
    {
        $import = $this->upload('bank', self::ODD);
        $this->answer($import, ['columns' => ['date' => [0]]])->assertSessionHasErrors('columns');
        $this->answer($import, ['header' => 2])->assertSessionHasErrors('columns'); // that row is a payment
        $this->answer($import, ['name' => ''])->assertSessionHasErrors('name');
        $this->assertSame(['columns', 0, 0], [$import->refresh()->status, ImportFormat::count(), BankTransaction::count()]);
    }

    public function test_only_the_first_answer_counts(): void
    {
        $import = $this->upload('bank', self::ODD);
        $this->answer($import);
        $this->answer($import, ['name' => 'Second'])->assertSessionHas('problem');
        $this->post("/upload/{$import->id}/discard")->assertSessionHas('problem');
        $this->getJson("/upload/{$import->id}/columns")->assertStatus(409);
        $this->assertSame(['Shop bank'], ImportFormat::pluck('name')->all());
        $this->assertSame('done', $import->refresh()->status);
    }

    public function test_a_waiting_file_is_deleted_by_hand_or_after_a_day(): void
    {
        $import = $this->upload('bank', self::ODD);
        $this->post("/upload/{$import->id}/discard")->assertSessionHas('notice');
        $this->assertSame([], Storage::allFiles('imports'));

        $import = $this->upload('bank', self::ODD);
        (new DropWaitingFile($import->id))->handle();
        $this->assertSame('columns', $import->refresh()->status);
        $this->travel(1)->days();
        (new DropWaitingFile($import->id))->handle();
        $this->assertSame('failed', $import->refresh()->status);
        $this->assertSame([], Storage::allFiles('imports'));
    }

    public function test_a_person_can_ask_to_choose_and_then_forget_the_format(): void
    {
        $csv = "Date,Description,Credit\n05/10/2026,IBG INV1001,500.00\n";
        $this->actingAs($this->user)->post('/upload', ['kind' => 'bank', 'ask' => true, 'file' => UploadedFile::fake()->createWithContent('a.csv', $csv)]);
        $import = Import::first();
        $this->assertSame('columns', $import->status);
        $this->answer($import, ['columns' => ['date' => [0], 'description' => [1], 'amount' => [2]]]);
        $this->assertSame('done', $import->refresh()->status);

        $this->post('/formats/'.ImportFormat::first()->id.'/forget')->assertSessionHas('notice');
        $this->assertSame([0, 1], [ImportFormat::count(), BankTransaction::count()]);
    }

    public function test_another_company_cannot_see_the_file_or_the_format(): void
    {
        $import = $this->upload('bank', self::ODD);
        $this->answer($import);
        $format = ImportFormat::first();
        $waiting = $this->upload('bank', str_replace('Payer', 'Sender', self::ODD));

        Tenant::use(Company::create(['name' => 'Other'])->id);
        $this->user = User::factory()->member()->create();
        $this->flushSession();
        $this->actingAs($this->user)->getJson("/upload/{$waiting->id}/columns")->assertNotFound();
        $this->answer($waiting)->assertNotFound();
        $this->post("/upload/{$waiting->id}/discard")->assertNotFound();
        $this->post("/formats/{$format->id}/forget")->assertNotFound();
        $this->assertSame('columns', $this->upload('bank', self::ODD)->status); // the format is not shared either
    }
}
