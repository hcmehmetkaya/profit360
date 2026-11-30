<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;

/** Firma veritabanına mağaza / ürün / sipariş tohumlama yardımcıları (Catalog, Orders, Alerts, Pricing testleri). */
trait SeedsCommerce
{
    protected function seedStore(Db $db, array $over = []): int
    {
        $now = date('Y-m-d H:i:s');
        return $db->insert('stores', $over + ['marketplace' => 'trendyol', 'name' => 'TY Mağaza', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            'rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 0]]);
    }

    protected function seedProduct(Db $db, string $sku, ?int $cost = null, array $over = []): int
    {
        $now = date('Y-m-d H:i:s');
        $pid = $db->insert('products', $over + ['sku' => $sku, 'barcode' => 'BC-' . $sku, 'name' => "Ürün $sku", 'vat_bp' => 2000, 'current_cost' => $cost, 'created_at' => $now, 'updated_at' => $now]);
        if ($cost !== null) $db->insert('cost_versions', ['product_id' => $pid, 'valid_from' => '2000-01-01 00:00:00', 'purchase' => $cost, 'total' => $cost, 'source' => 'manual', 'created_at' => $now]);
        return $pid;
    }

    /** @param array<array{0:int|null,1:int,2:int}> $lines [product_id, qty, unit_price] */
    protected function seedOrder(Db $db, int $storeId, string $no, string $date, array $lines, array $over = []): int
    {
        $now = date('Y-m-d H:i:s');
        $oid = $db->insert('orders', $over + ['store_id' => $storeId, 'marketplace' => 'trendyol', 'external_key' => "PKG-$no", 'order_number' => $no, 'order_date' => $date,
            'status' => 'DELIVERED', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as $i => [$pid, $qty, $price]) {
            $p = $pid ? $db->one("SELECT sku, barcode, name FROM products WHERE id=?", [$pid]) : ['sku' => "UNK-$no-$i", 'barcode' => null, 'name' => 'Eşleşmemiş ürün'];
            $db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => "L$i", 'product_id' => $pid, 'sku' => $p['sku'], 'barcode' => $p['barcode'], 'name' => $p['name'],
                'qty' => $qty, 'unit_price' => $price, 'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
        }
        return $oid;
    }

    /** Sahip + ek rol kullanıcısı (davet kabulü ile). */
    protected function inviteUser(array &$owner, string $email, string $role): array
    {
        [$st, $inv] = $this->call($owner, 'POST', '/api/v1/invitations', ['email' => $email, 'role' => $role]);
        $this->assertSame(200, $st, json_encode($inv, JSON_UNESCAPED_UNICODE));
        $u = $this->browser();
        [$st, $j] = $this->call($u, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'Ek Kullanıcı', 'password' => 'GucluSifre456']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return $u;
    }

    protected function setPlan(int $companyId, string $plan): void
    {
        \Profit360\Core\Db\Database::platform()->q("UPDATE subscriptions SET plan_code=?, status='active', current_period_end=DATE_ADD(NOW(), INTERVAL 20 DAY) WHERE company_id=?", [$plan, $companyId]);
    }
}
