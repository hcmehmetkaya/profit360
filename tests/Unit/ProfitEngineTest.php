<?php
declare(strict_types=1);

namespace Profit360\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Profit360\Modules\ProfitEngine\ProfitEngine;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Finansal doğrulama testleri. Beklenen değerler elle hesaplanmıştır (yorumlarda formül).
 * Tutarlar kuruş: 60000 = 600,00 ₺.
 */
final class ProfitEngineTest extends TestCase
{
    private ProfitEngine $e;
    protected function setUp(): void { $this->e = new ProfitEngine(); }

    private function order(array $lines, array $over = []): array
    {
        return array_replace_recursive([
            'order' => ['id' => 1, 'order_number' => 'T-1', 'order_date' => '2026-11-01 10:00:00', 'status' => 'DELIVERED', 'package_count' => 1],
            'lines' => $lines,
            'costs' => [],
            'transactions' => [],
            'rules' => ['today' => '2026-11-30'],
        ], $over);
    }
    private function line(array $o = []): array
    {
        return array_replace(['id' => 'L1', 'sku' => 'SKU1', 'barcode' => 'B1', 'product_id' => 10, 'qty' => 1, 'unit_price' => 25000,
            'seller_discount' => 0, 'marketplace_discount' => 0, 'vat_bp' => 2000, 'cancelled_qty' => 0, 'returned_qty' => 0], $o);
    }

    public function testActualSettlementReconciled(): void
    {
        $in = $this->order([$this->line(['qty' => 2, 'unit_price' => 60000, 'seller_discount' => 10000])], [
            'costs' => ['L1' => ['unit_cost' => 20000, 'cost_version_id' => 5]],
            'transactions' => [
                ['id' => 't1', 'type' => TxType::SALE, 'amount' => 110000, 'barcode' => 'B1', 'payment_date' => '2026-11-20', 'paid' => true],
                ['id' => 't2', 'type' => TxType::COMMISSION, 'amount' => -11000, 'barcode' => 'B1', 'payment_date' => '2026-11-20', 'paid' => true],
                ['id' => 't3', 'type' => TxType::SHIPPING, 'amount' => -6000, 'payment_date' => '2026-11-20', 'paid' => true],
                ['id' => 't4', 'type' => TxType::SERVICE_FEE, 'amount' => -1200, 'payment_date' => '2026-11-20', 'paid' => true],
                ['id' => 'p1', 'type' => TxType::PAYMENT, 'amount' => 91800, 'payment_date' => '2026-11-20', 'paid' => true],
            ],
        ]);
        $r = $this->e->calculate($in);
        $t = $r['totals'];
        $this->assertSame(120000, $t['gross_sales']);
        $this->assertSame(110000, $t['sales_incl_vat']);          // 120000 − 10000 satıcı indirimi
        $this->assertSame(91667, $t['net_sales']);                // 110000 / 1,20 = 91666,67 → 91667
        $this->assertSame(18333, $t['output_vat']);
        $this->assertSame(40000, $t['product_cost']);             // 2 × 20000
        $this->assertSame(9167, $t['commission']);                // 11000 / 1,20
        $this->assertSame(5000, $t['shipping']);                  // 6000 / 1,20
        $this->assertSame(1000, $t['service_fee']);               // 1200 / 1,20
        $this->assertSame(55167, $t['total_cost']);
        $this->assertSame(36500, $t['contribution_profit']);      // 91667 − 55167
        $this->assertSame(3982, $t['contribution_margin_bp']);    // 36500 / 91667 = %39,82
        $this->assertSame(91800, $t['expected_payout']);          // 110000 − 11000 − 6000 − 1200
        $this->assertSame(0, $t['payout_difference']);
        $this->assertSame(ProfitEngine::RECONCILED, $r['status']);
        $this->assertSame([], $r['flags']);
        $this->assertSame(5, $r['lines'][0]['cost_version_id']);
        // izlenebilirlik: her gerçek gider hareketinin izi var
        $refs = array_merge(...array_column($r['trace'], 'refs'));
        foreach (['t2', 't3', 't4'] as $id) $this->assertContains($id, $refs);
    }

    public function testMissingCostIsNeverZero(): void
    {
        $r = $this->e->calculate($this->order([$this->line()], ['rules' => ['commission_bp' => 2000, 'shipping_estimate' => 0, 'service_fee_estimate' => 0]]));
        $this->assertSame(ProfitEngine::INCOMPLETE, $r['status']);
        $this->assertNull($r['totals']['contribution_profit']);
        $this->assertNull($r['totals']['product_cost']);
        $this->assertContains('cost:SKU1', $r['missing']);
    }

    public function testEstimatedFromRules(): void
    {
        $r = $this->e->calculate($this->order([$this->line()], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'rules' => ['commission_bp' => 2150, 'shipping_estimate' => 4800, 'service_fee_estimate' => 1000],
        ]));
        $t = $r['totals'];
        $this->assertSame(ProfitEngine::ESTIMATED, $r['status']);
        $this->assertSame(20833, $t['net_sales']);                // 25000 / 1,2
        $this->assertSame(4479, $t['commission']);                // 25000 × %21,5 = 5375 → /1,2 = 4479,17
        $this->assertSame(4000, $t['shipping']);                  // 4800 / 1,2
        $this->assertSame(833, $t['service_fee']);                // 1000 / 1,2
        $this->assertSame(1521, $t['contribution_profit']);       // 20833 − (10000 + 4479 + 4000 + 833)
        $this->assertSame(25000 - 5375 - 4800 - 1000, $t['expected_payout']);  // tahmini hakediş KDV dahil
        $this->assertSame('estimated', $r['expected_payout_basis']);
    }

    public function testPartialReturnNotResellable(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['qty' => 2, 'unit_price' => 10000, 'returned_qty' => 1, 'return_resellable' => false])], [
            'costs' => ['L1' => ['unit_cost' => 4000]],
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'return_shipping_estimate' => 3600, 'service_fee_estimate' => 0],
        ]));
        $t = $r['totals'];
        $this->assertSame(10000, $t['sales_incl_vat']);           // yalnız elde kalan 1 adet
        $this->assertSame(8333, $t['net_sales']);
        $this->assertSame(1667, $t['commission']);                // 10000 × %20 = 2000 → /1,2
        $this->assertSame(3000, $t['shipping']);
        $this->assertSame(4000, $t['product_cost']);              // yalnız satılan adet
        $this->assertSame(7000, $t['return_cost']);               // iade kargosu 3000 + zarar yazılan maliyet 4000
        $this->assertSame(-7334, $t['contribution_profit']);      // 8333 − (4000 + 1667 + 3000 + 7000)
        $this->assertSame(1, $t['units_returned']);
    }

    public function testReturnResellableHasNoCostLoss(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['qty' => 1, 'unit_price' => 12000, 'returned_qty' => 1, 'return_resellable' => true])], [
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'return_shipping_estimate' => 3600, 'service_fee_estimate' => 0],
        ]));
        // maliyet tanımsız ama ürün stoğa döndü: maliyet gerekmez, sipariş eksik verili sayılmaz
        $t = $r['totals'];
        $this->assertNotSame(ProfitEngine::INCOMPLETE, $r['status']);
        $this->assertSame(0, $t['net_sales']);
        $this->assertSame(0, $t['commission']);                   // satış kalmadı → komisyon tahmini yok
        $this->assertSame(3000, $t['shipping']);
        $this->assertSame(3000, $t['return_cost']);
        $this->assertSame(-6000, $t['contribution_profit']);
    }

    public function testFullCancellationBeforeShipment(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['cancelled_qty' => 1])], [
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 1000],
        ]));
        $t = $r['totals'];
        $this->assertSame(0, $t['net_sales']);
        $this->assertSame(0, $t['shipping']);
        $this->assertSame(0, $t['total_cost']);
        $this->assertSame(0, $t['contribution_profit']);
        $this->assertSame(1, $t['units_cancelled']);
        $this->assertNotSame(ProfitEngine::INCOMPLETE, $r['status']);
    }

    public function testWithholdingIsNotAnExpense(): void
    {
        $base = $this->order([$this->line()], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'transactions' => [
                ['id' => 's', 'type' => TxType::SALE, 'amount' => 25000],
                ['id' => 'c', 'type' => TxType::COMMISSION, 'amount' => -5000],
                ['id' => 'k', 'type' => TxType::SHIPPING, 'amount' => -4800],
                ['id' => 'h', 'type' => TxType::SERVICE_FEE, 'amount' => -1000],
            ],
        ]);
        $a = $this->e->calculate($base);
        $base['transactions'][] = ['id' => 'w', 'type' => TxType::WITHHOLDING, 'amount' => -208];
        $b = $this->e->calculate($base);
        $this->assertSame($a['totals']['contribution_profit'], $b['totals']['contribution_profit']);
        $this->assertSame(208, $b['totals']['withholding']);
        $this->assertSame($a['totals']['expected_payout'] - 208, $b['totals']['expected_payout']);  // nakit etkisi var, kâr etkisi yok
    }

    public function testPayoutMismatchIsFlaggedNotAccused(): void
    {
        $r = $this->e->calculate($this->order([$this->line()], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'transactions' => [
                ['id' => 's', 'type' => TxType::SALE, 'amount' => 25000, 'paid' => true],
                ['id' => 'c', 'type' => TxType::COMMISSION, 'amount' => -5000, 'paid' => true],
                ['id' => 'k', 'type' => TxType::SHIPPING, 'amount' => -4800, 'paid' => true],
                ['id' => 'h', 'type' => TxType::SERVICE_FEE, 'amount' => -1000, 'paid' => true],
                ['id' => 'p', 'type' => TxType::PAYMENT, 'amount' => 13000, 'paid' => true],
            ],
        ]));
        $this->assertSame(ProfitEngine::FINALIZED, $r['status']);
        $this->assertContains('payout_mismatch', $r['flags']);
        $this->assertSame(13000 - 14200, $r['totals']['payout_difference']);
    }

    /** HİKWO gerçek siparişi 11867858679 (Trendyol): satıcı kuponu kalemde yok, hakedişte "Kupon −10,00" olarak geliyor. */
    public function testSettledRevenueIncludesSellerCouponFromSettlement(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['unit_price' => 27400, 'seller_discount' => 1370])], [
            'costs' => ['L1' => ['unit_cost' => 7500]],
            'transactions' => [
                ['id' => 's', 'type' => TxType::SALE, 'amount' => 27400, 'barcode' => 'B1'],
                ['id' => 'c', 'type' => TxType::COMMISSION, 'amount' => -5006, 'barcode' => 'B1'],
                ['id' => 'd', 'type' => TxType::DISCOUNT, 'amount' => -1370],
                ['id' => 'k', 'type' => TxType::COUPON, 'amount' => -1000],
            ],
            'rules' => ['shipping_estimate' => 7500, 'service_fee_estimate' => 1400],
        ]));
        $t = $r['totals'];
        $this->assertSame(25030, $t['sales_incl_vat']);           // 27400 − 1370 − 1000
        $this->assertSame(20858, $t['net_sales']);                // 25030 / 1,2 = 20858,33
        $this->assertSame(2370, $t['seller_discount']);           // 13,70 indirim + 10,00 kupon
        $this->assertNotContains('revenue_mismatch', $r['flags']);
        $this->assertContains('settled_revenue', array_column($r['trace'], 'component'));
        $this->assertSame(4172, $t['commission']);                // gerçek komisyon 50,06 KDV dahil → 41,72
        // 20858 − 7500 − 4172 − 6250 (kargo) − 1167 (hizmet) = 1769
        $this->assertSame(1769, $t['contribution_profit']);
    }

    public function testLargeSettlementRevenueGapIsFlaggedNotApplied(): void
    {
        $r = $this->e->calculate($this->order([$this->line()], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'transactions' => [
                ['id' => 's', 'type' => TxType::SALE, 'amount' => 10000],
                ['id' => 'c', 'type' => TxType::COMMISSION, 'amount' => -5000],
                ['id' => 'k', 'type' => TxType::SHIPPING, 'amount' => -4800],
                ['id' => 'h', 'type' => TxType::SERVICE_FEE, 'amount' => -1000],
            ],
        ]));
        $this->assertContains('revenue_mismatch', $r['flags']);
        $this->assertSame(25000, $r['totals']['sales_incl_vat'], '%60 fark otomatik uygulanmaz');
    }

    public function testMarketplaceFundedDiscountDoesNotReduceSellerRevenue(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['marketplace_discount' => 3000])], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 0, 'service_fee_estimate' => 0],
        ]));
        $this->assertSame(25000, $r['totals']['sales_incl_vat']);
        $this->assertSame(5000, Money25000Commission::incl($r));
    }

    public function testUnclassifiedDeductionFlaggedForReview(): void
    {
        $r = $this->e->calculate($this->order([$this->line()], [
            'costs' => ['L1' => ['unit_cost' => 10000]],
            'transactions' => [
                ['id' => 'c', 'type' => TxType::COMMISSION, 'amount' => -5000],
                ['id' => 'k', 'type' => TxType::SHIPPING, 'amount' => -4800],
                ['id' => 'h', 'type' => TxType::SERVICE_FEE, 'amount' => -1000],
                ['id' => 'x', 'type' => TxType::OTHER_DEDUCTION, 'amount' => -1200, 'description' => 'Açıklamasız kesinti'],
            ],
        ]));
        $this->assertContains('unclassified_deduction', $r['flags']);
        $this->assertSame(1000, $r['totals']['other_direct']);
    }

    public function testMultiLineAllocationLosesNoKurus(): void
    {
        $r = $this->e->calculate($this->order([
            $this->line(['id' => 'A', 'barcode' => 'BA', 'unit_price' => 10001]),
            $this->line(['id' => 'B', 'barcode' => 'BB', 'unit_price' => 20003]),
            $this->line(['id' => 'C', 'barcode' => 'BC', 'unit_price' => 3337]),
        ], [
            'costs' => ['A' => ['unit_cost' => 1], 'B' => ['unit_cost' => 1], 'C' => ['unit_cost' => 1]],
            'transactions' => [['id' => 'k', 'type' => TxType::SHIPPING, 'amount' => -7777, 'vat_included' => false]],
            'rules' => ['commission_bp' => 1500, 'service_fee_estimate' => 0],
        ]));
        $this->assertSame(7777, array_sum(array_column($r['lines'], 'shipping')));
        $this->assertSame($r['totals']['contribution_profit'], array_sum(array_column($r['lines'], 'contribution_profit')));
    }

    public function testDeterministicAndVersioned(): void
    {
        $in = $this->order([$this->line()], ['costs' => ['L1' => ['unit_cost' => 10000]], 'rules' => ['commission_bp' => 2150, 'shipping_estimate' => 4800, 'service_fee_estimate' => 1000]]);
        $this->assertSame($this->e->calculate($in), $this->e->calculate($in));
        $this->assertSame(ProfitEngine::VERSION, $this->e->calculate($in)['engine_version']);
    }

    public function testAggregateExcludesIncompleteFromProfit(): void
    {
        $ok = $this->e->calculate($this->order([$this->line()], ['costs' => ['L1' => ['unit_cost' => 10000]], 'rules' => ['commission_bp' => 2150, 'shipping_estimate' => 4800, 'service_fee_estimate' => 1000]]));
        $bad = $this->e->calculate($this->order([$this->line()], ['rules' => ['commission_bp' => 2150, 'shipping_estimate' => 4800, 'service_fee_estimate' => 1000]]));
        $a = ProfitEngine::aggregate([$ok, $bad]);
        $this->assertSame(2, $a['orders']);
        $this->assertSame(1, $a['incomplete_orders']);
        $this->assertSame(1521, $a['contribution_profit']);
        $this->assertSame(Money25000Commission::bp(1521, 20833), $a['contribution_margin_bp']);
    }

    /** Gerçek veri hatası (2026-12-01): tanınmayan "Satış" hakedişi OTHER_CREDIT olarak geldi ve kârı şişirdi. Artık kâra girmez. */
    public function testUnreviewedUnclassifiedCreditNeverIncreasesProfit(): void
    {
        $base = $this->order([$this->line()], ['costs' => ['L1' => ['unit_cost' => 10000]], 'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 4800, 'service_fee_estimate' => 1000]]);
        $a = $this->e->calculate($base);
        $base['transactions'][] = ['id' => 'x', 'type' => TxType::OTHER_CREDIT, 'amount' => 27400, 'needs_review' => true, 'description' => 'Satış'];
        $b = $this->e->calculate($base);
        $this->assertSame($a['totals']['contribution_profit'], $b['totals']['contribution_profit']);
        $this->assertContains('unclassified_credit_excluded', $b['flags']);
        // incelenip onaylanan alacak kâra girer
        $base['transactions'][0]['needs_review'] = false; $base['transactions'][0]['amount'] = 1200;
        $c = $this->e->calculate($base);
        $this->assertSame($a['totals']['contribution_profit'] + 1000, $c['totals']['contribution_profit']);
    }

    /** Sipariş 11867290381: kupon kalemde var (indirim 23,70), hakedişe henüz düşmedi → gelir 250,30'da kalır, 260,30'a çıkmaz. */
    public function testSettlementWithoutCouponDoesNotRaiseRevenue(): void
    {
        $r = $this->e->calculate($this->order([$this->line(['unit_price' => 27400, 'seller_discount' => 2370])], [
            'costs' => ['L1' => ['unit_cost' => 9000]],
            'transactions' => [
                ['id' => 's', 'type' => TxType::SALE, 'amount' => 27400, 'barcode' => 'B1'],
                ['id' => 'c1', 'type' => TxType::COMMISSION, 'amount' => -4932, 'barcode' => 'B1'],
                ['id' => 'd', 'type' => TxType::DISCOUNT, 'amount' => -1370, 'barcode' => 'B1'],
                ['id' => 'c2', 'type' => TxType::COMMISSION, 'amount' => 247, 'barcode' => 'B1'],
            ],
            'rules' => ['shipping_estimate' => 9049, 'service_fee_estimate' => 1319, 'packaging_per_order' => 1500],
        ]));
        $t = $r['totals'];
        $this->assertSame(25030, $t['sales_incl_vat']);
        $this->assertSame(20858, $t['net_sales']);
        $this->assertContains('settlement_revenue_pending', $r['flags']);
        $this->assertNotContains('revenue_mismatch', $r['flags']);
        $this->assertSame(3904, $t['commission']);       // 49,32 − 2,47 = 46,85 → 39,04 (kuponun 1,80 komisyon iadesi hakedişle gelecek)
        // beklenen hakediş: gerçekleşen (274 − 13,70 − 49,32 + 2,47 = 213,45) − henüz kesilmemiş kargo 90,49 − hizmet 13,19 = 109,77
        $this->assertSame(10977, $t['expected_payout']);
        $this->assertSame('partial', $r['expected_payout_basis']);
    }
}

/** küçük test yardımcıları */
final class Money25000Commission
{
    public static function incl(array $r): int { return \Profit360\Core\Money::incVat($r['totals']['commission'], 2000); }
    public static function bp(int $a, int $b): int { return \Profit360\Core\Money::ratioBp($a, $b); }
}
