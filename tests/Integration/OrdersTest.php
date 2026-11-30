<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Core\Tenant;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Sipariş listesi toplamları (eksik veri hariç), kârlılık kovaları, detay izi, iade düzeltmesi, dışa aktarma, izolasyon. */
final class OrdersTest extends ApiTestCase
{
    use SeedsCommerce;

    private function setUpCompany(string $email): array
    {
        $s = $this->browser();
        $c = $this->register($s, $email, 'Sipariş Firma');
        $ids = $this->inTenant($c['company_id'], function (Db $db) {
            $sid = $this->seedStore($db, ['rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 0, 'return_shipping_estimate' => 3600]]);
            $d = '2026-11-10 12:00:00';
            // net 25000, komisyon 5000, kargo 3000 → kâr = 17000 − maliyet
            $healthy = $this->seedOrder($db, $sid, 'H-1', $d, [[$this->seedProduct($db, 'HEALTHY', 5000), 1, 30000]]);   // 12000 → %48
            $low = $this->seedOrder($db, $sid, 'L-1', $d, [[$this->seedProduct($db, 'LOW', 15000), 1, 30000]]);          // 2000 → %8
            $loss = $this->seedOrder($db, $sid, 'X-1', $d, [[$this->seedProduct($db, 'LOSS', 40000), 1, 30000]]);        // −23000
            $missing = $this->seedOrder($db, $sid, 'M-1', $d, [[$this->seedProduct($db, 'NOCOST'), 2, 30000]]);          // INCOMPLETE
            $uncalc = $this->seedOrder($db, $sid, 'U-1', '2026-11-11 09:00:00', [[null, 1, 10000]]);                     // hiç hesaplanmadı
            (new ProfitService($db))->recalculateOrders([$healthy, $low, $loss, $missing]);
            $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'test', 'external_id' => 'c1', 'type' => 'COMMISSION', 'raw_type' => 'Komisyon Faturası', 'amount' => -6000,
                'order_number' => 'H-1', 'order_id' => $healthy, 'tx_date' => '2026-11-12 00:00:00', 'created_at' => $d, 'updated_at' => $d]);
            return compact('sid', 'healthy', 'low', 'loss', 'missing', 'uncalc');
        });
        return [$s, $c, $ids];
    }

    public function testListTotalsExcludeIncompleteAndBucketsFollowThreshold(): void
    {
        [$s, $c, $ids] = $this->setUpCompany('ord1@test.test');
        [$st, $j] = $this->call($s, 'GET', '/api/v1/orders');
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(5, $j['meta']['total']);
        $t = $j['meta']['totals'];
        $this->assertSame(3, $t['complete_orders']);
        $this->assertSame(1, $t['incomplete_orders']);
        $this->assertSame(1, $t['uncalculated_orders']);
        $this->assertSame(1, $t['loss_orders']);
        $this->assertSame('750.00', $t['net_sales'], 'yalnız 3 tam sipariş: 3 × 250');
        $this->assertSame('600.00', $t['product_cost']);
        $this->assertSame('-90.00', $t['contribution_profit']);   // 120 + 20 − 230
        $this->assertSame('-12.00', $t['margin_pct']);
        $this->assertSame('10.00', $j['meta']['low_margin_threshold_pct']);

        $rows = array_column($j['data'], null, 'order_number');
        $this->assertSame('U-1', $j['data'][0]['order_number'], 'varsayılan sıralama: tarih azalan');
        $this->assertSame('healthy', $rows['H-1']['profitability']);
        $this->assertSame('48.00', $rows['H-1']['margin_pct']);
        $this->assertSame('low', $rows['L-1']['profitability']);
        $this->assertSame('loss', $rows['X-1']['profitability']);
        $this->assertSame('missing', $rows['M-1']['profitability']);
        $this->assertNull($rows['M-1']['contribution_profit']);
        $this->assertNull($rows['M-1']['margin_pct']);
        $this->assertNull($rows['M-1']['product_cost']);
        $this->assertSame('500.00', $rows['M-1']['net_sales'], 'bilinen alanlar yine gösterilir');
        $this->assertSame('Eksik verili', $rows['M-1']['profit_status_label']);
        $this->assertNull($rows['U-1']['net_sales']);
        $this->assertSame('Hesaplanmadı', $rows['U-1']['profit_status_label']);
        $this->assertSame(2, $rows['M-1']['item_count']);
        $this->assertSame('NOCOST', $rows['M-1']['items'][0]['sku']);
        $this->assertSame('Teslim edildi', $rows['H-1']['status_label']);
        $this->assertSame('120.00', $rows['H-1']['contribution_profit']);
        $this->assertSame('0.00', $rows['H-1']['other_costs']);

        foreach (['loss' => ['X-1'], 'low' => ['L-1'], 'healthy' => ['H-1'], 'missing' => ['M-1', 'U-1']] as $b => $exp) {
            [$st, $j] = $this->call($s, 'GET', '/api/v1/orders', ['profitability' => $b, 'sort' => 'order_number', 'dir' => 'asc']);
            $this->assertSame(200, $st);
            $this->assertSame($exp, array_column($j['data'], 'order_number'), $b);
        }
        [$st, $j] = $this->call($s, 'GET', '/api/v1/orders', ['profitability' => 'missing']);
        $this->assertNull($j['meta']['totals']['contribution_profit'], 'tam sipariş yoksa kâr toplamı bilinmiyor');
        [$st] = $this->call($s, 'GET', '/api/v1/orders', ['profitability' => 'mor']);
        $this->assertSame(422, $st);

        // eşik %5 → %8 marjlı sipariş sağlıklı
        $this->inTenant($c['company_id'], fn() => Tenant::setSetting('alert_settings', ['low_margin_threshold_bp' => 500]));
        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['profitability' => 'healthy', 'sort' => 'order_number', 'dir' => 'asc']);
        $this->assertSame(['H-1', 'L-1'], array_column($j['data'], 'order_number'));

        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['profit_status' => 'INCOMPLETE']);
        $this->assertSame(['M-1'], array_column($j['data'], 'order_number'));
        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['q' => 'LOSS']);
        $this->assertSame(['X-1'], array_column($j['data'], 'order_number'));
        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['date_from' => '2026-11-11', 'date_to' => '2026-11-11']);
        $this->assertSame(['U-1'], array_column($j['data'], 'order_number'));
        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['sort' => 'contribution_profit', 'dir' => 'asc']);
        $this->assertSame(['X-1', 'L-1', 'H-1'], array_slice(array_column($j['data'], 'order_number'), 0, 3));
        [, $j] = $this->call($s, 'GET', '/api/v1/orders', ['store_id' => '999']);
        $this->assertSame(0, $j['meta']['total']);
    }

    public function testDetailTraceTransactionsRecalculateAndReturnCorrection(): void
    {
        [$s, $c, $ids] = $this->setUpCompany('ord2@test.test');
        $id = $ids['healthy'];
        [$st, $j] = $this->call($s, 'GET', "/api/v1/orders/$id");
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame('H-1', $j['order']['order_number']);
        $this->assertSame('ESTIMATED', $j['profit']['status']);
        $comp = array_column($j['profit']['trace'], 'component_label', 'component');
        $this->assertSame('Komisyon', $comp['commission']);
        $this->assertSame('Kargo', $comp['shipping']);
        $this->assertSame('estimated', $j['profit']['trace'][0]['basis']);
        $this->assertSame('120.00', $j['profit']['totals']['contribution_profit']);
        $this->assertSame('50.00', $j['lines'][0]['profit']['unit_cost']);
        $this->assertSame('Komisyon', $j['transactions'][0]['type_label']);
        $this->assertSame('-60.00', $j['transactions'][0]['amount']);
        $this->assertCount(1, $j['profit']['history']);

        // gerçek komisyon hareketi bağlandı → yeniden hesap (komisyon gerçek; kargo hâlâ tahmini)
        [$st, $j] = $this->call($s, 'POST', "/api/v1/orders/$id/recalculate");
        $this->assertSame(200, $st);
        $this->assertTrue($j['recalculated']);
        $this->assertSame('actual', array_column($j['profit']['trace'], 'basis', 'component')['commission']);
        $this->assertCount(2, $j['profit']['history']);

        // eksik verili sipariş: eksikler Türkçe açıklanır
        [, $m] = $this->call($s, 'GET', '/api/v1/orders/' . $ids['missing']);
        $this->assertSame('INCOMPLETE', $m['profit']['status']);
        $this->assertSame('Ürün maliyeti eksik: NOCOST', $m['profit']['missing_labels'][0]);
        $this->assertNull($m['profit']['totals']['contribution_profit']);
        [, $u] = $this->call($s, 'GET', '/api/v1/orders/' . $ids['uncalc']);
        $this->assertNull($u['profit']);

        // manuel iade düzeltmesi: 1 adet iade, yeniden satılamaz
        $lineId = $j['lines'][0]['id'];
        [$st, $e] = $this->call($s, 'PUT', "/api/v1/orders/$id/lines/$lineId", ['returned_qty' => 5]);
        $this->assertSame(422, $st);
        [$st, $j] = $this->call($s, 'PUT', "/api/v1/orders/$id/lines/$lineId", ['returned_qty' => 1, 'return_resellable' => false, 'reason' => 'Müşteri iadesi hasarlı']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $j['lines'][0]['returned_qty']);
        $this->assertFalse($j['lines'][0]['return_resellable']);
        // satış 0; gönderim kargosu 30 + iade kargosu 30 + yazılan maliyet 50; komisyon hareketi (gerçek) 50 → −160
        $this->assertSame('0.00', $j['profit']['totals']['net_sales']);
        $this->assertSame('-160.00', $j['profit']['totals']['contribution_profit']);
        $this->assertSame('correction', $j['profit']['reason']);
        $this->inTenant($c['company_id'], function (Db $db) use ($lineId) {
            $cl = $db->one("SELECT * FROM change_log WHERE entity='order_line' AND entity_id=?", [(string)$lineId]);
            $this->assertSame('manual_return_correction', $cl['action']);
            $this->assertSame('Müşteri iadesi hasarlı', $cl['reason']);
            $this->assertSame(['returned_qty' => 0, 'return_resellable' => null], json_decode($cl['before_data'], true));
        });
        // başka siparişin kalemi bu siparişte yok
        [$st] = $this->call($s, 'PUT', '/api/v1/orders/' . $ids['low'] . "/lines/$lineId", ['returned_qty' => 0]);
        $this->assertSame(404, $st);
    }

    public function testExportRbacAndCrossTenant(): void
    {
        [$s, $c, $ids] = $this->setUpCompany('ord3@test.test');
        [$st, $j] = $this->call($s, 'GET', '/api/v1/orders/export', ['format' => 'csv', 'profitability' => 'loss']);
        $this->assertSame(200, $st);
        $csv = $j['raw'];
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Sipariş no";"Sipariş tarihi"', $csv);
        $this->assertStringContainsString('X-1', $csv);
        $this->assertStringContainsString('-230,00', $csv);
        $this->assertStringNotContainsString('H-1', $csv);
        [$st, $j] = $this->call($s, 'GET', '/api/v1/orders/export', ['format' => 'xlsx']);
        $this->assertSame(200, $st);
        $this->assertStringStartsWith('PK', $j['raw']);
        [$st] = $this->call($s, 'GET', '/api/v1/orders/export', ['format' => 'pdf']);
        $this->assertSame(422, $st);

        $v = $this->inviteUser($s, 'viewer@ord3.test', 'viewer');
        [$st] = $this->call($v, 'GET', '/api/v1/orders');
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'GET', '/api/v1/orders/export');
        $this->assertSame(403, $st);
        [$st] = $this->call($v, 'POST', '/api/v1/orders/' . $ids['healthy'] . '/recalculate');
        $this->assertSame(403, $st);

        $b = $this->browser();
        $this->register($b, 'ord3b@test.test', 'Başka Firma');
        foreach ([['GET', '/api/v1/orders/' . $ids['healthy']], ['POST', '/api/v1/orders/' . $ids['healthy'] . '/recalculate'],
                  ['PUT', '/api/v1/orders/' . $ids['healthy'] . '/lines/1']] as [$m, $p]) {
            [$st] = $this->call($b, $m, $p, $m === 'PUT' ? ['returned_qty' => 1] : []);
            $this->assertSame(404, $st, "$m $p");
        }
        [$st, $j] = $this->call($b, 'GET', '/api/v1/orders');
        $this->assertSame(0, $j['meta']['total']);
    }
}
