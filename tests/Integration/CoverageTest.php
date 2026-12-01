<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Dashboard\DashboardService;
use Profit360\Modules\ProfitEngine\ProfitService;
use Profit360\Modules\Reports\Filters;

/** V0.8.2 veri kapsama: kâra giren satış oranı, eksik verinin nedeni, durumlar, eşleşmemiş finans hareketleri. */
final class CoverageTest extends ApiTestCase
{
    public function testCoverageBreakdown(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'kapsama@test.test', 'Kapsama');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s'); $d = date('Y-m-d 10:00:00', strtotime('-3 days'));
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 0, 'service_fee_estimate' => 0]]);
            $p1 = $db->insert('products', ['sku' => 'P1', 'barcode' => 'P1', 'name' => 'Maliyetli', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('cost_versions', ['product_id' => $p1, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => 1000, 'total' => 1000, 'source' => 'manual', 'created_at' => $now]);
            $p2 = $db->insert('products', ['sku' => 'P2', 'barcode' => 'P2', 'name' => 'Maliyetsiz', 'created_at' => $now, 'updated_at' => $now]);
            $ids = [];
            foreach ([['A', $p1, 12000], ['B', $p2, 24000], ['C', null, 6000]] as [$k, $pid, $price]) {
                $oid = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => $k, 'order_number' => "N$k", 'order_date' => $d, 'status' => 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
                $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => $k, 'product_id' => $pid, 'sku' => $pid ? null : 'BILINMEYEN', 'barcode' => $k, 'qty' => 1, 'unit_price' => $price, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
                $ids[] = $oid;
            }
            (new ProfitService($db))->recalculateOrders($ids);
            // siparişi sistemde olmayan satış hareketi + sipariş numarasız ödeme (sayılmaz)
            $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'test', 'external_id' => 'U1', 'type' => 'SALE', 'amount' => 50000, 'order_number' => 'ESKI-1', 'tx_date' => $d, 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'test', 'external_id' => 'U2', 'type' => 'PAYMENT', 'amount' => 90000, 'order_number' => null, 'tx_date' => $d, 'created_at' => $now, 'updated_at' => $now]);

            $c = DashboardService::coverage(Filters::fromInput([]));
            $this->assertSame(['total' => '350.00', 'calculable' => '100.00', 'excluded' => '250.00', 'missing_cost' => '200.00', 'unmatched_product' => '50.00', 'missing_rule' => '0.00'], $c['sales']);
            $this->assertSame('28.57', $c['coverage_pct']);
            $this->assertSame('critical', $c['level']);
            $this->assertSame([3, 2, 1], [$c['orders']['total'], $c['orders']['incomplete'], $c['orders']['estimated'] + $c['orders']['finalized']]);
            $this->assertSame(1, $c['missing_cost_products']);
            $this->assertSame(['count' => 1, 'amount' => '500.00', 'sale_amount' => '500.00'], $c['unmatched_finance']);
            $this->assertSame(['costs', 'products', 'unmatched'], array_column($c['actions'], 'key'));
        });
    }
}
