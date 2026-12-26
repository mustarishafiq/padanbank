<?php

namespace App\Demo;

/** Draws a plain bank statement as a PDF, with the fonts every PDF reader has. For the example files and tests only. */
final class StatementPdf
{
    private const ROWS = 30;

    private const SIZE = 8;

    /** Right or left edge of each column. Courier letters are all 0.6 of the size wide, so right alignment is simple. */
    private const EDGES = [40, 100, 330, 435, 500, 562];

    /** @param list<array{string, string, string, string, string, string}> $rows date, description, reference, debit, credit, balance */
    public static function draw(array $rows, string $holder, string $period): string
    {
        $pages = [];
        $chunks = array_chunk($rows, self::ROWS);
        foreach ($chunks as $n => $chunk) {
            $y = 790;
            $ops = "0.02 0.19 0.23 rg 0 800 595 42 re f\n1 1 1 rg ".self::text('F2', 15, 40, 815, 'Bank Contoh')."0 0 0 rg\n";
            foreach (["Account holder: {$holder}", "Statement period: {$period}"] as $line) {
                $ops .= self::text('F2', 9, 40, $y -= 14, $line);
            }
            $y -= 26;
            $ops .= '0.9 0.94 0.94 rg 36 '.($y - 6)." 530 18 re f\n0 0 0 rg\n".self::row(['Date', 'Description', 'Reference', 'Debit', 'Credit', 'Balance'], $y);
            foreach ($chunk as $row) {
                $lines = explode("\n", wordwrap($row[1], 40, "\n", true));
                $ops .= self::row([$row[0], $lines[0], ...array_slice($row, 2)], $y -= 11 + 8);
                foreach (array_slice($lines, 1) as $more) {
                    $ops .= self::text('F1', self::SIZE, self::EDGES[1], $y -= 9, $more);
                }
            }
            $pages[] = $ops.self::text('F2', 7, 40, 30, 'Invented example. Not a real bank or account.').self::text('F2', 7, 505, 30, 'Page '.($n + 1).' of '.count($chunks));
        }

        return self::file($pages);
    }

    private static function row(array $cells, float $y): string
    {
        $ops = '';
        foreach ($cells as $i => $cell) {
            $x = $i < 3 ? self::EDGES[$i] : self::EDGES[$i] - strlen($cell) * self::SIZE * 0.6;
            $ops .= $cell === '' ? '' : self::text('F1', self::SIZE, $x, $y, $cell);
        }

        return $ops;
    }

    private static function text(string $font, int $size, float $x, float $y, string $text): string
    {
        return sprintf("BT /%s %d Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $y, addcslashes($text, '\\()'));
    }

    /** @param list<string> $pages */
    private static function file(array $pages): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', array_map(fn ($n) => (5 + 2 * $n).' 0 R', array_keys($pages))).'] >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        foreach ($pages as $n => $ops) {
            $objects[5 + 2 * $n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.(6 + 2 * $n).' 0 R >>';
            $objects[6 + 2 * $n] = '<< /Length '.strlen($ops)." >>\nstream\n{$ops}endstream";
        }
        $out = "%PDF-1.4\n";
        $table = sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);
        foreach ($objects as $id => $body) {
            $table .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        return $out.$table.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".strlen($out)."\n%%EOF\n";
    }
}
