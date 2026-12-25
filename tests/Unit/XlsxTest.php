<?php

namespace Tests\Unit;

use App\Demo\DemoDataset;
use App\Import\SheetFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class XlsxTest extends TestCase
{
    private const NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'xlsx');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function test_reads_text_dates_and_money_as_a_person_sees_them(): void
    {
        $this->book('
            <row r="2"><c r="A2" s="1"><v>46115</v></c><c r="C2" t="s"><v>0</v></c><c r="D2"><v>19.989999999999998</v></c></row>
            <row r="5"><c r="A5" s="2"><v>46115.75</v></c><c r="B5" t="inlineStr"><is><t>IBG </t><t>ABU</t></is></c><c r="D5"><v>1.3005E3</v></c><c r="E5"><v>1023</v></c><c r="F5"><v>33.333333</v></c><c r="G5"><f>A1</f></c></row>');
        $rows = SheetFile::open($this->path)[0][0]->rows;
        $this->assertSame(['2026-04-03', '', 'Ali & Co', '19.99'], $rows[2]);
        $this->assertSame(['2026-04-03', 'IBG ABU', '', '1300.5', '1023', '33.333333', '#NO VALUE'], $rows[5]);
        $this->assertSame([2, 5], array_keys($rows)); // the row numbers in the file
    }

    public function test_reads_the_older_mac_calendar(): void
    {
        $this->book('<row><c s="1"><v>44653</v></c></row>', '<workbookPr date1904="1"/>');
        $this->assertSame('2026-04-03', SheetFile::open($this->path)[0][0]->rows[1][0]);
    }

    public function test_hidden_sheets_are_not_read(): void
    {
        $this->book('<row><c><v>1</v></c></row>', state: 'hidden');
        $this->expectException(InvalidArgumentException::class);
        SheetFile::open($this->path);
    }

    public function test_reads_a_file_written_by_another_program(): void
    {
        (new DemoDataset(7, 2))->bankXlsx($this->path);
        [$transactions, $summary] = SheetFile::open($this->path)[0];
        $this->assertSame(['Transactions', 'Summary'], [$transactions->name, $summary->name]);
        $this->assertSame('Txn Dt', $transactions->rows[5][0]);
        $this->assertMatchesRegularExpression('/^2026-\d\d-\d\d$/', $transactions->rows[6][0]);
    }

    public function test_a_file_that_unpacks_to_too_much_is_refused(): void
    {
        $this->book(str_repeat('<row><c><v>1</v></c></row>', 1_700_000)); // 44 MB of XML, about 100 KB zipped
        $this->assertLessThan(500_000, filesize($this->path));
        $before = memory_get_peak_usage();
        try {
            SheetFile::open($this->path);
            $this->fail('It was read.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('too large', $e->getMessage());
        }
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    public function test_entities_are_refused(): void
    {
        $this->book('<row><c t="inlineStr"><is><t>&secret;</t></is></c></row>', doctype: '<!DOCTYPE x [<!ENTITY secret SYSTEM "file:///etc/passwd">]>');
        $this->expectExceptionMessage('cannot be read');
        SheetFile::open($this->path);
    }

    public function test_a_file_cut_off_halfway_is_refused(): void
    {
        $this->book('<row><c><v>1</v></c></row><row><c><v>2');
        $this->expectExceptionMessage('cannot be read');
        SheetFile::open($this->path);
    }

    #[TestWith(["\xD0\xCF\x11\xE0old", '.xlsx without a password'])]
    #[TestWith(['<html><table><tr><td>x</td></tr></table>', 'web page'])]
    #[TestWith(["PK\x03\x04broken", 'cannot be read'])]
    public function test_other_files_get_a_useful_message(string $contents, string $message): void
    {
        file_put_contents($this->path, $contents);
        $this->expectExceptionMessage($message);
        SheetFile::open($this->path);
    }

    private function book(string $rows, string $setup = '', string $state = 'visible', string $doctype = ''): void
    {
        $zip = new ZipArchive;
        $zip->open($this->path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook '.self::NS.">{$setup}<sheets><sheet name=\"One\" sheetId=\"1\" state=\"{$state}\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/sharedStrings.xml', '<sst '.self::NS.'><si><r><t>Ali </t></r><r><t>&amp; Co</t></r><rPh sb="0" eb="1"><t>hint</t></rPh></si></sst>');
        $zip->addFromString('xl/styles.xml', '<styleSheet '.self::NS.'><numFmts><numFmt numFmtId="164" formatCode="[$-409]dd\-mmm\-yy"/></numFmts><cellStyleXfs><xf numFmtId="14"/></cellStyleXfs><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $doctype.'<worksheet '.self::NS."><sheetData>{$rows}</sheetData></worksheet>");
        $zip->close();
    }
}
