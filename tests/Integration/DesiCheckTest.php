<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;

/** Desi kontrolü: faturalanan desi > siparişteki desi → beklenen tutara göre fazla ödeme (itiraz adayı). */
final class DesiCheckTest extends ApiTestCase
{
    public function testHigherBilledDesiProducesExcessAgainstLearnedExpected(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'desi@test.test', 'Desi');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s'); $n = 0;
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $pid = $db->insert('products', ['sku' => 'DOLAP', 'barcode' => 'DOLAP', 'name' => 'Dolap', 'created_at' => $now, 'updated_at' => $now]);
            $order = function (int $unitIncl, int $orderDesi, int $billedDesi, int $billedIncl, string $date) use ($db, $sid, $pid, $now, &$n) {
                $n++;
                $oid = $db->insert('orders', ['store_id' => $sid, 'marketplace' => 'trendyol', 'external_key' => "P$n", 'order_number' => "N$n", 'order_date' => $date, 'status' => 'DELIVERED',
                    'cargo_provider' => 'PTT Kargo Marketplace', 'cargo_desi' => $orderDesi, 'created_at' => $now, 'updated_at' => $now]);
                $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => "L$n", 'product_id' => $pid, 'sku' => 'DOLAP', 'barcode' => 'DOLAP', 'name' => 'Dolap', 'qty' => 1,
                    'unit_price' => $unitIncl, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
                $db->insert('fin_transactions', ['store_id' => $sid, 'order_id' => $oid, 'order_number' => "N$n", 'source' => 'trendyol.cargo_item', 'external_id' => "DDF1:$n", 'type' => 'SHIPPING',
                    'raw_type' => 'Gönderi Kargo Bedeli', 'amount' => -$billedIncl, 'vat_included' => 1, 'vat_bp' => 2000, 'cargo_desi' => $billedDesi, 'tx_date' => $date, 'created_at' => $now, 'updated_at' => $now]);
            };
            // referans: 350 TL üstü, 5 desi → çoğunlukla 120,00
            foreach ([12000, 12000, 12000, 12000, 13000] as $i => $a) $order(60000, 5, 5, $a, '2026-11-0' . ($i + 1) . ' 10:00:00');
            // referans: 200–349,99 barem, 5 desi → 90,49
            for ($i = 0; $i < 5; $i++) $order(25030, 5, 5, 9049, '2026-11-1' . $i . ' 10:00:00');
            $order(60000, 5, 10, 20000, '2026-11-26 10:00:00');   // barem dışı: 5 desi sipariş, 10 desi fatura → 80,00 fazla
            $order(25030, 5, 8, 9049, '2026-11-26 11:00:00');     // barem: desi farkı tutarı değiştirmemiş → 0
            $order(60000, 7, 7, 15000, '2026-11-26 12:00:00');    // eşit desi → listede yok
        });
        [$st, $r] = $this->call($s, 'GET', '/api/v1/settlements/desi-check', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
        $this->assertSame(200, $st, json_encode($r));
        $this->assertSame([13, 2, 0, '80.00'], [$r['summary']['checked'], $r['summary']['higher'], $r['summary']['lower'], $r['summary']['excess_total']]);
        $this->assertSame(['5', '10', '200.00', '120.00', 'learned', '80.00'], [(string)$r['data'][0]['order_desi'], (string)$r['data'][0]['billed_desi'],
            $r['data'][0]['billed'], $r['data'][0]['expected'], $r['data'][0]['expected_basis'], $r['data'][0]['excess']]);
        $this->assertSame(['0.00', '90.49'], [$r['data'][1]['excess'], $r['data'][1]['expected']]);
        $this->assertSame([2, '80.00'], [$r['products'][0]['count'], $r['products'][0]['excess']]);
    }
}
