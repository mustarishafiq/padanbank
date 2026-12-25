<?php

namespace Tests\Unit;

use App\Import\Layout;
use App\Import\SheetFile;
use App\Import\TableReader;
use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class TableReaderTest extends TestCase
{
    #[TestWith(['1,300.50', 130050])]
    #[TestWith(['RM 0.29', 29])]
    #[TestWith(['1300.5', 130050])]
    #[TestWith(['19.99', 1999])]
    public function test_money_is_read_exactly(string $text, int $sen): void
    {
        $this->assertSame($sen, Money::parse($text));
    }

    #[TestWith(['1.300,50'])]
    #[TestWith(['12,34'])]
    #[TestWith(['1.005'])]
    #[TestWith(['abc'])]
    public function test_unclear_money_is_refused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::parse($text);
    }

    public function test_skips_bank_preamble_and_money_out(): void
    {
        $csv = "\xEF\xBB\xBFNama akaun,Syarikat Contoh\n\nTransaction Date;Description;Debit (RM);Credit (RM)\n03/04/2026;IBG ALI;;500.00\n04/04/2026;BIL;20.00;\n";
        $read = $this->read($csv, 'bank');
        $this->assertSame([['date' => '2026-04-03', 'amount_sen' => 50000, 'description' => 'IBG ALI', 'reference' => '']], $read['rows']);
        $this->assertSame(1, $read['skipped']);
    }

    public function test_reports_bad_rows_by_number(): void
    {
        $read = $this->read("No Invois,Pelanggan,Tarikh,Jumlah\nINV-1,Ali,31/02/2026,5.00\nINV-2,Ali,01/02/2026,5.00\n", 'invoice');
        $this->assertCount(1, $read['rows']);
        $this->assertSame(2, $read['errors'][0]['row']);
    }

    public function test_unknown_columns_are_not_guessed(): void
    {
        $this->assertNull(TableReader::find(SheetFile::csv("No Invois,Tarikh,Jumlah\n"), 'invoice'));
        $this->assertNull(TableReader::find(SheetFile::csv("what,this\n1,2\n"), 'bank'));
    }

    /** Each line is a way banks write money in and money out. */
    #[TestWith(['Date,Description,Amount', "500.00\n04/04/2026,BIL,-20.00"])]
    #[TestWith(['Date,Description,Amount', "500.00CR\n04/04/2026,BIL,20.00DR"])]
    #[TestWith(['Date,Description,Amount', "500.00+\n04/04/2026,BIL,20.00-"])]
    #[TestWith(['Date,Description,Amount', "RM 500.00\n04/04/2026,BIL,(20.00)"])]
    #[TestWith(['Date,Description,Amount,Side', "500.00,C\n04/04/2026,BIL,20.00,D"])]
    #[TestWith(['Date,Description,Jumlah,Jenis', "500.00,Kredit\n04/04/2026,BIL,20.00,Debit"])]
    public function test_money_out_is_never_counted_as_money_in(string $header, string $rest): void
    {
        $read = $this->read("{$header}\n03/04/2026,IBG ALI,{$rest}\n", 'bank');
        $this->assertSame([50000], array_column($read['rows'], 'amount_sen'));
        $this->assertSame([1, []], [$read['skipped'], $read['errors']]);
    }

    public function test_asks_when_nothing_tells_money_in_from_money_out(): void
    {
        $found = TableReader::find(SheetFile::csv("Date,Description,Amount\n03/04/2026,IBG ALI,500.00\n04/04/2026,BIL,20.00\n"), 'bank');
        $this->assertStringContainsString('money in', $found->question);
    }

    public function test_asks_when_dates_must_be_month_first(): void
    {
        $csv = "Date,Description,Credit\n04/03/2026,IBG ALI,500.00\n04/13/2026,IBG ABU,20.00\n";
        $found = TableReader::find(SheetFile::csv($csv), 'bank');
        $this->assertStringContainsString('month first', $found->question);
        $this->assertTrue($found->layout->monthFirst);
        $this->assertSame(['2026-04-03', '2026-04-13'], array_column(TableReader::read($found->tables, $found->layout)['rows'], 'date'));
    }

    public function test_a_wrong_date_among_day_first_dates_stays_an_error(): void
    {
        $read = $this->read("Date,Description,Credit\n25/03/2026,IBG ALI,500.00\n04/13/2026,IBG ABU,20.00\n", 'bank');
        $this->assertCount(1, $read['rows']);
        $this->assertSame(3, $read['errors'][0]['row']);
    }

    #[TestWith(['2026-04-03 10:22:05'])]
    #[TestWith(['03/04/2026 9:05 PM'])]
    #[TestWith(['03.04.2026'])]
    #[TestWith(['3 Apr 26'])]
    #[TestWith(['20260403'])]
    public function test_other_ways_to_write_a_date(string $date): void
    {
        $this->assertSame('2026-04-03', $this->read("Date,Description,Credit\n{$date},IBG ALI,5.00\n", 'bank')['rows'][0]['date']);
    }

    public function test_a_saved_format_wins_and_joins_the_description(): void
    {
        $csv = "Bank ABC\n\nTxn Dt;Type;Payer;D/C;Amt\n03/04/2026;IBG;ALI 1012;C;1,500.00\n04/04/2026;BIL;TNB;D;20.00\n;;;;\n";
        $layout = new Layout('bank', ['date' => [0], 'description' => [1, 2], 'amount' => [4], 'direction' => [3]]);
        $found = TableReader::find(SheetFile::csv($csv), 'bank', [Layout::signature(['Txn Dt', 'Type', 'Payer', 'D/C', 'Amt', '']) => $layout]);
        $read = TableReader::read($found->tables, $found->layout);
        $this->assertSame([['date' => '2026-04-03', 'amount_sen' => 150000, 'description' => 'IBG ALI 1012', 'reference' => '']], $read['rows']);
        $this->assertSame(1, $read['skipped']);
    }

    public function test_first_guess_for_an_unknown_file(): void
    {
        $tables = TableReader::widest(SheetFile::csv("Bank, ABC, Kuala Lumpur\n\nTxn Dt;Particulars;Payer;D/C;Amt;Bal\n03/04/2026;IBG;ALI 1012;C;1,500.00;1,500.00\n04/04/2026;BIL;TNB;D;20.00;1,480.00\n"));
        $this->assertSame(3, TableReader::likelyHeader($tables[0]));
        $columns = TableReader::guess($tables[0], 3, 'bank')->columns;
        $this->assertSame([[0], [4], [3]], [$columns['date'], $columns['amount'], $columns['direction']]);
        $this->assertContains(1, $columns['description']);
    }

    private function read(string $csv, string $kind): array
    {
        $found = TableReader::find(SheetFile::csv($csv), $kind);
        $this->assertNull($found->question);

        return TableReader::read($found->tables, $found->layout);
    }
}
