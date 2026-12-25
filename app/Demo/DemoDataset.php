<?php

namespace App\Demo;

use App\Support\Money;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Data rekaan dengan jawapan yang diketahui. Semua syarikat dan orang di sini tidak wujud.
 *
 * Seed sama menghasilkan data sama. Bulan 2 dengan seed sama guna pelanggan yang sama,
 * supaya kesan "ingat nama" boleh diukur. $mess = 3 menggandakan tiga kali nama terpotong, salah taip,
 * nombor invois silap dan bayaran dua kali. $fixedFees: setiap pelanggan bayar yuran yang sama setiap kali.
 */
final class DemoDataset
{
    private const WORDS = ['Seri', 'Maju', 'Jaya', 'Cahaya', 'Mutiara', 'Permai', 'Bayu', 'Delima', 'Kencana', 'Warisan', 'Lestari', 'Intan', 'Gemilang', 'Teratai', 'Murni', 'Bestari', 'Harapan', 'Suria', 'Melati', 'Perdana'];

    private const TRADES = ['Kedai Runcit', 'Perabot', 'Elektrik', 'Katering', 'Bengkel', 'Farmasi', 'Percetakan', 'Hardware', 'Butik', 'Bakeri', 'Logistik', 'Alat Tulis'];

    private const SUFFIX = ['Enterprise', 'Sdn Bhd', 'Trading', 'Resources', 'PLT'];

    private const FIRST = ['Aminah', 'Farid', 'Hafiz', 'Siti', 'Zulkifli', 'Mei Ling', 'Kumar', 'Rosnah', 'Wei Jian', 'Priya', 'Azman', 'Nurul', 'Kavitha', 'Boon Keat', 'Haslina', 'Ridzuan'];

    private const LAST = ['Rahman', 'Yusof', 'Tan', 'Raman', 'Ismail', 'Lim', 'Osman', 'Subramaniam', 'Salleh', 'Wong', 'Bakar', 'Harun'];

    private Randomizer $r;

    /** @var list<array{number: string, customer: string, date: string, amount: int}> */
    public array $invoices = [];

    /** @var list<array{date: string, description: string, reference: string, amount: int, truth: list<string>}> */
    public array $transactions = [];

    public function __construct(int $seed, int $month = 1, int $invoiceCount = 120, private readonly int $mess = 1, private readonly bool $fixedFees = false)
    {
        $this->r = new Randomizer(new Mt19937($seed));
        $customers = $this->customers(intdiv($invoiceCount, 3));
        // Pelanggan dijana dahulu, jadi kedua-dua bulan berkongsi senarai yang sama.
        $this->r = new Randomizer(new Mt19937($seed * 1000 + $month));
        $this->build($customers, $month, $invoiceCount);
    }

    private function customers(int $count): array
    {
        $out = [];
        while (count($out) < $count) {
            $name = $this->pick(self::TRADES).' '.$this->pick(self::WORDS).($this->chance(35) ? ' '.$this->pick(self::WORDS) : '').' '.$this->pick(self::SUFFIX);
            $out[$name] ??= ['name' => $name, 'owner' => $this->pick(self::FIRST).' '.$this->pick(self::LAST), 'paysPersonally' => $this->chance(30)];
        }

        return array_values($out);
    }

    private function build(array $customers, int $month, int $count): void
    {
        $start = gmmktime(0, 0, 0, 8 + $month, 1, 2026);
        $open = [];
        for ($i = 0; $i < $count; $i++) {
            $customer = $this->pick($customers);
            // Separuh harga bulat, supaya jumlah yang sama memang berlaku.
            $amount = $this->chance(50) ? $this->r->getInt(2, 60) * 5000 : $this->r->getInt(4500, 480000);
            if ($this->fixedFees) {
                $amount = [15000, 25000, 50000][crc32($customer['name']) % 3];
            }
            $invoice = [
                'number' => 'INV-'.(1000 * $month + $i + 1),
                'customer' => $customer['name'],
                'date' => gmdate('Y-m-d', $start + $this->r->getInt(0, 20) * 86400),
                'amount' => $amount,
            ];
            $this->invoices[] = $invoice;
            $open[$customer['name']]['customer'] = $customer;
            $open[$customer['name']]['invoices'][] = $invoice;
        }

        foreach ($open as ['customer' => $customer, 'invoices' => $invoices]) {
            while ($invoices !== []) {
                $size = count($invoices) > 1 && $this->chance(25) ? min(count($invoices), $this->r->getInt(2, 3)) : 1;
                $group = array_splice($invoices, 0, $size);
                if ($this->chance(12)) {
                    continue; // belum bayar
                }
                $this->pay($customer, $group);
            }
        }

        // Duit masuk yang memang tiada invois.
        for ($i = 0; $i < intdiv($count, 12); $i++) {
            $this->transactions[] = [
                'date' => gmdate('Y-m-d', $start + $this->r->getInt(5, 40) * 86400),
                'description' => $this->pick(['DUITNOW QR ', 'CDM CASH DEPOSIT ', 'IBG ']).strtoupper($this->pick(self::FIRST).' '.$this->pick(self::LAST)),
                'reference' => (string) $this->r->getInt(10000000, 99999999),
                'amount' => $this->chance(50) ? $this->r->getInt(2, 60) * 5000 : $this->r->getInt(1000, 300000),
                'truth' => [],
            ];
        }

        usort($this->transactions, fn ($a, $b) => [$a['date'], $a['reference']] <=> [$b['date'], $b['reference']]);
    }

    private function pay(array $customer, array $group): void
    {
        $total = array_sum(array_column($group, 'amount'));
        $roll = $this->r->getInt(1, 100);
        $amount = match (true) {
            $roll <= 4 => $total - $this->pick([50, 100, 200]),       // caj bank ditolak
            $roll <= 8 => intdiv($total, 2),                          // bayar separuh
            default => $total,
        };

        $payer = strtoupper($customer['paysPersonally'] ? $customer['owner'] : $customer['name']);
        if ($this->chance(30 * $this->mess)) {
            $payer = rtrim(substr($payer, 0, 20)); // bank potong nama
        }
        if ($this->chance(8 * $this->mess) && strlen($payer) > 8) {
            $payer = substr_replace($payer, '', $this->r->getInt(3, strlen($payer) - 2), 1); // salah taip
        }

        $refs = '';
        if ($this->chance(55)) {
            $numbers = array_map(fn ($i) => substr($i['number'], 4), $group);
            if ($this->chance(4 * $this->mess)) {
                $numbers[0] = (string) ((int) $numbers[0] + 1); // pelanggan silap taip nombor invois
            }
            $refs = match ($this->r->getInt(1, 4)) {
                1 => 'INV-'.implode(' INV-', $numbers),
                2 => 'INV'.implode(' ', $numbers),
                3 => 'inv '.implode('/', $numbers),
                4 => implode(' ', $numbers), // nombor sahaja
            };
        }

        $latest = max(array_map(fn ($i) => strtotime($i['date'].' UTC'), $group));
        $payment = [
            'date' => gmdate('Y-m-d', $latest + $this->r->getInt(0, 35) * 86400),
            'description' => trim($this->pick(['IBG ', 'DUITNOW ', 'TRF ', 'FPX ', 'INSTANT TRF ']).$payer.' '.$refs),
            'reference' => (string) $this->r->getInt(10000000, 99999999),
            'amount' => $amount,
            'truth' => array_column($group, 'number'),
        ];
        $this->transactions[] = $payment;

        if ($this->chance(3 * $this->mess)) { // terbayar dua kali
            $this->transactions[] = [
                ...$payment,
                'date' => gmdate('Y-m-d', strtotime($payment['date'].' UTC') + $this->r->getInt(1, 6) * 86400),
                'reference' => (string) $this->r->getInt(10000000, 99999999),
                'truth' => [],
            ];
        }
    }

    public function invoicesCsv(): string
    {
        return self::csv(['No Invois', 'Pelanggan', 'Tarikh', 'Jumlah'], array_map(fn ($i) => [
            $i['number'], $i['customer'], self::dmy($i['date']), substr(Money::format($i['amount']), 2),
        ], $this->invoices));
    }

    public function bankCsv(): string
    {
        $rows = array_map(fn ($t) => [self::dmy($t['date']), $t['description'], $t['reference'], '', substr(Money::format($t['amount']), 2)], $this->transactions);
        // Duit keluar turut ada dalam penyata sebenar, dan mesti dilangkau.
        array_splice($rows, 3, 0, [[$rows[3][0], 'BIL ELEKTRIK', '90000001', '412.35', '']]);
        array_splice($rows, 9, 0, [[$rows[9][0], 'CAJ PERKHIDMATAN', '90000002', '10.00', '']]);

        return self::csv(['Tarikh', 'Keterangan', 'Rujukan', 'Debit', 'Kredit'], $rows);
    }

    private static function dmy(string $date): string
    {
        return implode('/', array_reverse(explode('-', $date)));
    }

    private static function csv(array $header, array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        foreach ([$header, ...$rows] as $row) {
            fputcsv($h, $row, escape: '');
        }
        rewind($h);

        return stream_get_contents($h);
    }

    private function chance(int $percent): bool
    {
        return $this->r->getInt(1, 100) <= $percent;
    }

    private function pick(array $from): mixed
    {
        return $from[$this->r->getInt(0, count($from) - 1)];
    }
}
