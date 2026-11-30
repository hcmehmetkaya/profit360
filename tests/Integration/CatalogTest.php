<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Modules\Catalog\CostService;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Ürünler ve maliyet: ilk maliyet kuralı, değişmezlik, geçmişe dönük düzeltme izni/gerekçesi, yüzdesel güncelleme, RBAC, firma izolasyonu. */
final class CatalogTest extends ApiTestCase
{
    use SeedsCommerce;

    private function product(array &$s, string $sku = 'SKU-A'): int
    {
        [$st, $j] = $this->call($s, 'POST', '/api/v1/products', ['sku' => $sku, 'barcode' => "869$sku", 'name' => "Ürün $sku", 'brand' => 'Marka', 'category' => 'Kategori', 'vat_pct' => '20']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return (int)$j['product']['id'];
    }

    public function testInitialCostAppliesToHistoryAndRecalculatesIncompleteOrders(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat1@test.test', 'Katalog 1');
        $pid = $this->product($s);
        $oid = $this->inTenant($c['company_id'], function (Db $db) use ($pid) {
            $sid = $this->seedStore($db);
            $oid = $this->seedOrder($db, $sid, 'O-1', '2026-03-10 10:00:00', [[$pid, 1, 30000]]);
            (new ProfitService($db))->recalculateOrders([$oid]);
            $this->assertSame('INCOMPLETE', $db->val("SELECT status FROM order_profit WHERE order_id=? AND is_current=1", [$oid]));
            return $oid;
        });

        [$st, $j] = $this->call($s, 'GET', '/api/v1/costs/missing');
        $this->assertSame(200, $st);
        $this->assertSame($pid, $j['data'][0]['product_id']);
        $this->assertSame(1, $j['data'][0]['affected_orders']);
        $this->assertSame('250.00', $j['data'][0]['affected_net_sales']);

        [$st, $j] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['components' => ['purchase' => '95,00', 'packaging' => '5']]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(CostService::INITIAL_VALID_FROM, $j['cost_version']['valid_from']);
        $this->assertSame('100.00', $j['cost_version']['total']);
        $this->assertFalse($j['cost_version']['is_correction']);
        $this->assertSame('100.00', $j['current_cost']);
        $this->assertSame('Test Kişi', $j['cost_version']['created_by_name']);

        $this->drainQueue();
        $this->inTenant($c['company_id'], function (Db $db) use ($oid) {
            $p = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            $this->assertSame('ESTIMATED', $p['status']);
            $this->assertSame(25000 - 10000 - 5000 - 3000, (int)$p['contribution_profit']);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM outbox WHERE event='cost.changed.v1'"));
            $this->assertSame('initial_cost', $db->val("SELECT action FROM change_log WHERE entity='cost_version'"));
        });
        [, $j] = $this->call($s, 'GET', '/api/v1/costs/missing');
        $this->assertSame(0, $j['meta']['total']);
    }

    public function testSecondCostDefaultsToNowAndRetroCorrectionNeedsPermissionAndReason(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat2@test.test', 'Katalog 2');
        $pid = $this->product($s);
        $orderDate = date('Y-m-d H:i:s', strtotime('-10 days'));
        $oid = $this->inTenant($c['company_id'], fn(Db $db) => $this->seedOrder($db, $this->seedStore($db), 'O-2', $orderDate, [[$pid, 1, 30000]]));
        [$st, $first] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['total' => '100']);
        $this->assertSame(200, $st);
        $this->drainQueue();
        $firstRow = $this->inTenant($c['company_id'], fn(Db $db) => $db->one("SELECT * FROM cost_versions WHERE id=?", [$first['cost_version']['id']]));

        // yeni maliyet, tarih yok → şimdi; geçmiş sipariş etkilenmez
        $before = time();
        [$st, $j] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['total' => '120']);
        $this->assertSame(200, $st);
        $this->assertGreaterThanOrEqual($before - 1, strtotime($j['cost_version']['valid_from']));
        $this->assertSame('120.00', $j['current_cost']);
        $this->drainQueue();
        $this->inTenant($c['company_id'], fn(Db $db) => $this->assertSame(7000, (int)$db->val("SELECT contribution_profit FROM order_profit WHERE order_id=? AND is_current=1", [$oid])));

        // operatör: costs.manage var, costs.retroactive yok → 403
        $op = $this->inviteUser($s, 'op@cat2.test', 'operator');
        $retro = date('Y-m-d', strtotime('-30 days'));
        [$st, $e] = $this->call($op, 'POST', "/api/v1/products/$pid/costs", ['total' => '110', 'valid_from' => $retro, 'reason' => 'Fatura düzeltmesi']);
        $this->assertSame(403, $st);
        // sahip ama gerekçe yok → 422
        [$st, $e] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['total' => '110', 'valid_from' => $retro]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('reason', $e['error']['fields']);
        // izinli + gerekçeli → düzeltme
        [$st, $j] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['total' => '110', 'valid_from' => $retro, 'reason' => 'Tedarikçi fatura düzeltmesi']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($j['cost_version']['is_correction']);
        $this->assertSame('120.00', $j['current_cost'], 'bugünkü sürüm hâlâ 120');
        $this->drainQueue();

        $this->inTenant($c['company_id'], function (Db $db) use ($oid, $firstRow, $pid) {
            // değişmezlik: ilk sürüm satırı birebir aynı
            $this->assertSame($firstRow, $db->one("SELECT * FROM cost_versions WHERE id=?", [$firstRow['id']]));
            $this->assertSame(3, (int)$db->val("SELECT COUNT(*) FROM cost_versions WHERE product_id=?", [$pid]));
            $p = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            $this->assertSame(25000 - 11000 - 5000 - 3000, (int)$p['contribution_profit']);
            $this->assertSame('correction', $p['reason']);
            $cl = $db->one("SELECT * FROM change_log WHERE entity='cost_version' AND action='retro_correction'");
            $this->assertSame('Tedarikçi fatura düzeltmesi', $cl['reason']);
        });

        // maliyet sürümünü değiştirme/silme ucu yok
        [$st] = $this->call($s, 'PUT', "/api/v1/products/$pid/costs", ['total' => '1']);
        $this->assertSame(405, $st);
        [$st] = $this->call($s, 'DELETE', "/api/v1/products/$pid/costs/" . $firstRow['id']);
        $this->assertSame(404, $st);

        [$st, $h] = $this->call($s, 'GET', "/api/v1/products/$pid/costs");
        $this->assertSame(200, $st);
        $this->assertCount(3, $h['data']);
        $this->assertSame('120.00', $h['data'][0]['total']);
        $this->assertSame('110.00', $h['data'][1]['total']);
        $this->assertSame(['purchase', 'raw_material', 'labor', 'energy', 'packaging', 'waste', 'freight', 'customs', 'overhead'], array_keys($h['data'][0]['components']));

        [$st, $ch] = $this->call($s, 'GET', '/api/v1/costs/changes', ['product_id' => $pid]);
        $this->assertSame(200, $st);
        $byTotal = array_column($ch['data'], null, 'total');
        $this->assertSame('110.00', $byTotal['120.00']['previous_total']);
        $this->assertSame('100.00', $byTotal['110.00']['previous_total']);
        $this->assertSame('10.00', $byTotal['110.00']['change_pct']);
        $this->assertNull($byTotal['100.00']['previous_total']);
    }

    public function testProductionComponentsRequireFeature(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat3@test.test', 'Katalog 3');
        $pid = $this->product($s);
        [$st, $e] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['components' => ['raw_material' => '40', 'labor' => '10']]);
        $this->assertSame(402, $st);
        $this->assertSame('production_costs', $e['error']['feature']);
        $this->setPlan($c['company_id'], 'business');
        [$st, $j] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['components' => ['raw_material' => '40', 'labor' => '10', 'packaging' => '2,5'], 'total' => '52.50']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame('52.50', $j['cost_version']['total']);
        [$st, $e] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['components' => ['purchase' => '40'], 'total' => '41']);
        $this->assertSame(422, $st, 'toplam bileşenlerle uyuşmalı');
        [$st] = $this->call($s, 'POST', "/api/v1/products/$pid/costs", ['components' => ['purchase' => '-1']]);
        $this->assertSame(422, $st);
    }

    public function testPercentUpdateMathKeepsTotalEqualToComponents(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat4@test.test', 'Katalog 4');
        $a = $this->product($s, 'P-A'); $b = $this->product($s, 'P-B'); $n = $this->product($s, 'P-NOCOST');
        $this->call($s, 'POST', "/api/v1/products/$a/costs", ['components' => ['purchase' => '100', 'packaging' => '5,55']]);
        $this->call($s, 'POST', "/api/v1/products/$b/costs", ['total' => '19.99']);
        [$st, $e] = $this->call($s, 'POST', '/api/v1/costs/percent', ['product_ids' => [$a, $b, $n], 'change_pct' => '7,5']);
        $this->assertSame(422, $st, 'gerekçe zorunlu');
        [$st, $j] = $this->call($s, 'POST', '/api/v1/costs/percent', ['product_ids' => [$a, $b, $n], 'change_pct' => '7,5', 'reason' => 'Tedarikçi zammı']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $j['updated']);
        $this->assertSame($n, $j['skipped'][0]['product_id']);
        $items = array_column($j['items'], null, 'product_id');
        // 10555 + pct(10555, 750) = 10555 + 792 (791,625 yarım-yukarı) = 11347
        $this->assertSame('113.47', $items[$a]['new_total']);
        // 1999 × 7,5% = 149,925 → 150 → 2149
        $this->assertSame('21.49', $items[$b]['new_total']);
        $this->inTenant($c['company_id'], function (Db $db) use ($a) {
            $v = $db->one("SELECT * FROM cost_versions WHERE product_id=? ORDER BY id DESC LIMIT 1", [$a]);
            // 792 → ağırlıklar 10000:555 → 750 + 42 (en büyük kalan)
            $this->assertSame(10750, (int)$v['purchase']);
            $this->assertSame(597, (int)$v['packaging']);
            $this->assertSame(11347, (int)$v['total']);
            $this->assertSame('percent', $v['source']);
            $this->assertSame('Tedarikçi zammı', $v['reason']);
            $this->assertSame(11347, (int)$db->val("SELECT current_cost FROM products WHERE id=?", [$a]));
        });
        // indirim
        [$st, $j] = $this->call($s, 'POST', '/api/v1/costs/percent', ['product_ids' => [$b], 'change_pct' => '-10', 'reason' => 'İndirim']);
        $this->assertSame('19.34', $j['items'][0]['new_total']);   // 2149 − 214,9→215 = 1934
    }

    public function testViewerCannotAddCostsAndCrossTenantIdsAre404(): void
    {
        $a = $this->browser();
        $ca = $this->register($a, 'cat5a@test.test', 'Katalog 5A');
        $pid = $this->product($a, 'SECRET-A');
        $v = $this->inviteUser($a, 'viewer@cat5.test', 'viewer');
        [$st] = $this->call($v, 'GET', '/api/v1/products');
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'POST', "/api/v1/products/$pid/costs", ['total' => '10']);
        $this->assertSame(403, $st);
        [$st] = $this->call($v, 'POST', '/api/v1/costs/bulk', ['items' => [['product_id' => $pid, 'total' => '10']]]);
        $this->assertSame(403, $st);
        [$st] = $this->call($v, 'POST', '/api/v1/products', ['sku' => 'X', 'name' => 'X']);
        $this->assertSame(403, $st);

        $b = $this->browser();
        $this->register($b, 'cat5b@test.test', 'Katalog 5B');
        [$st] = $this->call($b, 'GET', "/api/v1/products/$pid");
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'GET', "/api/v1/products/$pid/costs");
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'POST', "/api/v1/products/$pid/costs", ['total' => '10']);
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'PUT', "/api/v1/products/$pid", ['name' => 'Hack']);
        $this->assertSame(404, $st);
        [$st, $j] = $this->call($b, 'GET', '/api/v1/products', ['q' => 'SECRET']);
        $this->assertSame(0, $j['meta']['total']);
        $this->inTenant($ca['company_id'], fn(Db $db) => $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM cost_versions")));
    }

    public function testListFiltersSortingAndPeriodMetrics(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat6@test.test', 'Katalog 6');
        $this->inTenant($c['company_id'], function (Db $db) {
            $sid = $this->seedStore($db); $sid2 = $this->seedStore($db, ['marketplace' => 'hepsiburada', 'name' => 'HB']);
            $win = $this->seedProduct($db, 'WIN', 5000, ['brand' => 'Alfa']);
            $lose = $this->seedProduct($db, 'LOSE', 40000, ['brand' => 'Beta']);
            $nocost = $this->seedProduct($db, 'NOCOST', null, ['brand' => 'Alfa']);
            $this->seedProduct($db, 'IDLE', 1000);
            $d = date('Y-m-d 10:00:00', strtotime('-3 days'));
            $ids = [$this->seedOrder($db, $sid, 'W1', $d, [[$win, 2, 30000]]), $this->seedOrder($db, $sid, 'L1', $d, [[$lose, 1, 30000]]),
                $this->seedOrder($db, $sid2, 'N1', $d, [[$nocost, 1, 30000]])];
            $db->insert('product_listings', ['product_id' => $win, 'store_id' => $sid, 'sku' => 'WIN', 'barcode' => 'BC-WIN', 'list_price' => 29990, 'commission_bp' => 2000, 'created_at' => $d, 'updated_at' => $d]);
            (new ProfitService($db))->recalculateOrders($ids);
        });
        [$st, $j] = $this->call($s, 'GET', '/api/v1/products', ['sort' => 'profit', 'dir' => 'desc']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(4, $j['meta']['total']);
        $skus = array_column($j['data'], 'sku');
        $this->assertSame('WIN', $skus[0]);
        $this->assertSame('NOCOST', $skus[3], 'kârı bilinmeyen en sonda');
        $win = $j['data'][0];
        $this->assertSame(2, $win['period']['units_sold']);
        $this->assertSame('500.00', $win['period']['net_sales']);
        // 2×(250 − 50 − 50) − kargo 30 = 270 ; marj 54%
        $this->assertSame('270.00', $win['period']['contribution_profit']);
        $this->assertSame('54.00', $win['period']['margin_pct']);
        $this->assertSame('299.90', $win['listings'][0]['list_price']);
        $this->assertSame('trendyol', $win['listings'][0]['marketplace']);
        $this->assertSame('50.00', $win['current_cost']);
        $this->assertSame('20.00', $win['vat_pct']);
        $byS = array_column($j['data'], null, 'sku');
        $this->assertNull($byS['NOCOST']['period']['contribution_profit']);
        $this->assertNull($byS['NOCOST']['period']['margin_pct']);
        $this->assertSame('0.00', $byS['IDLE']['period']['contribution_profit']);
        $this->assertSame('-230.00', $byS['LOSE']['period']['contribution_profit']);

        [, $j] = $this->call($s, 'GET', '/api/v1/products', ['missing_cost' => '1']);
        $this->assertSame(['NOCOST'], array_column($j['data'], 'sku'));
        [, $j] = $this->call($s, 'GET', '/api/v1/products', ['brand' => 'Alfa', 'sort' => 'sku', 'dir' => 'asc']);
        $this->assertSame(['NOCOST', 'WIN'], array_column($j['data'], 'sku'));
        [, $j] = $this->call($s, 'GET', '/api/v1/products', ['marketplace' => 'hepsiburada']);
        $this->assertSame(['NOCOST'], array_column($j['data'], 'sku'));
        [, $j] = $this->call($s, 'GET', '/api/v1/products', ['date_from' => '2020-01-01', 'date_to' => '2020-01-31', 'q' => 'WIN']);
        $this->assertSame(0, $j['data'][0]['period']['units_sold']);
        [$st] = $this->call($s, 'GET', '/api/v1/products', ['date_from' => '2020-13-01']);
        $this->assertSame(422, $st);
        [, $j] = $this->call($s, 'GET', '/api/v1/products', ['per_page' => 1, 'page' => 2, 'sort' => 'name', 'dir' => 'asc']);
        $this->assertCount(1, $j['data']);
        $this->assertSame(2, $j['meta']['page']);

        $id = $byS['WIN']['id'];
        [$st, $d] = $this->call($s, 'GET', "/api/v1/products/$id");
        $this->assertSame(200, $st);
        $this->assertCount(1, $d['product']['cost_versions']);
        $this->assertSame('270.00', $d['product']['last_30_days']['contribution_profit']);
        [$st, $d] = $this->call($s, 'PUT', "/api/v1/products/$id", ['name' => 'Yeni Ad', 'vat_pct' => '10', 'is_manufactured' => true]);
        $this->assertSame(200, $st);
        $this->assertSame('Yeni Ad', $d['product']['name']);
        $this->assertSame('10.00', $d['product']['vat_pct']);
        [$st, $e] = $this->call($s, 'PUT', "/api/v1/products/$id", ['sku' => 'LOSE']);
        $this->assertSame(422, $st);
        [$st, $e] = $this->call($s, 'POST', '/api/v1/products', ['name' => 'SKU yok']);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('sku', $e['error']['fields']);
    }

    public function testBulkCostsReportPerItemErrors(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'cat7@test.test', 'Katalog 7');
        $a = $this->product($s, 'BULK-A'); $b = $this->product($s, 'BULK-B');
        [$st, $j] = $this->call($s, 'POST', '/api/v1/costs/bulk', ['items' => [
            ['sku' => 'BULK-A', 'total' => '10,50'],
            ['barcode' => '869BULK-B', 'components' => ['purchase' => '7', 'freight' => '1']],
            ['sku' => 'YOK', 'total' => '1'],
            ['product_id' => $a, 'total' => 'abc'],
        ]]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $j['created']);
        $this->assertSame([2, 3], array_column($j['errors'], 'index'));
        $this->inTenant($c['company_id'], function (Db $db) use ($a, $b) {
            $this->assertSame(1050, (int)$db->val("SELECT current_cost FROM products WHERE id=?", [$a]));
            $this->assertSame(800, (int)$db->val("SELECT current_cost FROM products WHERE id=?", [$b]));
            $this->assertSame('bulk', $db->val("SELECT source FROM cost_versions WHERE product_id=?", [$b]));
        });
    }
}
