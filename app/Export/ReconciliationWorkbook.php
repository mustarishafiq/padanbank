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
    /** @return string path of a temporary file */
    public static function write(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'padan');
        $writer = new Writer;
        $writer->openToFile($path);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName('Confirmed');
        self::row($writer, ['Payment date', 'Bank description', 'Bank reference', 'Payment (RM)', 'Invoice no', 'Customer', 'Allocated (RM)', 'Closed as small difference (RM)', 'Over or short (RM)', 'Requested by', 'Confirmed by', 'Time']);
        foreach (Pairing::where('status', 'confirmed')->with(['transaction', 'invoices', 'decider', 'requester'])->orderBy('id')->lazy() as $p) {
            foreach ($p->invoices as $n => $i) {
                // The payment amount is only on the first row, so a SUM of that column does not count it twice.
                self::row($writer, [
                    self::date($p->transaction->date), $p->transaction->description, $p->transaction->reference,
                    $n === 0 ? self::ringgit($p->transaction->amount_sen) : null, $i->number, $i->customer, self::ringgit($i->pivot->allocated_sen), self::ringgit($i->pivot->written_off_sen),
                    $n === 0 ? self::ringgit($p->difference_sen) : null, $p->requester?->name ?? '', $p->decider->name, $p->decided_at->format('d/m/Y H:i'),
                ]);
            }
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Unconfirmed payments');
        self::row($writer, ['Date', 'Bank description', 'Bank reference', 'Payment (RM)', 'Suggestion', 'Score']);
        foreach (BankTransaction::undecided()->with('pairing.invoices')->orderBy('id')->lazy() as $t) {
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $t->pairing?->invoices->pluck('number')->implode(', ') ?? 'None', $t->pairing?->score]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Waiting for approval');
        self::row($writer, ['Payment date', 'Bank description', 'Bank reference', 'Amount (RM)', 'Invoice no', 'Requested by', 'Time']);
        foreach (Pairing::where('status', 'pending')->with(['transaction', 'invoices', 'requester'])->orderBy('id')->lazy() as $p) {
            $t = $p->transaction;
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $p->invoices->pluck('number')->implode(', '), $p->requester->name, $p->requested_at->format('d/m/Y H:i')]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Set aside');
        self::row($writer, ['Date', 'Bank description', 'Bank reference', 'Amount (RM)', 'Reason', 'Note', 'By', 'Time']);
        foreach (BankTransaction::whereNotNull('set_aside_at')->with('setAsideBy')->orderBy('id')->lazy() as $t) {
            self::row($writer, [self::date($t->date), $t->description, $t->reference, self::ringgit($t->amount_sen),
                $t->set_aside_reason->label(), $t->set_aside_note ?? '', $t->setAsideBy->name, $t->set_aside_at->format('d/m/Y H:i')]);
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Open invoices');
        self::row($writer, ['Invoice no', 'Customer', 'Date', 'Amount (RM)', 'Paid (RM)', 'Closed (RM)', 'Balance (RM)']);
        foreach (Invoice::open()->orderBy('id')->lazy() as $i) {
            self::row($writer, [$i->number, $i->customer, self::date($i->date), self::ringgit($i->amount_sen), self::ringgit($i->paid_sen), self::ringgit($i->written_off_sen), self::ringgit($i->balanceSen())]);
        }

        $writer->close();

        return $path;
    }

    private static function row(Writer $writer, array $values): void
    {
        $cells = array_map(fn ($v) => match (true) {
            // Bank descriptions are written by strangers. StringCell keeps "=HYPERLINK(...)" as text, not a formula.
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

    /** Only for display in Excel. All sums were already done in sen. */
    private static function ringgit(int $sen): float
    {
        return $sen / 100;
    }
}
