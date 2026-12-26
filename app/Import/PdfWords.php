<?php

namespace App\Import;

use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

/**
 * The words of a PDF with their positions, from pdftotext (Poppler).
 * It runs as a separate process with limits on time and memory, because the file comes from outside.
 */
final class PdfWords
{
    public const MAX_PAGES = 150;

    private const MAX_WORDS = 400_000;

    /**
     * @return list<list<array{x0: float, x1: float, y0: float, y1: float, text: string}>> one list per page
     *
     * @throws PdfPassword when the file is locked and the password is missing or wrong
     */
    public static function read(string $path, ?string $password = null): array
    {
        $out = tempnam(sys_get_temp_dir(), 'pdf');
        try {
            // The password is an argument, so other processes on this server could see it for the second this runs.
            $run = Process::timeout(30)->run([
                'sh', '-c', 'ulimit -v 1500000; ulimit -t 25; ulimit -f 200000; exec pdftotext "$@"', 'sh',
                '-bbox', '-enc', 'UTF-8', '-l', (string) (self::MAX_PAGES + 1), ...($password === null || $password === '' ? [] : ['-upw', $password]), '--', $path, $out,
            ]);
            if (str_contains($run->errorOutput(), 'Incorrect password')) {
                throw new PdfPassword($password === null || $password === '' ? 'This PDF is locked. Enter its password.' : 'That password does not open this PDF. Try again.');
            }
            if ($run->exitCode() === 127) {
                throw new InvalidArgumentException('This server cannot read PDF files yet. Install poppler-utils, or upload the statement as CSV or Excel.');
            }
            if (! $run->successful()) {
                throw new InvalidArgumentException('This PDF could not be read. Download the statement again, or choose CSV or Excel from your bank.');
            }

            return self::parse($out);
        } finally {
            @unlink($out);
        }
    }

    private static function parse(string $file): array
    {
        $pages = [];
        $count = 0;
        $h = fopen($file, 'r');
        while (($line = fgets($h)) !== false) {
            if (str_contains($line, '<page ')) {
                $pages[] = [];
            } elseif (preg_match('~<word xMin="([-\d.]+)" yMin="([-\d.]+)" xMax="([-\d.]+)" yMax="([-\d.]+)">(.*)</word>~u', $line, $m)) {
                if (++$count > self::MAX_WORDS) {
                    break;
                }
                $text = trim(html_entity_decode($m[5], ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if ($text !== '') {
                    $pages[array_key_last($pages)][] = ['x0' => (float) $m[1], 'x1' => (float) $m[3], 'y0' => (float) $m[2], 'y1' => (float) $m[4], 'text' => $text];
                }
            }
        }
        fclose($h);
        if (count($pages) > self::MAX_PAGES || $count > self::MAX_WORDS) {
            throw new InvalidArgumentException('This PDF has more than '.self::MAX_PAGES.' pages. Download a shorter period, then try again.');
        }
        if ($count === 0) {
            throw new InvalidArgumentException('This PDF is a picture without text, such as a scan. Download the statement from your bank instead, as PDF, CSV or Excel.');
        }

        return $pages;
    }
}
