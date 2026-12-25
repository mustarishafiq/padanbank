<?php

namespace App\Export;

use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\Pairing;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

final class ReconciliationWorkbook
{
    /** @return string laluan fail sementara */
    public static function write(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'padan');
        $writer = new Writer;
        $writer->openToFile($path);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName('Disahkan');
        self::row($writer, ['Tarikh bayaran', 'Keterangan bank', 'Rujukan bank', 'Bayaran (RM)', 'No invois', 'Pelanggan', 'Diagih (RM)', 'Ditutup sebagai beza kecil (RM)', 'Lebih atau kurang (RM)', 'Dimohon oleh', 'Disahkan oleh', 'Masa']);
        foreach (Pairing::where('status', 'confirmed')->with(['transaction', 'invoices', 'decider', 'requester'])->orderBy('id')->lazy() as $p) {
            foreach ($p->invoices as $n => $i) {
                // Jumlah bayaran hanya pada baris pertama, supaya SUM lajur itu tak terkira dua kali.
                self::row($writer, [
                    self::date($p->transaction->date), $p->transaction->description, $p->transaction->reference,
                    $n === 0 ? self::ringgit($p->transaction->amount_sen) : null, $i->number, $i->customer, self::ringgit($i->pivot->allocated_sen), self::ringgit($i->pivot->written_off_sen),
                    $n === 0 ? self::ringgit($p->difference_sen) : null, $p->requester?->name ?? '', $p->decider->name, $p->decided_at->format('d/m/Y H:i'),
                ]);
            }
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Bayaran belum sah');
        self::row($writer, ['Tarikh', 'Keterangan bank', 'Rujukan bank', 'Bayaran (RM)', 'Cadangan', 'Markah']);
        foreach (BankTransaction::undecided()->with('pairing.invoices')->orderBy('id')->lazy() as $t) {
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $t->pairing?->invoices->pluck('number')->implode(', ') ?? 'Tiada', $t->pairing?->score]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Menunggu kelulusan');
        self::row($writer, ['Tarikh bayaran', 'Keterangan bank', 'Rujukan bank', 'Jumlah (RM)', 'No invois', 'Dimohon oleh', 'Masa']);
        foreach (Pairing::where('status', 'pending')->with(['transaction', 'invoices', 'requester'])->orderBy('id')->lazy() as $p) {
            $t = $p->transaction;
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $p->invoices->pluck('number')->implode(', '), $p->requester->name, $p->requested_at->format('d/m/Y H:i')]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Diasingkan');
        self::row($writer, ['Tarikh', 'Keterangan bank', 'Rujukan bank', 'Jumlah (RM)', 'Sebab', 'Nota', 'Oleh', 'Masa']);
        foreach (BankTransaction::whereNotNull('set_aside_at')->with('setAsideBy')->orderBy('id')->lazy() as $t) {
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $t->set_aside_reason->label(), $t->set_aside_note ?? '', $t->setAsideBy->name, $t->set_aside_at->format('d/m/Y H:i')]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Invois belum selesai');
        self::row($writer, ['No invois', 'Pelanggan', 'Tarikh', 'Jumlah (RM)', 'Dah dibayar (RM)', 'Ditutup (RM)', 'Baki (RM)']);
        foreach (Invoice::open()->orderBy('id')->lazy() as $i) {
            self::row($writer, [$i->number, $i->customer, self::date($i->date), self::ringgit($i->amount_sen), self::ringgit($i->paid_sen), self::ringgit($i->written_off_sen), self::ringgit($i->balanceSen())]);
        }

        $writer->close();

        return $path;
    }

    private static function row(Writer $writer, array $values): void
    {
        $cells = array_map(fn ($v) => match (true) {
            // Keterangan bank ditulis oleh orang luar. StringCell memastikan "=HYPERLINK(...)" kekal teks, bukan formula.
            is_string($v) => new Cell\StringCell($v),
            $v instanceof DateTimeImmutable => new Cell\DateTimeCell($v, (new Style)->withFormat('dd/mm/yyyy')),
            is_float($v) => new Cell\NumericCell($v, (new Style)->withFormat('#,##0.00')),
            default => Cell::fromValue($v),
        }, $values);
        $writer->addRow(new Row($cells));
    }

    private static function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    /** Untuk paparan Excel sahaja. Semua kiraan dah dibuat dalam sen. */
    private static function ringgit(int $sen): float
    {
        return $sen / 100;
    }
}
