<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Core\Money;
use Profit360\Modules\ProfitEngine\ProfitService;

/**
 * Ortak analiz veri seti (dönem 2026-10-01 … 2026-10-10, önceki eşit dönem 2026-09-21 … 2026-09-30).
 * Mağaza kuralları: komisyon %20, kargo 36,00 (KDV dahil → 30,00), hizmet bedeli 0, iade kargosu 24,00 (→ 20,00).
 *
 *  O1 A 10-02  P1 ×1  300,00  → net 250,00  maliyet 100  kom 50  kargo 30  reklam 15 (dağıtılan) → katkı  55,00  ESTIMATED
 *  O2 A 10-03  P2 ×2  120,00 (1 iade) → net 100,00  maliyet 50  kom 20  kargo 30  iade 20       → katkı −20,00  ESTIMATED
 *  O3 A 10-04  P3 ×1   60,00 maliyetsiz → INCOMPLETE (net 50,00 yalnız satışta) ; o günkü 5,00 reklam O3'e dağıtılır
 *  O4 A 10-05  P2 ×1   60,00  → net 50,00   maliyet 50  kom 10  kargo 30                        → katkı −40,00  ESTIMATED
 *  O6 B 10-06  P1 ×1  240,00  → net 200,00  maliyet 100 kom 40  kargo 30 (gerçek hareket)       → katkı  30,00  FINALIZED
 *  O5 A 09-25  P1 ×1  300,00 (önceki dönem)                                                     → katkı  70,00
 *  Dağıtılamayan reklam: A 10-07 (satış yok) 20,00 + mağazasız 10-08 10,00 = 30,00
 *  Genel gider: 10-05 firma geneli 80,00 + 10-06 A 20,00 (+ silinmiş 999,99, önceki dönem 09-25 30,00)
 *  Ödeme: B PAY-1 10-09 156,00 ; O6 hareketleri vadesi +10 gün, ödenmemiş → bekleyen hakediş 156,00
 */
trait AnalyticsFixture
{
    protected function seedAnalytics(Db $db): array
    {
        $now = date('Y-m-d H:i:s');
        $rules = ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 0, 'return_shipping_estimate' => 2400];
        $sa = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY Mağaza', 'status' => 'active', 'rules' => $rules, 'created_at' => $now, 'updated_at' => $now]);
        $sb = $db->insert('stores', ['marketplace' => 'hepsiburada', 'name' => 'HB Mağaza', 'status' => 'active', 'rules' => $rules, 'created_at' => $now, 'updated_at' => $now]);
        $prod = function (string $sku, string $cat, string $brand, ?int $cost) use ($db, $now) {
            $id = $db->insert('products', ['sku' => $sku, 'barcode' => 'BC-' . $sku, 'name' => "Ürün $sku", 'category' => $cat, 'brand' => $brand, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
            if ($cost !== null) $db->insert('cost_versions', ['product_id' => $id, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => $cost, 'total' => $cost, 'source' => 'manual', 'created_at' => $now]);
            return $id;
        };
        $p1 = $prod('P1', 'Elektronik', 'Alfa', 10000);
        $p2 = $prod('P2', 'Ev', 'Beta', 5000);
        $p3 = $prod('P3', 'Ev', 'Beta', null);
        $n = 0;
        $order = function (int $store, string $mp, string $date, int $pid, string $sku, int $qty, int $price, int $returned = 0) use ($db, $now, &$n) {
            $n++;
            $oid = $db->insert('orders', ['store_id' => $store, 'marketplace' => $mp, 'external_key' => "PKG-$n", 'order_number' => "ON-$n", 'order_date' => "$date 12:00:00",
                'status' => $returned ? 'PARTIALLY_RETURNED' : 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => "L-$n", 'product_id' => $pid, 'sku' => $sku, 'barcode' => "BC-$sku", 'name' => "Ürün $sku",
                'qty' => $qty, 'unit_price' => $price, 'returned_qty' => $returned, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
            return $oid;
        };
        $o1 = $order($sa, 'trendyol', '2026-10-02', $p1, 'P1', 1, 30000);
        $o2 = $order($sa, 'trendyol', '2026-10-03', $p2, 'P2', 2, 12000, 1);
        $o3 = $order($sa, 'trendyol', '2026-10-04', $p3, 'P3', 1, 6000);
        $o4 = $order($sa, 'trendyol', '2026-10-05', $p2, 'P2', 1, 6000);
        $o5 = $order($sa, 'trendyol', '2026-09-25', $p1, 'P1', 1, 30000);
        $o6 = $order($sb, 'hepsiburada', '2026-10-06', $p1, 'P1', 1, 24000);
        $due = date('Y-m-d', strtotime('+10 days'));
        foreach ([['SALE', 24000], ['COMMISSION', -4800], ['SHIPPING', -3600]] as $i => [$t, $a])
            $db->insert('fin_transactions', ['store_id' => $sb, 'source' => 'test', 'external_id' => "o6-$i", 'type' => $t, 'amount' => $a, 'order_number' => 'ON-6', 'order_id' => $o6,
                'barcode' => 'BC-P1', 'tx_date' => '2026-10-07 00:00:00', 'due_date' => $due, 'payment_ref' => 'PAY-1', 'created_at' => $now, 'updated_at' => $now]);
        $db->insert('payouts', ['store_id' => $sb, 'payment_ref' => 'PAY-1', 'payment_date' => '2026-10-09', 'amount' => 15600, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[$sa, '2026-10-02', 1500], [$sa, '2026-10-04', 500], [$sa, '2026-10-07', 2000], [null, '2026-10-08', 1000]] as [$s, $d, $a])
            $db->insert('ad_spends', ['store_id' => $s, 'spend_date' => $d, 'amount' => $a, 'created_at' => $now]);
        $cat = (int)$db->val("SELECT id FROM expense_categories WHERE name='Kira'");
        foreach ([[null, '2026-10-05', 8000, null], [$sa, '2026-10-06', 2000, null], [null, '2026-10-07', 99999, $now], [null, '2026-09-25', 3000, null]] as [$s, $d, $a, $del])
            $db->insert('expenses', ['category_id' => $cat, 'description' => 'Gider', 'expense_date' => $d, 'amount' => $a, 'vat_bp' => 2000, 'store_id' => $s,
                'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $del]);
        (new ProfitService($db))->recalculateOrders([$o1, $o2, $o3, $o4, $o5, $o6]);
        return compact('sa', 'sb', 'p1', 'p2', 'p3', 'o1', 'o2', 'o3', 'o4', 'o5', 'o6');
    }

    protected static function period(array $extra = []): array { return $extra + ['date_from' => '2026-10-01', 'date_to' => '2026-10-10']; }

    protected static function k(?string $decimal): ?int { return $decimal === null ? null : Money::parse($decimal); }
}
