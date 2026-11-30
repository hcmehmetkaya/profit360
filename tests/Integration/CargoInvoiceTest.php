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
        });
    }
}
