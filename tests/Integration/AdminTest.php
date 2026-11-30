<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\FeatureFlags;

/** Super Admin API: yetki, finans verisi gizliliği (destek erişimi), firma/kullanıcı yönetimi, metrikler, bakım modu, işler, denetim. */
final class AdminTest extends ApiTestCase
{
    use CommercialHelpers;

    public function testNonSuperadminGets403AndAnonymous401(): void
    {
        $u = $this->browser();
        $j = $this->register($u, 'normal@admin.test', 'Normal');
        foreach ([['GET', '/admin/metrics'], ['GET', '/admin/companies'], ['GET', '/admin/companies/' . $j['company_id']], ['POST', '/admin/companies/' . $j['company_id'] . '/suspend'],
                     ['PUT', '/admin/companies/' . $j['company_id'] . '/subscription'], ['GET', '/admin/plans'], ['POST', '/admin/coupons'], ['GET', '/admin/payments'],
                     ['POST', '/admin/payments/1/approve'], ['GET', '/admin/users'], ['POST', '/admin/users/1/disable'], ['GET', '/admin/tickets'], ['GET', '/admin/integration-errors'],
                     ['GET', '/admin/jobs'], ['POST', '/admin/jobs/1/retry'], ['GET', '/admin/health'], ['PUT', '/admin/maintenance'], ['GET', '/admin/feature-flags'],
                     ['PUT', '/admin/feature-flags/x_y'], ['GET', '/admin/audit']] as [$m, $p]) {
            [$st] = $this->call($u, $m, '/api/v1' . $p, $m === 'GET' ? [] : ['x' => 1]);
            $this->assertSame(403, $st, "$m $p");
        }
        $anon = $this->browser();
        [$st] = $this->call($anon, 'GET', '/api/v1/admin/metrics');
        $this->assertSame(401, $st);
        $this->assertSame(0, (int)Database::platform()->val("SELECT COUNT(*) FROM audit_log WHERE actor_type='superadmin'"));
    }

    public function testAdminCannotReadTenantFinancialsWithoutGrant(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'owner@grant.test', 'Gizli Finans');
        $cid = $j['company_id'];
        $this->inTenant($cid, function ($db) {
            $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            $db->q("INSERT INTO daily_summary(day, store_id, orders, incomplete_orders, loss_orders, units_sold, units_returned, gross_sales, sales_incl_vat, net_sales, complete_net_sales, product_cost, commission, shipping,
                    service_fee, packaging, return_cost, ad_cost, other_direct, contribution_profit, withholding, expected_payout, updated_at) VALUES (CURDATE(), 1, 3, 0, 0, 3, 0, 120000, 120000, 100000, 100000, 40000, 20000, 9000, 0, 0, 0, 0, 0, 31000, 1000, 80000, NOW())");
        });
        $sa = $this->superadmin('sa@grant.test');
        [$st, $d] = $this->call($sa, 'GET', '/api/v1/admin/companies/' . $cid);
        $this->assertSame(200, $st);
        $this->assertNull($d['financial_summary'], 'erişim izni yokken finans verisi yok');
        $this->assertNull($d['support_access']);
        $this->assertArrayNotHasKey('db_name', $d['company']);
        $this->assertStringNotContainsString('31000', json_encode($d));
        $this->assertStringNotContainsString('310.00', json_encode($d));

        // yalnız firma sahibi izin verebilir; geçersiz süre reddedilir
        [$st] = $this->call($o, 'POST', '/api/v1/support/access-grants', ['hours' => 5, 'reason' => 'Destek talebi #1']);
        $this->assertSame(422, $st);
        [$st, $g] = $this->call($o, 'POST', '/api/v1/support/access-grants', ['hours' => 24, 'reason' => 'Destek talebi #1 inceleme']);
        $this->assertSame(200, $st, json_encode($g));
        $this->assertTrue($g['active']);

        [$st, $d] = $this->call($sa, 'GET', '/api/v1/admin/companies/' . $cid);
        $this->assertNotNull($d['financial_summary']);
        $this->assertSame('310.00', $d['financial_summary']['last_30_days']['contribution_profit']);
        $this->assertSame('31.00', $d['financial_summary']['last_30_days']['margin_pct']);
        $this->assertArrayNotHasKey('orders_list', $d['financial_summary']);
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM audit_log WHERE action='admin.support_data_viewed' AND company_id=?", [$cid]));
        [$st, $grants] = $this->call($sa, 'GET', '/api/v1/admin/support-access-grants');
        $this->assertSame(200, $st);
        $this->assertSame($g['id'], (int)$grants['data'][0]['id']);

        // geri alınınca tekrar kapalı
        [$st] = $this->call($o, 'DELETE', '/api/v1/support/access-grants/' . $g['id']);
        $this->assertSame(200, $st);
        [, $d] = $this->call($sa, 'GET', '/api/v1/admin/companies/' . $cid);
        $this->assertNull($d['financial_summary']);
        // süresi dolmuş izin de geçersiz
        Database::platform()->q("INSERT INTO support_access_grants(company_id, granted_by, reason, expires_at, created_at) VALUES(?,?,?,DATE_SUB(NOW(), INTERVAL 1 HOUR), NOW())", [$cid, $j['user_id'], 'eski']);
        [, $d] = $this->call($sa, 'GET', '/api/v1/admin/companies/' . $cid);
        $this->assertNull($d['financial_summary']);
    }

    public function testCompanySuspendActivateAndSubscriptionEdit(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'owner@suspend.test', 'Askı Firma');
        $cid = $j['company_id'];
        $sa = $this->superadmin('sa@suspend.test');
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/companies/$cid/suspend", []);
        $this->assertSame(422, $st, 'gerekçe zorunlu');
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/companies/$cid/suspend", ['reason' => 'Ödeme itirazı']);
        $this->assertSame(200, $st);
        [$st, $e] = $this->call($o, 'PUT', '/api/v1/company', ['name' => 'Yeni']);
        $this->assertSame(423, $st);
        [$st] = $this->call($o, 'GET', '/api/v1/company');
        $this->assertSame(200, $st, 'askıdaki firma okuyabilir');
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/companies/$cid/activate");
        $this->assertSame(200, $st);
        [$st] = $this->call($o, 'PUT', '/api/v1/company', ['name' => 'Yeni']);
        $this->assertSame(200, $st);

        [$st] = $this->call($sa, 'PUT', "/api/v1/admin/companies/$cid/subscription", ['plan_code' => 'business', 'extend_days' => 30]);
        $this->assertSame(422, $st, 'gerekçe zorunlu');
        [$st, $s] = $this->call($sa, 'PUT', "/api/v1/admin/companies/$cid/subscription", ['plan_code' => 'business', 'extend_days' => 30, 'custom_limits' => ['stores' => 25], 'reason' => 'Pilot müşteri']);
        $this->assertSame(200, $st, json_encode($s, JSON_UNESCAPED_UNICODE));
        $this->assertSame('active', $s['subscription']['status']);
        [, $me] = $this->call($o, 'GET', '/api/v1/auth/me');
        $this->assertSame('business', $me['subscription']['plan']);
        $this->assertSame(25, $me['subscription']['limits']['stores']);
        $this->assertSame('superadmin', Database::platform()->val("SELECT actor_type FROM audit_log WHERE action='admin.subscription_updated' AND company_id=?", [$cid]));
        [, $list] = $this->call($sa, 'GET', '/api/v1/admin/companies', ['q' => 'owner@suspend.test']);
        $this->assertSame(1, $list['meta']['total']);
        $this->assertSame('active', $list['data'][0]['subscription_status']);
    }

    public function testMetricsMrrChurnAndPlanDistribution(): void
    {
        $sa = $this->superadmin('sa@metrics.test');
        [, $base] = $this->call($sa, 'GET', '/api/v1/admin/metrics');
        $a = $this->browser(); $ja = $this->register($a, 'm1@metrics.test', 'M1');
        $b = $this->browser(); $jb = $this->register($b, 'm2@metrics.test', 'M2');
        $c = $this->browser(); $jc = $this->register($c, 'm3@metrics.test', 'M3');
        $fut = date('Y-m-d H:i:s', strtotime('+10 days'));
        $this->setSub($ja['company_id'], ['plan_code' => 'pro', 'status' => 'active', 'billing_period' => 'monthly', 'current_period_end' => $fut]);          // 799,00
        $this->setSub($jb['company_id'], ['plan_code' => 'start', 'status' => 'active', 'billing_period' => 'yearly', 'current_period_end' => $fut]);         // 12×399/12 = 399,00
        $this->setSub($jc['company_id'], ['status' => 'expired', 'current_period_end' => date('Y-m-d H:i:s', strtotime('-10 days'))]);
        Database::platform()->insert('subscription_events', ['company_id' => $jc['company_id'], 'type' => 'expired', 'from_plan' => 'pro', 'data' => ['from_status' => 'past_due'], 'created_at' => date('Y-m-d H:i:s')]);
        [$st, $m] = $this->call($sa, 'GET', '/api/v1/admin/metrics');
        $this->assertSame(200, $st);
        $toK = fn(string $d) => (int)str_replace('.', '', $d);
        $this->assertSame($toK($base['mrr']) + 79900 + 39900, $toK($m['mrr']));
        $this->assertSame($toK($m['mrr']) * 12, $toK($m['arr']));
        $this->assertSame($base['subscriptions']['active'] + 2, $m['subscriptions']['active']);
        $this->assertSame(1, $m['churned_30d']);
        $this->assertSame(\Profit360\Core\Money::bpToDecimal(\Profit360\Core\Money::ratioBp(1, $m['subscriptions']['active'] + 1)), $m['churn_30d_pct']);
        $dist = array_column($m['plan_distribution'], 'count', 'plan');
        $this->assertGreaterThanOrEqual(1, $dist['pro']);
        // demo firmaları MRR'a girmez
        Database::platform()->q("UPDATE companies SET is_demo=1 WHERE id=?", [$ja['company_id']]);
        [, $m2] = $this->call($sa, 'GET', '/api/v1/admin/metrics');
        $this->assertSame($toK($m['mrr']) - 79900, $toK($m2['mrr']));
        Database::platform()->q("UPDATE companies SET is_demo=0 WHERE id=?", [$ja['company_id']]);
    }

    public function testPlansUsersMaintenanceFlagsJobsHealthAudit(): void
    {
        $sa = $this->superadmin('sa@ops.test');
        // paket CRUD
        [$st, $p] = $this->call($sa, 'POST', '/api/v1/admin/plans', ['code' => 'mini', 'name' => 'MINI', 'price_monthly' => '199,90', 'limits' => ['stores' => 1, 'orders_per_month' => 300, 'users' => 1, 'companies' => 1], 'features' => ['profit', 'costs']]);
        $this->assertSame(200, $st, json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertSame(19990, (int)$p['plan']['price_monthly']);
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/plans', ['code' => 'bad', 'name' => 'Bad', 'limits' => ['stores' => 1, 'orders_per_month' => 1, 'users' => 1, 'companies' => 1], 'features' => ['uçmak']]);
        $this->assertSame(422, $st);
        [$st, $p] = $this->call($sa, 'PUT', '/api/v1/admin/plans/mini', ['price_monthly' => '249.00', 'is_public' => false]);
        $this->assertSame(200, $st);
        $this->assertSame(24900, (int)$p['plan']['price_monthly']);
        [, $pub] = $this->call($sa, 'GET', '/api/v1/billing/plans');
        $this->assertNotContains('mini', array_column($pub['plans'], 'code'));
        [$st, $del] = $this->call($sa, 'DELETE', '/api/v1/admin/plans/mini');
        $this->assertTrue($del['deleted']);
        [, $del] = $this->call($sa, 'DELETE', '/api/v1/admin/plans/pro');
        $this->assertTrue($del['deactivated'], 'kullanımdaki paket silinmez, pasifleşir');
        Database::platform()->q("UPDATE plans SET active=1, is_public=1 WHERE code='pro'");

        // kullanıcı devre dışı → giriş yapamaz; kendini devre dışı bırakamaz
        $u = $this->browser(); $ju = $this->register($u, 'victim@ops.test', 'Kurban');
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/users/' . $ju['user_id'] . '/disable', ['reason' => 'Kötüye kullanım']);
        $this->assertSame(200, $st);
        [$st] = $this->call($u, 'GET', '/api/v1/auth/me');
        $this->assertSame(401, $st);
        $x = $this->browser();
        [$st] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'victim@ops.test', 'password' => 'GucluSifre123']);
        $this->assertSame(401, $st);
        $this->call($sa, 'POST', '/api/v1/admin/users/' . $ju['user_id'] . '/enable');
        [$st] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'victim@ops.test', 'password' => 'GucluSifre123']);
        $this->assertSame(200, $st);
        $saId = (int)Database::platform()->val("SELECT id FROM users WHERE email='sa@ops.test'");
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/users/$saId/disable");
        $this->assertSame(403, $st);

        // bakım modu: normal kullanıcı 503, super admin çalışır
        [$st] = $this->call($sa, 'PUT', '/api/v1/admin/maintenance', ['enabled' => true, 'message' => 'Güncelleme']);
        $this->assertSame(200, $st);
        [$st, $e] = $this->call($x, 'GET', '/api/v1/company');
        $this->assertSame(503, $st);
        [$st] = $this->call($sa, 'GET', '/api/v1/admin/health');
        $this->assertSame(200, $st);
        $this->call($sa, 'PUT', '/api/v1/admin/maintenance', ['enabled' => false]);
        [$st] = $this->call($x, 'GET', '/api/v1/company');
        $this->assertSame(200, $st);

        // özellik bayrağı
        [$st] = $this->call($sa, 'PUT', '/api/v1/admin/feature-flags/new_reports', ['enabled' => false, 'rule' => ['plans' => ['pro']], 'description' => 'Yeni raporlar']);
        $this->assertSame(200, $st);
        $this->assertTrue(FeatureFlags::enabled('new_reports', null, 'pro'));
        $this->assertFalse(FeatureFlags::enabled('new_reports', null, 'start'));
        [, $flags] = $this->call($sa, 'GET', '/api/v1/admin/feature-flags');
        $byKey = array_column($flags['data'], 'enabled', 'key');
        $this->assertFalse($byKey['billing_iyzico'], 'iyzico bayrağı varsayılan kapalı');

        // dead iş yeniden denenir
        Database::platform()->q("INSERT INTO jobs(company_id, type, payload, status, attempts, max_attempts, run_at, created_at, finished_at, last_error) VALUES(NULL,'x.test','{}','dead',5,5,NOW(),NOW(),NOW(),'hata')");
        $jid = (int)Database::platform()->val("SELECT MAX(id) FROM jobs");
        [, $jobs] = $this->call($sa, 'GET', '/api/v1/admin/jobs', ['status' => 'dead']);
        $this->assertContains($jid, array_map('intval', array_column($jobs['data'], 'id')));
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/jobs/$jid/retry");
        $this->assertSame(200, $st);
        $this->assertSame('queued', Database::platform()->val("SELECT status FROM jobs WHERE id=?", [$jid]));
        [$st] = $this->call($sa, 'POST', "/api/v1/admin/jobs/$jid/retry");
        $this->assertSame(422, $st);
        Database::platform()->q("DELETE FROM jobs WHERE id=?", [$jid]);

        [$st, $h] = $this->call($sa, 'GET', '/api/v1/admin/health');
        $this->assertTrue($h['db']['ok']);
        $this->assertArrayHasKey('backlog', $h['queue']);
        $this->assertArrayHasKey('oldest_queued_age_seconds', $h['queue']);
        $this->assertArrayHasKey('failed', $h['mail']);
        $this->assertArrayHasKey('free_bytes', $h['disk']);

        // her mutasyon superadmin olarak denetim kaydında
        [, $audit] = $this->call($sa, 'GET', '/api/v1/admin/audit', ['actor_type' => 'superadmin', 'per_page' => 200]);
        $actions = array_column($audit['data'], 'action');
        foreach (['admin.plan_created', 'admin.plan_updated', 'admin.plan_deleted', 'admin.user_disabled', 'admin.user_enabled', 'admin.maintenance', 'admin.feature_flag', 'admin.job_retried'] as $a)
            $this->assertContains($a, $actions, $a);
    }
}
