<?php

namespace Tests\Feature;

use App\Demo\DemoDataset;
use App\Demo\StatementPdf;
use App\Import\BalanceCheck;
use App\Import\Layout;
use App\Import\PdfStatement;
use App\Import\PdfWords;
use App\Import\Table;
use App\Import\TableReader;
use App\Models\BankTransaction;
use App\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The statements in tests/Fixtures are invented. Each has other column names, dates and signs, and its right answer as JSON. */
class PdfTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function send(string $file, array $more = [], string $kind = 'bank')
    {
        $path = is_file($file) ? $file : base_path("tests/Fixtures/{$file}.pdf");

        return $this->actingAs($this->user)->post('/upload', ['kind' => $kind, 'file' => new UploadedFile($path, 'statement.pdf', test: true), ...$more]);
    }

    public static function layouts(): array
    {
        return [
            'one amount with + or -, no year, two languages' => ['signs', null, true],
            'names on the left, amounts on the right, date once a day' => ['leftnames', null, true],
            'newest first, D/C mark' => ['newest', null, true],
            'no balance, narrow columns' => ['plain', null, false],
            'locked with a password' => ['locked', 'Rahsia-88', true],
        ];
    }

    #[DataProvider('layouts')]
    public function test_every_payment_is_read_exactly(string $file, ?string $password, bool $balance): void
    {
        $table = PdfStatement::table(PdfWords::read(base_path("tests/Fixtures/{$file}.pdf"), $password));
        $layout = TableReader::find([[$table]], 'bank')?->layout ?? TableReader::guess($table, 1, 'bank');
        $read = TableReader::read([[$table, 1]], $layout);
        $want = json_decode(file_get_contents(base_path("tests/Fixtures/{$file}.json")), true);

        $got = array_map(fn ($r) => [$r['date'], $r['amount_sen'], $r['description']], $read['rows']);
        $this->assertSame($file === 'newest' ? array_reverse($want) : $want, $got);
        $this->assertSame([], $read['errors']);

        $proof = BalanceCheck::run($table, 1, $layout);
        if (! $balance) {
            $this->assertNull($proof);

            return;
        }
        $this->assertSame([], $proof['wrong']);
        $this->assertGreaterThanOrEqual($proof['rows'] - 1, $proof['proved']);

        // Reading the wrong column, or losing one payment, must not pass.
        $rows = $table->rows;
        unset($rows[20]);
        $lost = new Table('', $rows, places: $table->places, balance: $table->balance);
        $this->assertNotSame([], BalanceCheck::run($lost, 1, $layout)['wrong']);
    }

    public function test_an_amount_that_looks_like_a_date_stays_an_amount(): void
    {
        $rows = [['', 'Opening balance', '', '', '', '100.00'], ['02/10/2026', 'IBG LIM', '1', '', '31.01', '131.01'], ['03/10/2026', 'IBG TAN', '2', '', '5.12', '136.13'], ['03/10/2026', 'FEE', '3', '1.12', '', '135.01']];
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, StatementPdf::draw($rows, 'Kedai', '01/10/2026 to 31/10/2026'));
        $table = PdfStatement::table(PdfWords::read($path));
        $this->assertSame($rows, array_slice($table->rows, 1));
    }

    public function test_money_out_chosen_as_money_in_is_noticed(): void
    {
        $table = PdfStatement::table(PdfWords::read(base_path('tests/Fixtures/leftnames.pdf')));
        $proof = BalanceCheck::run($table, 1, new Layout('bank', ['date' => [0], 'description' => [1], 'amount' => [2]]));
        $this->assertGreaterThan(50, count($proof['wrong']));
    }

    public function test_the_same_statement_as_csv_and_pdf_is_added_once(): void
    {
        $data = new DemoDataset(7, 2);
        $added = $this->upload('bank', $data->bankCsv())->added;
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $data->bankPdf());
        $this->send($path)->assertSessionHasNoErrors();

        $import = Import::latest('id')->first();
        $this->assertSame(['done', 0, $added, 2], [$import->status, $import->added, $import->duplicates, $import->skipped]);
        $this->assertEquals(['rows' => $added + 2, 'proved' => $added + 2, 'wrong' => []], $import->proof);
        $this->assertSame([], Storage::allFiles('imports'));
    }

    public function test_a_locked_pdf_asks_for_its_password_and_forgets_it(): void
    {
        $this->send('locked')->assertSessionHasErrors(['password' => 'This PDF is locked. Enter its password.']);
        $this->send('locked', ['password' => 'wrong'])->assertSessionHasErrors(['password' => 'That password does not open this PDF. Try again.']);
        $this->assertSame([0, []], [Import::count(), Storage::allFiles('imports')]);
        $this->assertStringNotContainsString('wrong', json_encode(session()->all()['_old_input'] ?? []));

        $this->send('locked', ['password' => 'Rahsia-88', 'ask' => '1'])->assertSessionHasNoErrors();
        [$kept] = Storage::allFiles('imports');
        $this->assertStringNotContainsString('Rahsia-88', Storage::get($kept).json_encode(Import::first()));
        $this->assertStringNotContainsString('1234 5678', Storage::get($kept)); // the account number stays out
    }

    public function test_new_names_are_asked_once_with_the_balance_as_proof(): void
    {
        $this->send('newest')->assertSessionHasNoErrors();
        $import = Import::first();
        $this->assertSame(['columns', 0], [$import->status, BankTransaction::count()]);
        $view = $this->getJson("/upload/{$import->id}/columns")->assertOk()->json();
        $this->assertSame([true, 80, 79, 0], [$view['pdf'], $view['read']['proof']['rows'], $view['read']['proof']['proved'], $view['read']['proof']['wrong_count']]);

        $answer = ['sheet' => 0, 'header' => 1, 'columns' => $view['columns'], 'month_first' => false, 'name' => 'Contoh'];
        $this->post("/upload/{$import->id}/columns", $answer)->assertSessionHasNoErrors();
        $this->assertSame('done', $import->refresh()->status);
        $this->send('newest');
        $this->assertSame(['done', 0], [Import::latest('id')->first()->status, Import::latest('id')->first()->added]);
    }

    public function test_a_statement_that_does_not_add_up_is_not_added_without_a_person(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, preg_replace('/\((\d+),(\d)(\d\d\.\d\d)\) Tj/', '($1,9$3) Tj', (new DemoDataset(7, 2))->bankPdf(), 40));
        $this->send($path);
        $import = Import::first();
        $this->assertSame(['columns', 'Some payments do not agree with the running balance.', 0], [$import->status, $import->question, BankTransaction::count()]);
    }

    public function test_too_many_uploads_are_refused_with_a_message(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->from('/upload')->send('scan');
        }
        $this->from('/upload')->send('scan')->assertRedirect('/upload')->assertSessionHasErrors(['file' => 'Too many tries. Wait a minute, then try again.']);
    }

    public function test_pdfs_that_cannot_be_used_say_why(): void
    {
        $this->send('scan')->assertSessionHasErrors('file');
        $this->assertStringContainsString('picture', session('errors')->first('file'));
        $this->send('signs', kind: 'invoice')->assertSessionHasErrors('file');

        $broken = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($broken, "%PDF-1.7\nnot really");
        $this->send($broken)->assertSessionHasErrors('file');
        $this->assertSame([0, []], [Import::count(), Storage::allFiles('imports')]);

        $this->expectException(InvalidArgumentException::class);
        PdfStatement::table([[['x0' => 1.0, 'x1' => 9.0, 'y0' => 1.0, 'y1' => 9.0, 'text' => 'Hello']]]);
    }
}
