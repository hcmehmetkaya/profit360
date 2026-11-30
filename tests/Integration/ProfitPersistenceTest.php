<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\ProfitEngine\ProfitEngine;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Profit Engine'in veritabanı tarafı: tarihsel maliyet, mükerrer hesap önleme, geçmişe dönük düzeltme, özet tablolar. */
final class ProfitPersistenceTest extends ApiTestCase
{
    private function seed(Db $db): array
    {
        $now = date('Y-m-d H:i:s');
        $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY Test', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 0]]);
        $pid = $db->insert('products', ['sku' => 'SKU-1', 'barcode' => '869000000001', 'name' => 'Test Ürün', 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
        // ilk maliyet: tüm geçmiş için 100,00 TL
        $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => 10000, 'total' => 10000, 'source' => 'manual', 'created_at' => $now]);
        $oid = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => 'PKG-1', 'order_number' => 'TY-1', 'order_date' => '2026-10-15 12:00:00',
            'status' => 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
        $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => 'L-1', 'product_id' => $pid, 'sku' => 'SKU-1', 'barcode' => '869000000001', 'name' => 'Test Ürün',
            'qty' => 1, 'unit_price' => 30000, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
        return [$sid, $pid, $oid];
    }

    public function testHistoricalCostIsImmutableAndRecalcIsIdempotent(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'profit@test.test', 'Profit');
        $this->inTenant($j['company_id'], function (Db $db) {
            [$sid, $pid, $oid] = $this->seed($db);
            $svc = new ProfitService($db);
            $r = $svc->recalculateOrders([$oid]);
            $this->assertSame(1, $r['calculated']);
            $p1 = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            // 30000 → net 25000 ; komisyon 6000 → 5000 ; kargo 3600 → 3000 ; maliyet 10000 → kâr 7000
            $this->assertSame(25000, (int)$p1['net_sales']);
            $this->assertSame(7000, (int)$p1['contribution_profit']);
            $this->assertSame(ProfitEngine::ESTIMATED, $p1['status']);

            // aynı girdi: yeni sürüm YAZILMAZ
            $r = $svc->recalculateOrders([$oid]);
            $this->assertSame(0, $r['calculated']);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE order_id=?", [$oid]));

            // bugünden geçerli yeni maliyet: geçmiş sipariş ETKİLENMEZ
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => date('Y-m-d H:i:s'), 'purchase' => 20000, 'total' => 20000, 'source' => 'manual', 'created_at' => date('Y-m-d H:i:s')]);
            $svc->recalculateProduct($pid, date('Y-m-d H:i:s'));
            $svc->recalculateOrders([$oid]);
            $this->assertSame(7000, (int)$db->val("SELECT contribution_profit FROM order_profit WHERE order_id=? AND is_current=1", [$oid]));

            // geçmişe dönük düzeltme (kayıtlı ve gerekçeli): sipariş yeniden hesaplanır, eski sürüm saklanır
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2026-10-01 00:00:00', 'purchase' => 12000, 'total' => 12000, 'source' => 'manual', 'is_correction' => 1, 'reason' => 'Fatura düzeltmesi', 'created_at' => date('Y-m-d H:i:s')]);
            $svc->recalculateProduct($pid, '2026-10-01 00:00:00', 'correction');
            $cur = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            $this->assertSame(5000, (int)$cur['contribution_profit']);
            $this->assertSame(2, (int)$cur['calc_version']);
            $this->assertSame('correction', $cur['reason']);
            $this->assertSame(2, (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE order_id=?", [$oid]));
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE order_id=? AND is_current=1", [$oid]));

            // özet tablo güncel
            $d = $db->one("SELECT * FROM daily_summary WHERE day='2026-10-15' AND store_id=?", [$sid]);
            $this->assertSame(5000, (int)$d['contribution_profit']);
            $this->assertSame(1, (int)$d['orders']);

            // satır seviyesi: maliyet sürümü izlenebilir
            $line = $db->one("SELECT * FROM order_line_profit WHERE order_id=?", [$oid]);
            $this->assertSame(12000, (int)$line['unit_cost']);
            $this->assertNotNull($line['cost_version_id']);
        });
    }

    public function testActualTransactionsFinalizeOrderAndAdsAllocate(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'profit2@test.test', 'Profit2');
        $this->inTenant($j['company_id'], function (Db $db) {
            [$sid, $pid, $oid] = $this->seed($db);
            $now = date('Y-m-d H:i:s');
            foreach ([['SALE', 30000], ['COMMISSION', -6000], ['SHIPPING', -4200]] as $i => [$t, $a])
                $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'test', 'external_id' => "tx$i", 'type' => $t, 'amount' => $a, 'order_number' => 'TY-1', 'order_id' => $oid,
                    'barcode' => '869000000001', 'tx_date' => '2026-10-20 00:00:00', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('ad_spends', ['store_id' => $sid, 'spend_date' => '2026-10-15', 'amount' => 1500, 'created_at' => $now]);
            (new ProfitService($db))->recalculateOrders([$oid]);
            $p = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            $this->assertSame(ProfitEngine::FINALIZED, $p['status']);
            $this->assertSame(3500, (int)$p['shipping']);         // 4200 / 1,2 gerçek kargo
            $this->assertSame(1500, (int)$p['ad_cost']);          // günün tek siparişine dağıtıldı
            $this->assertSame(25000 - 10000 - 5000 - 3500 - 1500, (int)$p['contribution_profit']);
        });
    }

    /** "Önceki maliyet hatalıydı — tüm geçmişe uygula": düzeltme, kendinden önce girilmiş sonraki sürümleri de geçersiz kılar; sonradan girilen sürümler geçerli kalır. */
    public function testAllHistoryCorrectionSupersedesEarlierEnteredVersions(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'profit3@test.test', 'Profit3');
        $this->inTenant($j['company_id'], function (Db $db) {
            [$sid, $pid, $o1] = $this->seed($db);                              // sipariş 1: 2026-10-15, ilk maliyet 100,00 (2000-01-01)
            $now = date('Y-m-d H:i:s');
            $o2 = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => 'PKG-2', 'order_number' => 'TY-2', 'order_date' => '2026-10-25 12:00:00', 'status' => 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('order_lines', ['order_id' => $o2, 'external_line_id' => 'L-2', 'product_id' => $pid, 'sku' => 'SKU-1', 'barcode' => '869000000001', 'qty' => 1, 'unit_price' => 30000, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2026-10-20 00:00:00', 'purchase' => 16500, 'total' => 16500, 'source' => 'manual', 'created_at' => $now]);   // hatalı ara kayıt
            $svc = new ProfitService($db);
            $svc->recalculateOrders([$o1, $o2]);
            $uc = fn($o) => (int)$db->val("SELECT unit_cost FROM order_line_profit WHERE order_id=?", [$o]);
            $this->assertSame([10000, 16500], [$uc($o1), $uc($o2)]);
            // tüm geçmişe düzeltme: 75,00
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => 7500, 'total' => 7500, 'source' => 'manual', 'is_correction' => 1, 'reason' => 'yanlış girilmişti', 'created_at' => $now]);
            $svc->recalculateProduct($pid, '2000-01-01 00:00:00', 'correction');
            $this->assertSame([7500, 7500], [$uc($o1), $uc($o2)], 'düzeltme önceki TÜM kayıtları geçersiz kılar');
            // düzeltmeden SONRA girilen gerçek maliyet artışı (2026-10-22'den itibaren) geçerli kalır
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2026-10-22 00:00:00', 'purchase' => 8000, 'total' => 8000, 'source' => 'manual', 'created_at' => $now]);
            $svc->recalculateProduct($pid, '2026-10-22 00:00:00');
            $this->assertSame([7500, 8000], [$uc($o1), $uc($o2)]);
        });
    }
}
