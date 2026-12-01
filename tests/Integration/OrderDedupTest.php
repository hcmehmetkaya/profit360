<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Marketplace\Dto\NormalizedLine;
use Profit360\Modules\Marketplace\Dto\NormalizedOrder;
use Profit360\Modules\Marketplace\Import\OrdersImportHandler;
use Profit360\Modules\Marketplace\IngestService;

/** V0.8.2: eski siparişler Excel ile aktarılırken çift sayım olmaz (iki yönlü). */
final class OrderDedupTest extends ApiTestCase
{
    private static function apiOrder(string $pkg, string $num, string $date): NormalizedOrder
    {
        return new NormalizedOrder(externalKey: $pkg, orderNumber: $num, orderDate: $date, status: 'DELIVERED',
            lines: [new NormalizedLine("$pkg-1", 'SKU1', 'BAR1', 'Ürün', 1, 20000)], raw: ['p' => $pkg], rawSource: 'trendyol.order');
    }

    public function testExcelImportAndApiDoNotDoubleCount(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'mukerrer@test.test', 'Mükerrer');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 0, 'service_fee_estimate' => 0]]);
            $store = $db->one("SELECT * FROM stores WHERE id=?", [$sid]);
            // 1) API'den gelmiş sipariş N1
            $api = new IngestService($store, 'api', $db); $api->ingestOrders([self::apiOrder('PKG1', 'N1', '2026-11-20 10:00:00')]); $api->finish();

            // 2) Excel: N1 (API'de var → atlanmalı) + N0 (eski, yeni oluşmalı)
            $row = fn(string $n, string $d) => ['order_number' => $n, 'order_date' => $d, 'sku' => 'SKU1', 'barcode' => 'BAR1', 'product_name' => 'Ürün', 'qty' => '1', 'unit_price' => '200,00'];
            $ctx = new ImportContext(null, null, 'import');
            (new OrdersImportHandler())->process([2 => $row('N1', '20.11.2026 10:00'), 3 => $row('N0', '01.09.2026 10:00')], ['store_id' => $sid], $ctx);
            $this->assertSame([1, 1, 1], [$ctx->stats['created'], $ctx->stats['skipped'], $ctx->stats['already_from_api']]);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM orders WHERE order_number='N1'"), 'N1 iki kez sayılmadı');
            $this->assertSame('imp:N0', $db->val("SELECT external_key FROM orders WHERE order_number='N0'"));

            // finans hareketi aktarılan eski siparişe bağlanır
            $db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'test', 'external_id' => 'S0', 'type' => 'SALE', 'amount' => 20000, 'order_number' => 'N0', 'tx_date' => '2026-09-10', 'created_at' => $now, 'updated_at' => $now]);
            (new IngestService($store, 'api', $db))->relinkUnmatched(1000);
            $impId = (int)$db->val("SELECT id FROM orders WHERE order_number='N0'");
            $this->assertSame($impId, (int)$db->val("SELECT order_id FROM fin_transactions WHERE external_id='S0'"));

            // 3) Aynı Excel tekrar: mükerrer yok
            $ctx2 = new ImportContext(null, null, 'import');
            (new OrdersImportHandler())->process([2 => $row('N1', '20.11.2026 10:00'), 3 => $row('N0', '01.09.2026 10:00')], ['store_id' => $sid], $ctx2);
            $this->assertSame(2, (int)$db->val("SELECT COUNT(*) FROM orders"));

            // 4) N0 sonradan API'den gelirse aktarılan kayıt kaldırılır, hareket API siparişine bağlanır
            $api2 = new IngestService($store, 'api', $db); $api2->ingestOrders([self::apiOrder('PKG0', 'N0', '2026-09-01 10:00:00')]); $api2->finish();
            $this->assertSame(['PKG0'], array_column($db->all("SELECT external_key FROM orders WHERE order_number='N0'"), 'external_key'));
            $newId = (int)$db->val("SELECT id FROM orders WHERE order_number='N0'");
            $this->assertSame($newId, (int)$db->val("SELECT order_id FROM fin_transactions WHERE external_id='S0'"));
            $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE order_id=? AND is_current=1", [$impId]));
        });
    }
}
