<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Modules\Alerts\AlertRules;
use Profit360\Modules\Alerts\AlertService;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Uyarılar: tekilleştirme (dedupe), koşul kalkınca çözülme, deterministik kurallar, olay dinleyicisi, API. */
final class AlertsTest extends ApiTestCase
{
    use SeedsCommerce;

    public function testDedupeDismissAndResolveLifecycle(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'al1@test.test', 'Uyarı 1');
        $this->inTenant($c['company_id'], function (Db $db) {
            $a = AlertService::raise('missing_cost', 'warning', 'Başlık 1', 'Gövde', 'missing_cost', '/app/products?missing_cost=1');
            $b = AlertService::raise('missing_cost', 'warning', 'Başlık 2', 'Gövde 2', 'missing_cost', '/app/products?missing_cost=1');
            $this->assertSame($a, $b);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM alerts"));
            $this->assertSame('Başlık 2', $db->val("SELECT title FROM alerts WHERE id=?", [$a]));
            // kapatılmış uyarı koşul sürse de yeniden açılmaz
            $db->q("UPDATE alerts SET status='dismissed' WHERE id=?", [$a]);
            AlertService::raise('missing_cost', 'warning', 'Başlık 3', null, 'missing_cost');
            $this->assertSame('dismissed', $db->val("SELECT status FROM alerts WHERE id=?", [$a]));
            // koşul kalkınca çözülür; tekrar ederse yeniden açılır
            $this->assertSame(1, AlertService::reconcile('missing_cost', []));
            $this->assertSame('resolved', $db->val("SELECT status FROM alerts WHERE id=?", [$a]));
            $this->assertNotNull($db->val("SELECT resolved_at FROM alerts WHERE id=?", [$a]));
            AlertService::raise('missing_cost', 'warning', 'Yeniden', null, 'missing_cost');
            $r = $db->one("SELECT * FROM alerts WHERE id=?", [$a]);
            $this->assertSame('open', $r['status']);
            $this->assertNull($r['resolved_at']);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM alerts"));
            // farklı kaynak (PROFIT AI) kural uyarılarını çözmez
            AlertService::raise('loss_product', 'info', 'AI önerisi', null, 'ai:loss:1', null, null, null, [], 'ai');
            AlertService::reconcile('loss_product', []);
            $this->assertSame('open', $db->val("SELECT status FROM alerts WHERE dedupe_key='ai:loss:1'"));
        });
    }

    public function testRulesRaiseAndResolveDeterministically(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'al2@test.test', 'Uyarı 2');
        $cid = $c['company_id'];
        [$sid, $nocost, $oids] = $this->inTenant($cid, function (Db $db) {
            $sid = $this->seedStore($db);
            $loss = $this->seedProduct($db, 'ZARAR', 40000);
            $ok = $this->seedProduct($db, 'IYI', 5000);
            $nocost = $this->seedProduct($db, 'MALIYETSIZ');
            $oids = [];
            // önceki dönem (8–37 gün önce): komisyon %20 ; son 7 gün: satır komisyonu %25 → etkin oran +5 puan
            for ($i = 0; $i < 5; $i++) $oids[] = $this->seedOrder($db, $sid, "P$i", date('Y-m-d 10:00:00', strtotime('-' . (10 + $i) . ' days')), [[$ok, 1, 30000]]);
            for ($i = 0; $i < 5; $i++) {
                $o = $this->seedOrder($db, $sid, "R$i", date('Y-m-d 10:00:00', strtotime('-' . (1 + $i) . ' days')), [[$ok, 1, 30000]]);
                $db->q("UPDATE order_lines SET commission_bp=2500 WHERE order_id=?", [$o]);
                $oids[] = $o;
            }
            $oids[] = $this->seedOrder($db, $sid, 'Z1', date('Y-m-d 10:00:00', strtotime('-2 days')), [[$loss, 1, 30000]]);
            $oids[] = $this->seedOrder($db, $sid, 'M1', date('Y-m-d 10:00:00', strtotime('-2 days')), [[$nocost, 1, 30000]]);
            (new ProfitService($db))->recalculateOrders($oids);
            $now = date('Y-m-d H:i:s');
            $db->insert('payouts', ['store_id' => $sid, 'payment_ref' => 'HK-1', 'payment_date' => date('Y-m-d', strtotime('-3 days')), 'amount' => 95000, 'expected_amount' => 100000,
                'status' => 'difference', 'difference' => -5000, 'created_at' => $now, 'updated_at' => $now]);
            $this->seedStore($db, ['name' => 'Kopuk Mağaza', 'status' => 'auth_failed']);
            return [$sid, $nocost, $oids];
        });
        Database::platform()->q("UPDATE subscriptions SET trial_ends_at=DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE company_id=?", [$cid]);

        $res = $this->inTenant($cid, fn() => (new AlertRules())->evaluate());
        $this->assertSame(1, $res['loss_product']);
        $this->assertSame(1, $res['missing_cost']);
        $this->assertSame(1, $res['commission_changed']);
        $this->assertSame(1, $res['payout_difference']);
        $this->assertSame(1, $res['store_disconnected']);
        $this->assertSame(1, $res['subscription_expiring']);
        $this->assertSame(0, $res['shipping_increase']);

        [$st, $j] = $this->call($s, 'GET', '/api/v1/alerts');
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $by = array_column($j['data'], null, 'rule');
        $this->assertSame('/app/products?missing_cost=1', $by['missing_cost']['action_url']);
        $this->assertSame('1 satılan ürünün maliyeti eksik', $by['missing_cost']['title']);
        $this->assertSame('critical', $by['loss_product']['severity']);
        $this->assertStringContainsString('Ürün ZARAR', $by['loss_product']['body']);
        $this->assertStringContainsString('arttı', $by['commission_changed']['title']);
        $this->assertSame('24.17', $by['commission_changed']['data']['recent_rate_pct'], '(5 × 62,50 + 50) / 1500');
        $this->assertSame('20.00', $by['commission_changed']['data']['prior_rate_pct']);
        $this->assertStringContainsString('inceleme gerekli', $by['payout_difference']['body']);
        $this->assertSame('Kopuk Mağaza: mağaza bağlantısı koptu', $by['store_disconnected']['title']);
        $this->assertSame('/app/billing', $by['subscription_expiring']['action_url']);
        $this->assertSame('critical', $j['data'][0]['severity'], 'kritikler önce');
        $this->assertSame(6, $j['meta']['unread']);

        // ikinci değerlendirme: mükerrer uyarı yok
        $this->inTenant($cid, fn() => (new AlertRules())->evaluate());
        [, $j] = $this->call($s, 'GET', '/api/v1/alerts', ['status' => 'all']);
        $this->assertSame(6, $j['meta']['total']);

        // koşullar düzelir → uyarılar çözülür
        $this->call($s, 'POST', "/api/v1/products/$nocost/costs", ['total' => '50']);
        $this->drainQueue();
        $this->inTenant($cid, function (Db $db) {
            $db->q("UPDATE payouts SET status='matched'");
            $db->q("UPDATE stores SET status='active'");
            (new AlertRules())->evaluate();
        });
        Database::platform()->q("UPDATE subscriptions SET trial_ends_at=DATE_ADD(NOW(), INTERVAL 10 DAY) WHERE company_id=?", [$cid]);
        $this->inTenant($cid, fn() => (new AlertRules())->evaluate());
        [, $j] = $this->call($s, 'GET', '/api/v1/alerts');
        $this->assertEqualsCanonicalizing(['loss_product', 'commission_changed'], array_column($j['data'], 'rule'));
        [, $j] = $this->call($s, 'GET', '/api/v1/alerts', ['status' => 'resolved']);
        $this->assertSame(4, $j['meta']['total']);

        // kural kapatılırsa açık uyarısı çözülür
        [$st] = $this->call($s, 'PUT', '/api/v1/alerts/settings', ['disabled_rules' => ['commission_changed']]);
        $this->assertSame(200, $st);
        $this->inTenant($cid, fn() => (new AlertRules())->evaluate());
        [, $j] = $this->call($s, 'GET', '/api/v1/alerts');
        $this->assertSame(['loss_product'], array_column($j['data'], 'rule'));
    }

    public function testSyncFailedEventMarginRuleAndApi(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'al3@test.test', 'Uyarı 3');
        $cid = $c['company_id'];
        $sid = $this->inTenant($cid, function (Db $db) {
            $sid = $this->seedStore($db, ['name' => 'HB Mağaza']);
            $p = $this->seedProduct($db, 'DUSUK', 15000);   // her sipariş %8 marj
            $ids = [];
            for ($i = 0; $i < 5; $i++) $ids[] = $this->seedOrder($db, $sid, "D$i", date('Y-m-d 10:00:00', strtotime("-$i days")), [[$p, 1, 30000]]);
            (new ProfitService($db))->recalculateOrders($ids);
            Outbox::publish('store.sync_failed.v1', ['store_id' => $sid, 'error' => 'HTTP 503 pazaryeri yanıt vermedi']);
            Outbox::dispatch();
            (new AlertRules())->evaluate();
            return $sid;
        });
        [$st, $j] = $this->call($s, 'GET', '/api/v1/alerts');
        $this->assertSame(200, $st);
        $by = array_column($j['data'], null, 'rule');
        $this->assertSame('HB Mağaza: senkronizasyon başarısız', $by['sync_failed']['title']);
        $this->assertStringContainsString('HTTP 503', $by['sync_failed']['body']);
        $this->assertSame("/app/stores/$sid", $by['sync_failed']['action_url']);
        $this->assertSame('HB Mağaza: marj hedefin altında (%8,00)', $by['margin_below_target']['title']);
        $this->assertStringStartsWith("/app/orders?store_id=$sid&profitability=low", $by['margin_below_target']['action_url']);
        $this->assertSame(2, $j['meta']['unread']);

        // okundu / tümü okundu / kapat
        $id = $by['sync_failed']['id'];
        [$st, $r] = $this->call($s, 'POST', "/api/v1/alerts/$id/read");
        $this->assertSame('read', $r['alert']['status']);
        $this->assertSame(1, $r['unread']);
        [, $r] = $this->call($s, 'POST', '/api/v1/alerts/read-all');
        $this->assertSame(1, $r['updated']);
        [, $u] = $this->call($s, 'GET', '/api/v1/alerts/unread-count');
        $this->assertSame(0, $u['unread']);
        [, $r] = $this->call($s, 'POST', '/api/v1/alerts/' . $by['margin_below_target']['id'] . '/dismiss');
        $this->assertSame('dismissed', $r['alert']['status']);
        [, $j] = $this->call($s, 'GET', '/api/v1/alerts');
        $this->assertSame(['sync_failed'], array_column($j['data'], 'rule'));
        [$st] = $this->call($s, 'POST', '/api/v1/alerts/99999/read');
        $this->assertSame(404, $st);

        // başarılı senkronizasyon sonrası çözülür
        $this->inTenant($cid, function (Db $db) use ($sid) {
            $db->q("UPDATE stores SET last_success_at=DATE_ADD(NOW(), INTERVAL 1 SECOND) WHERE id=?", [$sid]);
            (new AlertRules())->evaluate();
            $this->assertSame('resolved', $db->val("SELECT status FROM alerts WHERE rule='sync_failed'"));
        });

        // ayarlar: hedef marj %5 → marj uyarısı çözülür
        [$st, $g] = $this->call($s, 'GET', '/api/v1/alerts/settings');
        $this->assertSame('10.00', $g['settings']['low_margin_threshold_pct']);
        $this->assertSame('20.00', $g['settings']['target_margin_pct']);
        [$st, $e] = $this->call($s, 'PUT', '/api/v1/alerts/settings', ['target_margin_pct' => 'yüksek', 'min_orders' => 0]);
        $this->assertSame(422, $st);
        $this->assertEqualsCanonicalizing(['target_margin_pct', 'min_orders'], array_keys($e['error']['fields']));
        [$st, $g] = $this->call($s, 'PUT', '/api/v1/alerts/settings', ['target_margin_pct' => '5', 'low_margin_threshold_pct' => '7,5']);
        $this->assertSame(200, $st);
        $this->assertSame('7.50', $g['settings']['low_margin_threshold_pct']);
        $this->drainQueue();   // ayar değişikliği alerts.evaluate kuyruğa koydu
        $this->inTenant($cid, fn(Db $db) => $this->assertSame('resolved', $db->val("SELECT status FROM alerts WHERE rule='margin_below_target'")));
        [, $o] = $this->call($s, 'GET', '/api/v1/orders', ['profitability' => 'healthy']);
        $this->assertSame(5, $o['meta']['total'], 'sipariş renk eşiği aynı ayardan okunur');

        $v = $this->inviteUser($s, 'viewer@al3.test', 'viewer');
        [$st] = $this->call($v, 'GET', '/api/v1/alerts');
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'PUT', '/api/v1/alerts/settings', ['target_margin_pct' => '1']);
        $this->assertSame(403, $st);
    }
}
