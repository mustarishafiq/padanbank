<?php

namespace Tests\Unit;

use App\Import\CsvReader;
use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CsvReaderTest extends TestCase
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
        $read = CsvReader::read($csv, 'bank');
        $this->assertSame([['date' => '2026-04-03', 'amount_sen' => 50000, 'description' => 'IBG ALI', 'reference' => '']], $read['rows']);
        $this->assertSame(1, $read['skipped']);
    }

    public function test_reports_bad_rows_by_number(): void
    {
        $read = CsvReader::read("No Invois,Pelanggan,Tarikh,Jumlah\nINV-1,Ali,31/02/2026,5.00\nINV-2,Ali,01/02/2026,5.00\n", 'invoice');
        $this->assertCount(1, $read['rows']);
        $this->assertSame(2, $read['errors'][0]['row']);
    }

    public function test_names_the_missing_column(): void
    {
        $this->expectExceptionMessage('Pelanggan');
        CsvReader::read("No Invois,Tarikh,Jumlah\n", 'invoice');
    }
}
