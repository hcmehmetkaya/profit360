<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\CargoInvoiceService;
use Profit360\Modules\Marketplace\Http\FakeHttpClient;
use Profit360\Modules\Marketplace\Http\ResilientHttpClient;
use Profit360\Modules\Marketplace\MarketplaceMapping;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Trendyol kargo faturası kalemleri → sipariş bazında gerçek kargo (HİKWO staging yanıt yapısıyla). */
final class CargoInvoiceTest extends ApiTestCase
{
    public function testCargoInvoiceItemsBecomeActualOrderShipping(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'cargo@test.test', 'Kargo');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1800, 'shipping_estimate' => 7500, 'service_fee_estimate' => 0]]);
            $store = $db->one("SELECT * FROM stores WHERE id=?", [$sid]);
            $pid = $db->insert('products', ['sku' => 'S', 'barcode' => 'B', 'name' => 'Ürün', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => 5000, 'total' => 5000, 'source' => 'manual', 'created_at' => $now]);
            $oid = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => 'P1', 'order_number' => '11678885008', 'order_date' => '2026-11-10 10:00:00', 'status' => 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => 'L1', 'product_id' => $pid, 'sku' => 'S', 'barcode' => 'B', 'qty' => 1, 'unit_price' => 30000, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
            // fatura toplamı (KDV dahil) — bilgi amaçlı kayıt
            $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'trendyol.otherfinancial', 'external_id' => 'DDF2026025986937', 'type' => 'INFO', 'raw_type' => 'Kargo Fatura',
                'amount' => -11801, 'tx_date' => '2026-11-20 00:00:00', 'created_at' => $now, 'updated_at' => $now]);
            $http = (new FakeHttpClient())->on('GET', '#/integration/finance/che/sellers/1/cargo-invoice/DDF2026025986937/items#', [
                'page' => 0, 'size' => 500, 'totalPages' => 1, 'totalElements' => 1,
                'content' => [['shipmentPackageType' => 'Gönderi Kargo Bedeli', 'parcelUniqueId' => 7340037755380055, 'orderNumber' => '11678885008', 'amount' => 98.34, 'desi' => 1]]]);
            $a = new TrendyolAdapter(['seller_id' => '1', 'api_key' => 'k', 'api_secret' => 's'], new ResilientHttpClient($http, 3, 1, fn() => null), MarketplaceMapping::for('trendyol'), 'u');
            $r = (new CargoInvoiceService($store, $db))->expand($a);
            $this->assertSame(['invoices' => 1, 'items' => 1, 'review' => 0], $r);
            $tx = $db->one("SELECT * FROM fin_transactions WHERE source='trendyol.cargo_item'");
            $this->assertSame([-11801, (int)$oid, 'SHIPPING'], [(int)$tx['amount'], (int)$tx['order_id'], $tx['type']]);   // 98,34 × 1,20 (KDV oranı faturadan doğrulandı)
            // ikinci çalıştırma: aynı fatura tekrar ayrılmaz
            $this->assertSame(0, (new CargoInvoiceService($store, $db))->expand($a)['invoices']);
            // kârda kargo artık TAHMİN değil GERÇEK: 118,01 / 1,2 = 98,34
            (new ProfitService($db))->recalculateOrders([(int)$oid]);
            $p = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$oid]);
            $this->assertSame(9834, (int)$p['shipping']);
            $trace = json_decode($p['trace'], true);
            $ship = array_values(array_filter($trace, fn($t) => $t['component'] === 'shipping'));
            $this->assertSame('actual', $ship[0]['basis']);
            // pazaryeri karşılaştırması (KDV dahil): gerçek komisyon hareketi → komisyon sonrası tutar
            $db->insert('fin_transactions', ['store_id' => $sid, 'order_id' => $oid, 'order_number' => '11678885008', 'source' => 'trendyol.settlement', 'external_id' => 'K1', 'type' => 'COMMISSION',
                'raw_type' => 'Satış', 'amount' => -5400, 'vat_included' => 1, 'vat_bp' => 2000, 'tx_date' => '2026-11-12 00:00:00', 'created_at' => $now, 'updated_at' => $now]);
            (new ProfitService($db))->recalculateOrders([(int)$oid]);
            $mv = \Profit360\Modules\Orders\OrderService::detail((int)$oid)['profit']['totals']['marketplace_view'];
            $this->assertSame(['300.00', '54.00', 'actual', '246.00'], [$mv['sales_incl_vat'], $mv['commission_incl_vat'], $mv['commission_basis'], $mv['after_commission']]);
            $this->assertSame(bcsub('246.00', $mv['expected_payout'], 2), $mv['other_deductions_incl_vat']);
        });
    }

    /** Faturası gelmemiş sipariş: barem aralığı / desi bazlı gerçek ortalama, yoksa Trendyol tarifesi. */
    public function testShippingEstimateUsesBaremBandDesiAndTariff(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'barem@test.test', 'Barem');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1800, 'shipping_estimate' => 7500, 'service_fee_estimate' => 0]]);
            $n = 0;
            $order = function (int $unitIncl, ?int $desi, string $date, ?int $cargoIncl, string $sku) use ($db, $sid, $now, &$n): int {
                $n++;
                $pid = (int)($db->val("SELECT id FROM products WHERE sku=?", [$sku]) ?: $db->insert('products', ['sku' => $sku, 'barcode' => $sku, 'name' => $sku, 'created_at' => $now, 'updated_at' => $now]));
                $oid = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => "P$n", 'order_number' => "N$n", 'order_date' => $date, 'status' => 'DELIVERED',
                    'cargo_provider' => 'PTT Kargo Marketplace', 'cargo_desi' => $desi, 'created_at' => $now, 'updated_at' => $now]);
                $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => "L$n", 'product_id' => $pid, 'sku' => $sku, 'barcode' => $sku, 'qty' => 1, 'unit_price' => $unitIncl, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
                if ($cargoIncl) $db->insert('fin_transactions', ['store_id' => $sid, 'order_id' => $oid, 'order_number' => "N$n", 'source' => 'trendyol.cargo_item', 'external_id' => "C$n", 'type' => 'SHIPPING',
                    'raw_type' => 'Gönderi Kargo Bedeli', 'amount' => -$cargoIncl, 'vat_included' => 1, 'vat_bp' => 2000, 'cargo_desi' => $desi, 'tx_date' => $date, 'created_at' => $now, 'updated_at' => $now]);
                return $oid;
            };
            // geçmiş: 200–349,99 barem aralığında, farklı desilerde 5 gönderi — gerçek kargo 90,49 (desi fark etmez)
            foreach ([1, 3, 5, 8, 2] as $i => $d) $order(25030, $d, "2026-11-0" . ($i + 1) . " 10:00:00", 9049, "HB$i");
            // aynı aralık + 5 desi: çoğu barem (90,49), bir kısmı tam tarife (132,73) → ortalama değil en sık tutar
            foreach ([9049, 9049, 9049, 13273, 13273] as $i => $amt) $order(25030, 5, "2026-11-2" . $i . " 10:00:00", $amt, "HM$i");
            // geçmiş: barem dışı (600 TL), 5 desi — gerçek kargo 150,00
            for ($i = 0; $i < 5; $i++) $order(60000, 5, "2026-11-1" . $i . " 10:00:00", 15000, "HD$i");
            $a = $order(25030, 5, '2026-11-28 10:00:00', null, 'YA');   // barem 2 → aralık ortalaması
            $b = $order(60000, 5, '2026-11-28 10:00:00', null, 'YB');   // barem dışı 5 desi → desi ortalaması
            $c = $order(60000, 7, '2026-11-28 10:00:00', null, 'YC');   // 7 desi geçmişi yok → PTT tarifesi 129,17 + KDV
            $d = $order(15000, 2, '2026-11-28 10:00:00', null, 'YD');   // barem 1 geçmişi yok → Tablo 2: 73,33 + KDV
            (new ProfitService($db))->recalculateOrders([$a, $b, $c, $d]);
            $got = [];
            foreach ([$a, $b, $c, $d] as $o) {
                $p = $db->one("SELECT shipping, trace FROM order_profit WHERE order_id=? AND is_current=1", [$o]);
                $got[] = [(int)$p['shipping'], $p['trace']];
            }
            $this->assertSame(7541, $got[0][0]);                       // 90,49 / 1,2
            $this->assertStringContainsString('200–349,99 TL barem aralığı, 5 desi', $got[0][1]);
            $this->assertSame(12500, $got[1][0]);                      // 150,00 / 1,2
            $this->assertStringContainsString('5 desi', $got[1][1]);
            $this->assertSame(12917, $got[2][0]);
            $this->assertStringContainsString('kargo tarifesi (7 desi)', $got[2][1]);
            $this->assertSame(7333, $got[3][0]);
            $this->assertStringContainsString('Tablo 2', $got[3][1]);
        });
    }
}
