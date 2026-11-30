<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;

/** Demo Modu: yalıtılmış demo firması, kurgusal ama hesaplanmış veri, belirlenimci tohum, sıfırlama. */
final class DemoTest extends ApiTestCase
{
    public function testDemoSeedComputesProfitAndIsIsolatedFromRealCompany(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'demo@demo.test', 'Gerçek Firma');
        $realId = $j['company_id'];
        $t0 = microtime(true);
        [$st, $me] = $this->call($s, 'POST', '/api/v1/demo/start');
        $this->assertSame(200, $st, json_encode($me, JSON_UNESCAPED_UNICODE));
        $demoId = $me['demo_company_id'];
        $this->assertNotSame($realId, $demoId);
        $this->assertTrue($me['company']['is_demo']);
        $this->assertSame(['*'], $me['subscription']['features'], 'demo: tüm özellikler açık, abonelik gerekmez');
        $this->assertSame(0, (int)Database::platform()->val("SELECT COUNT(*) FROM subscriptions WHERE company_id=?", [$demoId]));
        $this->assertLessThan(120, microtime(true) - $t0);

        $platform = Database::platform();
        $demo = $platform->one("SELECT * FROM companies WHERE id=?", [$demoId]);
        $real = $platform->one("SELECT * FROM companies WHERE id=?", [$realId]);
        $this->assertSame(1, (int)$demo['is_demo']);
        $this->assertNotSame($demo['db_name'], $real['db_name'], 'ayrı veritabanı');

        $stats = $this->inTenant($demoId, fn($db) => [
            'stores' => $db->all("SELECT marketplace, status, credentials_enc, rules FROM stores ORDER BY id"),
            'products' => (int)$db->val("SELECT COUNT(*) FROM products"),
            'manufactured' => (int)$db->val("SELECT COUNT(*) FROM products WHERE is_manufactured=1"),
            'no_cost' => (int)$db->val("SELECT COUNT(*) FROM products p WHERE NOT EXISTS (SELECT 1 FROM cost_versions c WHERE c.product_id=p.id)"),
            'prod_cost_components' => (int)$db->val("SELECT COUNT(*) FROM cost_versions c JOIN products p ON p.id=c.product_id WHERE p.is_manufactured=1 AND c.raw_material>0 AND c.labor>0"),
            'orders' => (int)$db->val("SELECT COUNT(*) FROM orders"),
            'demo_orders' => (int)$db->val("SELECT COUNT(*) FROM orders WHERE is_demo=1"),
            'days' => (int)$db->val("SELECT COUNT(DISTINCT DATE(order_date)) FROM orders"),
            'cancelled' => (int)$db->val("SELECT COUNT(*) FROM orders WHERE status='CANCELLED'"),
            'returned' => (int)$db->val("SELECT COUNT(*) FROM orders WHERE status='RETURNED'"),
            'profit_rows' => (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE is_current=1"),
            'with_profit' => (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE is_current=1 AND contribution_profit IS NOT NULL"),
            'incomplete' => (int)$db->val("SELECT COUNT(*) FROM order_profit WHERE is_current=1 AND status='INCOMPLETE'"),
            'statuses' => array_column($db->all("SELECT status, COUNT(*) n FROM order_profit WHERE is_current=1 GROUP BY status"), 'n', 'status'),
            'tx_types' => array_column($db->all("SELECT DISTINCT type FROM fin_transactions"), 'type'),
            'review' => (int)$db->val("SELECT COUNT(*) FROM fin_transactions WHERE needs_review=1"),
            'payout_diff' => (int)$db->val("SELECT COUNT(*) FROM payouts WHERE status='difference'"),
            'expenses' => (int)$db->val("SELECT COUNT(*) FROM expenses"),
            'ads' => (int)$db->val("SELECT COUNT(*) FROM ad_spends"),
            'summary_profit' => (int)$db->val("SELECT SUM(contribution_profit) FROM daily_summary"),
        ]);
        $this->assertSame(['trendyol', 'hepsiburada'], array_column($stats['stores'], 'marketplace'));
        foreach ($stats['stores'] as $st) { $this->assertSame('active', $st['status']); $this->assertNull($st['credentials_enc']); $this->assertNotEmpty(json_decode($st['rules'], true)); }
        $this->assertSame(40, $stats['products']);
        $this->assertGreaterThanOrEqual(5, $stats['manufactured']);
        $this->assertGreaterThanOrEqual(5, $stats['prod_cost_components']);
        $this->assertSame(2, $stats['no_cost']);
        $this->assertSame(90, $stats['days']);
        $this->assertGreaterThan(600, $stats['orders']);
        $this->assertSame($stats['orders'], $stats['demo_orders']);
        $this->assertGreaterThan(0, $stats['cancelled']);
        $this->assertGreaterThan(0, $stats['returned']);
        $this->assertSame($stats['orders'], $stats['profit_rows'], 'her sipariş hesaplandı');
        $this->assertGreaterThan((int)($stats['orders'] * 0.8), $stats['with_profit']);
        $this->assertGreaterThan(0, $stats['incomplete'], 'maliyetsiz ürünler eksik veri uyarısı üretir');
        $this->assertArrayHasKey('ESTIMATED', $stats['statuses']);
        $this->assertTrue(isset($stats['statuses']['RECONCILED']) || isset($stats['statuses']['FINALIZED']));
        foreach (['SALE', 'COMMISSION', 'SHIPPING', 'SERVICE_FEE', 'WITHHOLDING', 'PAYMENT', 'RETURN', 'RETURN_SHIPPING'] as $t) $this->assertContains($t, $stats['tx_types'], $t);
        $this->assertGreaterThan(0, $stats['payout_diff']);
        $this->assertGreaterThan(0, $stats['expenses']);
        $this->assertGreaterThan(0, $stats['ads']);
        $this->assertNotSame(0, $stats['summary_profit']);

        // gerçek firmanın veritabanında demo verisi YOK
        $this->inTenant($realId, function ($db) {
            $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM orders"));
            $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM products"));
            $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM stores"));
        });

        // kullanıcı başına tek demo: ikinci çağrı aynı firmayı açar
        [$st, $me2] = $this->call($s, 'POST', '/api/v1/demo/start');
        $this->assertSame($demoId, $me2['demo_company_id']);
        $this->assertSame(1, (int)$platform->val("SELECT COUNT(*) FROM companies WHERE created_by=? AND is_demo=1", [$j['user_id']]));

        // başka kullanıcı bu demo firmasına geçemez
        $x = $this->browser(); $this->register($x, 'other@demo.test', 'Başka');
        [$st] = $this->call($x, 'POST', '/api/v1/companies/switch', ['company_id' => $demoId]);
        $this->assertSame(403, $st);

        // gerçek firmada demo sıfırlama yasak
        $this->call($s, 'POST', '/api/v1/companies/switch', ['company_id' => $realId]);
        [$st] = $this->call($s, 'POST', '/api/v1/demo/reset');
        $this->assertSame(403, $st);

        // sıfırlama: kullanıcı değişikliği silinir, aynı (belirlenimci) veri yeniden üretilir
        $this->call($s, 'POST', '/api/v1/companies/switch', ['company_id' => $demoId]);
        $sig = fn() => $this->inTenant($demoId, fn($db) => [(int)$db->val("SELECT COUNT(*) FROM orders"), (int)$db->val("SELECT COUNT(*) FROM order_lines"), (int)$db->val("SELECT SUM(unit_price*qty) FROM order_lines"), (int)$db->val("SELECT COUNT(*) FROM fin_transactions")]);
        $before = $sig();
        $this->inTenant($demoId, fn($db) => $db->q("DELETE FROM products WHERE sku='DEMO-001'"));
        [$st, $r] = $this->call($s, 'POST', '/api/v1/demo/reset');
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->inTenant($demoId, fn($db) => (int)$db->val("SELECT COUNT(*) FROM products WHERE sku='DEMO-001'")));
        $this->assertSame($before, $sig(), 'aynı tohum aynı veriyi üretir');
    }
}
