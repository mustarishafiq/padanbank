<?php

namespace App\Http\Controllers;

use App\Models\Import;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Angka untuk halaman Ringkasan. Semua jumlah dikira oleh PostgreSQL dalam sen. */
class DashboardController extends Controller
{
    private const ALWAYS = ['from' => '1900-01-01', 'to' => '2999-12-31'];

    private const STATUSES = ['sah', 'hijau', 'tunggu', 'kuning', 'merah'];

    /** Setiap bayaran dengan satu status semasa. */
    private const PAYMENTS = "
        SELECT t.date, t.amount_sen, CASE WHEN p.status = 'confirmed' THEN 'sah' WHEN p.status = 'pending' THEN 'tunggu' ELSE COALESCE(p.band, 'merah') END AS status
        FROM bank_transactions t
        LEFT JOIN pairings p ON p.bank_transaction_id = t.id AND p.status IN ('suggested', 'pending', 'confirmed')
        WHERE t.set_aside_at IS NULL AND t.date BETWEEN :from AND :to";

    public function __invoke(Request $request): Response
    {
        $months = DB::table(DB::raw('(SELECT date FROM bank_transactions UNION ALL SELECT date FROM invoices) d'))
            ->selectRaw("DISTINCT to_char(date, 'YYYY-MM') AS month")->orderBy('month')->pluck('month')->all();
        $month = in_array($request->query('bulan'), $months, true) ? $request->query('bulan') : null;
        $range = $month
            ? ['from' => "{$month}-01", 'to' => date('Y-m-t', strtotime("{$month}-01"))]
            : self::ALWAYS;

        return Inertia::render('Dashboard', [
            'months' => $months,
            'month' => $month,
            'working' => fn () => Import::whereIn('status', ['queued', 'reading', 'matching'])->exists(),
            'flow' => fn () => self::flow($range),
            'aside' => fn () => DB::selectOne('SELECT count(*) AS count, COALESCE(sum(amount_sen), 0)::bigint AS sen FROM bank_transactions WHERE set_aside_at IS NOT NULL AND date BETWEEN :from AND :to', $range),
            'incoming' => fn () => $this->incoming($range, $month ? 1 : count($months)),
            'collection' => fn () => $this->collection($range),
            'aging' => fn () => $this->aging($range),
            'debtors' => fn () => $this->debtors($range),
            'invoices' => fn () => $this->invoices($range),
        ]);
    }

    /** Duit masuk ikut status, untuk syarikat semasa. */
    public static function flow(array $range = self::ALWAYS): array
    {
        $rows = collect(DB::select('SELECT status, count(*) AS count, sum(amount_sen)::bigint AS sen FROM ('.self::PAYMENTS.') x GROUP BY status', $range))->keyBy('status');

        return collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => ['count' => $rows[$s]->count ?? 0, 'sen' => $rows[$s]->sen ?? 0]])->all();
    }

    /** Duit masuk ikut minggu, atau ikut bulan kalau tempohnya panjang. Minggu tanpa bayaran kekal sebagai sifar. */
    private function incoming(array $range, int $months): array
    {
        $unit = $months > 5 ? 'month' : 'week';
        $sums = implode(', ', array_map(fn ($s) => "COALESCE(sum(amount_sen) FILTER (WHERE status = '{$s}'), 0)::bigint AS {$s}", self::STATUSES));
        $rows = DB::select('
            WITH pay AS ('.self::PAYMENTS."), bucket AS (
                SELECT generate_series(date_trunc('{$unit}', min(date)::timestamp), date_trunc('{$unit}', max(date)::timestamp), '1 {$unit}')::date AS start FROM pay
            )
            SELECT bucket.start::text AS start, {$sums}
            FROM bucket LEFT JOIN pay ON date_trunc('{$unit}', pay.date::timestamp)::date = bucket.start
            GROUP BY bucket.start ORDER BY bucket.start", $range);

        return ['unit' => $unit, 'rows' => $rows];
    }

    /** Jumlah terkumpul: invois yang dikeluarkan, dan bayaran yang dah disahkan untuk invois itu. */
    private function collection(array $range): array
    {
        return DB::select("
            WITH inv AS (SELECT id, date, amount_sen FROM invoices WHERE date BETWEEN :from AND :to),
            event AS (
                SELECT date, amount_sen AS billed, 0::bigint AS paid, 0::bigint AS closed FROM inv
                UNION ALL
                SELECT GREATEST(t.date, inv.date), 0, ip.allocated_sen, ip.written_off_sen
                FROM inv JOIN invoice_pairing ip ON ip.invoice_id = inv.id
                JOIN pairings p ON p.id = ip.pairing_id AND p.status = 'confirmed'
                JOIN bank_transactions t ON t.id = p.bank_transaction_id
            ),
            daily AS (SELECT date, sum(billed) AS billed, sum(paid) AS paid, sum(closed) AS closed FROM event GROUP BY date)
            SELECT date::text AS date, (sum(billed) OVER (ORDER BY date))::bigint AS billed, (sum(paid) OVER (ORDER BY date))::bigint AS paid,
                   (sum(billed - paid - closed) OVER (ORDER BY date))::bigint AS balance
            FROM daily ORDER BY date", $range);
    }

    /** Umur dikira setakat tarikh terakhir dalam data. Bayaran selepas tarikh itu memang belum diketahui. */
    private function aging(array $range): array
    {
        $asOf = DB::scalar('SELECT GREATEST((SELECT max(date) FROM bank_transactions), (SELECT max(date) FROM invoices))::text');
        $row = DB::selectOne('
            SELECT COALESCE(sum(sen) FILTER (WHERE days <= 30), 0)::bigint AS d30,
                   COALESCE(sum(sen) FILTER (WHERE days BETWEEN 31 AND 60), 0)::bigint AS d60,
                   COALESCE(sum(sen) FILTER (WHERE days BETWEEN 61 AND 90), 0)::bigint AS d90,
                   COALESCE(sum(sen) FILTER (WHERE days > 90), 0)::bigint AS older
            FROM (SELECT balance_sen AS sen, :asof::date - date AS days FROM invoices WHERE balance_sen > 0 AND date BETWEEN :from AND :to) x',
            [...$range, 'asof' => $asOf]);

        return ['as_of' => $asOf, 'buckets' => [
            ['label' => '0-30 hari', 'sen' => $row->d30], ['label' => '31-60 hari', 'sen' => $row->d60],
            ['label' => '61-90 hari', 'sen' => $row->d90], ['label' => 'Lebih 90 hari', 'sen' => $row->older],
        ]];
    }

    private function debtors(array $range): array
    {
        return DB::select('
            SELECT customer, sum(balance_sen)::bigint AS sen, count(*) AS count
            FROM invoices WHERE balance_sen > 0 AND date BETWEEN :from AND :to
            GROUP BY customer ORDER BY sen DESC, customer LIMIT 6', $range);
    }

    private function invoices(array $range): array
    {
        $row = DB::selectOne('SELECT COALESCE(sum(amount_sen), 0)::bigint AS billed, COALESCE(sum(paid_sen), 0)::bigint AS paid, COALESCE(sum(balance_sen), 0)::bigint AS balance, count(*) FILTER (WHERE balance_sen > 0) AS open FROM invoices WHERE date BETWEEN :from AND :to', $range);
        $days = DB::scalar("
            SELECT round(avg(t.date - i.date))::int FROM pairings p
            JOIN bank_transactions t ON t.id = p.bank_transaction_id
            JOIN invoice_pairing ip ON ip.pairing_id = p.id JOIN invoices i ON i.id = ip.invoice_id
            WHERE p.status = 'confirmed' AND i.date BETWEEN :from AND :to", $range);

        return ['billed' => $row->billed, 'paid' => $row->paid, 'balance' => $row->balance, 'open' => $row->open, 'days_to_pay' => $days];
    }
}
