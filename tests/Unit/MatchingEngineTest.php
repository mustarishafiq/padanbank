<?php

namespace Tests\Unit;

use App\Matching\Band;
use App\Matching\Bill;
use App\Matching\MatchingEngine;
use App\Matching\Proposal;
use App\Matching\Txn;
use PHPUnit\Framework\TestCase;

class MatchingEngineTest extends TestCase
{
    /** @param list<Bill> $bills */
    private function one(string $description, int $sen, array $bills, array $aliases = [], array $rejected = [], array $settled = []): ?Proposal
    {
        return (new MatchingEngine)->match([new Txn(1, '2026-10-10', $description, $sen)], $bills, $aliases, $rejected, $settled)[1] ?? null;
    }

    private function bill(int $id, int $sen, string $customer = 'Kedai Maju Enterprise', ?string $number = null, string $date = '2026-10-01'): Bill
    {
        return new Bill($id, $number ?? 'INV-'.(1000 + $id), $customer, $date, $sen);
    }

    public function test_invoice_number_and_exact_amount_is_certain(): void
    {
        $p = $this->one('IBG ALI BIN ABU INV1001', 50000, [$this->bill(1, 50000), $this->bill(2, 50000, 'Lain Sdn Bhd')]);
        $this->assertSame([[1], Band::Certain], [$p->billIds, $p->band]);
    }

    public function test_one_payment_covers_two_invoices_with_short_reference(): void
    {
        $p = $this->one('TRF INV1001 1002', 130000, [$this->bill(1, 80000), $this->bill(2, 50000)]);
        $this->assertSame([[1, 2], Band::Certain], [$p->billIds, $p->band]);
    }

    public function test_finds_combination_from_name_alone_but_asks_for_review(): void
    {
        $p = $this->one('IBG KEDAI MAJU', 130000, [$this->bill(1, 80000), $this->bill(2, 50000), $this->bill(3, 70000)]);
        $this->assertSame([[1, 2], Band::Review], [$p->billIds, $p->band]);
    }

    public function test_short_payment_is_never_certain(): void
    {
        $p = $this->one('DUITNOW KEDAI MAJU INV1001', 29900, [$this->bill(1, 30000)], ['KEDAI MAJU' => ['KEDAI MAJU ENTERPRISE']]);
        $this->assertSame([-100, Band::Review], [$p->differenceSen, $p->band]);
    }

    public function test_confirmed_name_turns_unknown_payer_certain(): void
    {
        $bills = [$this->bill(1, 50000)];
        $this->assertNull($this->one('IBG SITI ROSNAH', 50000, $bills));
        $p = $this->one('IBG SITI ROSNAH', 50000, $bills, ['SITI ROSNAH' => ['KEDAI MAJU ENTERPRISE']]);
        $this->assertSame(Band::Certain, $p->band);
    }

    public function test_similar_company_name_is_not_treated_as_the_remembered_one(): void
    {
        $p = $this->one('IBG SITI', 50000, [$this->bill(1, 50000, 'Kedai Maju Trading')], ['SITI' => ['KEDAI MAJU ENTERPRISE']]);
        $this->assertNull($p);
    }

    public function test_two_equal_candidates_need_a_human(): void
    {
        $p = $this->one('IBG SITI', 50000, [$this->bill(1, 50000), $this->bill(2, 50000)], ['SITI' => ['KEDAI MAJU ENTERPRISE']]);
        $this->assertSame(Band::Review, $p->band);
    }

    public function test_one_invoice_is_never_offered_to_two_payments(): void
    {
        $txns = [new Txn(1, '2026-10-10', 'KEDAI MAJU INV1001', 50000), new Txn(2, '2026-10-11', 'KEDAI MAJU INV1001', 50000)];
        $result = (new MatchingEngine)->match($txns, [$this->bill(1, 50000)]);
        $this->assertCount(1, $result);
        $this->assertSame(Band::Review, reset($result)->band);
    }

    public function test_reference_to_a_paid_invoice_blocks_certainty(): void
    {
        $aliases = ['SITI' => ['KEDAI MAJU ENTERPRISE']];
        $p = $this->one('IBG SITI INV0900', 50000, [$this->bill(1, 50000)], $aliases, settled: ['INV-0900']);
        $this->assertSame(Band::Review, $p->band);
        $this->assertStringContainsString('double payment', implode(' ', array_column($p->reasons, 'label')));
    }

    public function test_rejected_pair_is_not_suggested_again(): void
    {
        $this->assertNull($this->one('IBG INV1001', 50000, [$this->bill(1, 50000)], rejected: [1 => ['1']]));
    }

    public function test_longer_invoice_number_is_not_confused_with_shorter(): void
    {
        $p = $this->one('IBG INV10011', 50000, [$this->bill(1, 50000), $this->bill(2, 50000, 'Lain', 'INV-10011')]);
        $this->assertSame([2], $p->billIds);
    }

    public function test_result_does_not_depend_on_input_order(): void
    {
        $bills = [$this->bill(1, 50000), $this->bill(2, 50000), $this->bill(3, 80000)];
        $this->assertEquals($this->one('KEDAI MAJU', 50000, $bills), $this->one('KEDAI MAJU', 50000, array_reverse($bills)));
    }
}
