<?php

namespace App\Import;

use InvalidArgumentException;
use XMLReader;
use ZipArchive;

/**
 * Reads the values of an .xlsx workbook, and nothing else: no formulas are run, no links are followed.
 *
 * Written here instead of using a library, because the reader in openspout can be made to use up all memory
 * by a crafted file, and its fixed version needs a newer PHP. This one stops at fixed limits.
 */
final class Xlsx
{
    /** Unpacked size of one part. A small zip can unpack to gigabytes, so the real bytes are counted, not the size the file claims. */
    private const MAX_BYTES = 40_000_000;

    private const MAX_STRINGS = 300_000;

    private const MAX_COLUMNS = 100;

    private const MAX_SHEETS = 20;

    /** @var list<string> */
    private array $strings = [];

    /** @var array<int, bool> cell style => shows a date */
    private array $dates = [];

    private bool $since1904 = false;

    private function __construct(private readonly ZipArchive $zip, private readonly ?int $only) {}

    /** @return list<Table> the visible sheets */
    public static function read(string $path, ?int $only = null): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::broken();
        }
        try {
            return (new self($zip, $only))->sheets();
        } finally {
            $zip->close();
        }
    }

    private function sheets(): array
    {
        $links = [];
        $this->walk('xl/_rels/workbook.xml.rels', function (XMLReader $x) use (&$links) {
            if ($x->localName === 'Relationship') {
                $target = (string) $x->getAttribute('Target');
                $links[$x->getAttribute('Id')] = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
            }
        });
        $sheets = [];
        $this->walk('xl/workbook.xml', function (XMLReader $x) use (&$sheets, $links) {
            if ($x->localName === 'workbookPr') {
                $this->since1904 = in_array($x->getAttribute('date1904'), ['1', 'true'], true);
            } elseif ($x->localName === 'sheet' && in_array($x->getAttribute('state'), [null, 'visible'], true)) {
                $id = $x->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                    ?? $x->getAttributeNs('id', 'http://purl.oclc.org/ooxml/officeDocument/relationships');
                $sheets[] = [(string) $x->getAttribute('name'), $links[$id] ?? throw self::broken()];
            }
        });
        if ($sheets === []) {
            throw self::broken();
        }
        if (count($sheets) > self::MAX_SHEETS) {
            throw new InvalidArgumentException('The file has more than '.self::MAX_SHEETS.' sheets. Keep only the sheets you need, then upload it again.');
        }
        $this->readStrings();
        $this->readStyles();

        return array_map(fn ($s) => new Table($s[0], $this->rows($s[1]), excel: true), $sheets);
    }

    /** Text is stored once in a shared list, and cells point to it. */
    private function readStrings(): void
    {
        $text = null;
        $phonetic = false;
        $this->walk('xl/sharedStrings.xml', function (XMLReader $x, bool $open) use (&$text, &$phonetic) {
            if ($x->localName === 'si') {
                if ($open) {
                    $text = '';
                }
                if (! $open || $x->isEmptyElement) {
                    $this->strings[] = $text;
                    if (count($this->strings) > self::MAX_STRINGS) {
                        throw self::tooBig();
                    }
                }
            } elseif ($x->localName === 'rPh') { // pronunciation hints are not part of the text
                $phonetic = $open && ! $x->isEmptyElement;
            } elseif ($x->localName === 't' && $open && ! $phonetic) {
                $text .= $x->readString();
            }
        }, required: false);
    }

    /** Excel stores a date as a plain number. Only the cell style says that it is a date. */
    private function readStyles(): void
    {
        $custom = [];
        $inside = false;
        $this->walk('xl/styles.xml', function (XMLReader $x, bool $open) use (&$custom, &$inside) {
            if ($x->localName === 'numFmt' && $open) {
                $custom[(int) $x->getAttribute('numFmtId')] = (string) $x->getAttribute('formatCode');
            } elseif ($x->localName === 'cellXfs') {
                $inside = $open;
            } elseif ($x->localName === 'xf' && $open && $inside) {
                $id = (int) $x->getAttribute('numFmtId');
                $this->dates[] = isset($custom[$id])
                    ? preg_match('/[dy]/i', preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]|[_*]./', '', $custom[$id])) === 1
                    : ($id >= 14 && $id <= 17) || $id === 22 || ($id >= 27 && $id <= 36) || ($id >= 50 && $id <= 58);
            }
        }, required: false);
    }

    /** @return array<int, list<string>> */
    private function rows(string $part): array
    {
        $rows = $cells = [];
        $row = 0;
        $column = -1;
        $type = $value = null;
        $style = 0;
        $formula = false;
        $this->walk($part, function (XMLReader $x, bool $open) use (&$rows, &$cells, &$row, &$column, &$type, &$value, &$style, &$formula) {
            $name = $x->localName;
            if ($name === 'row') {
                if ($open) {
                    $row = (int) ($x->getAttribute('r') ?? $row + 1);
                    $column = -1;
                    $cells = [];
                }
                if ((! $open || $x->isEmptyElement) && $cells !== []) {
                    $line = array_fill(0, max(array_keys($cells)) + 1, '');
                    $rows[$row] = array_replace($line, $cells);
                    if ($this->only !== null && count($rows) >= $this->only) {
                        return false;
                    }
                    if (count($rows) > SheetFile::MAX_ROWS) {
                        throw SheetFile::tooLong();
                    }
                }
            } elseif ($name === 'c') {
                if ($open) {
                    $column = $this->column($x->getAttribute('r')) ?? $column + 1;
                    $type = $x->getAttribute('t') ?? 'n';
                    $style = (int) $x->getAttribute('s');
                    $value = null;
                    $formula = false;
                }
                if ((! $open || $x->isEmptyElement) && $column < self::MAX_COLUMNS) {
                    $text = $value === null ? ($formula ? '#NO VALUE' : '') : $this->text($type, $value, $style);
                    if (trim($text) !== '') {
                        $cells[$column] = $text;
                    }
                }
            } elseif ($open && $name === 'f') {
                $formula = true;
            } elseif ($open && ($name === 'v' || $name === 't')) {
                $value .= $x->readString();
            }

            return true;
        });

        return $rows;
    }

    private function text(string $type, string $value, int $style): string
    {
        return match (true) {
            $type === 's' => $this->strings[(int) $value] ?? throw self::broken(),
            $type === 'b' => $value === '1' ? 'TRUE' : 'FALSE',
            $type === 'd' => substr($value, 0, 10),
            $type !== 'n' || ! is_numeric($value) => $value,
            $this->dates[$style] ?? false => $this->date((float) $value),
            default => self::number($value),
        };
    }

    private function date(float $days): string
    {
        // Day 1 is 1 January 1900, but Excel also counts 29 February 1900, which never existed.
        $days = (int) floor($days) + ($this->since1904 ? 1462 : 0);

        return $days < 61 || $days > 2_958_465 ? (string) $days : gmdate('Y-m-d', ($days - 25569) * 86400);
    }

    /**
     * Excel keeps every number as a float: 19.99 can be stored as 19.989999999999998.
     * A value that is clearly whole sen becomes exact text. Anything else keeps its decimals, so Money refuses it.
     */
    private static function number(string $value): string
    {
        if (preg_match('/^-?\d{1,15}$/', $value)) {
            return $value;
        }
        $n = (float) $value;
        $text = abs($n - round($n, 2)) < 0.000001 ? number_format($n, 2, '.', '') : number_format($n, 8, '.', '');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** "C7" -> 2 */
    private function column(?string $ref): ?int
    {
        if ($ref === null || ! preg_match('/^([A-Z]{1,3})\d+$/', $ref, $m)) {
            return null;
        }

        return array_reduce(str_split($m[1]), fn (int $n, string $c) => $n * 26 + ord($c) - 64, 0) - 1;
    }

    /**
     * Calls $see for each opening and closing tag. Returning false stops early.
     *
     * @param  callable(XMLReader, bool): mixed  $see
     */
    private function walk(string $part, callable $see, bool $required = true): void
    {
        $from = $this->zip->getStream($part);
        if ($from === false) {
            $required && throw self::broken();

            return;
        }
        $copy = tmpfile();
        $x = new XMLReader;
        $before = libxml_use_internal_errors(true);
        try {
            if (stream_copy_to_stream($from, $copy, self::MAX_BYTES + 1) > self::MAX_BYTES) {
                throw self::tooBig();
            }
            $x->open(stream_get_meta_data($copy)['uri'], null, LIBXML_NONET);
            while ($x->read()) {
                if ($x->nodeType === XMLReader::DOC_TYPE) {
                    throw self::broken(); // Excel never writes one. It is how entity attacks start.
                }
                if ($x->nodeType === XMLReader::ELEMENT || $x->nodeType === XMLReader::END_ELEMENT) {
                    if ($see($x, $x->nodeType === XMLReader::ELEMENT) === false) {
                        return;
                    }
                }
            }
            if (libxml_get_last_error() !== false) { // cut off halfway: half a statement must not look like a whole one
                throw self::broken();
            }
        } finally {
            $x->close();
            fclose($copy);
            fclose($from);
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    private static function broken(): InvalidArgumentException
    {
        return new InvalidArgumentException('This Excel file cannot be read. Open it in Excel, save it again as .xlsx, then upload it.');
    }

    private static function tooBig(): InvalidArgumentException
    {
        return new InvalidArgumentException('This Excel file is too large once unpacked. Split it by month, then try again.');
    }
}
