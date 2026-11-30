<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Modules\Marketplace\Http\FakeHttpClient;
use Profit360\Modules\Marketplace\Http\HttpResponse;
use Profit360\Modules\Marketplace\MarketplaceRegistry;

/** Mağaza API'si + senkronizasyon + IngestService (fikstür HTTP). */
final class StoresSyncTest extends MarketplaceTestCase
{
    private function createTrendyol(array &$s, array $extra = []): array
    {
        [$st, $j] = $this->call($s, 'POST', '/api/v1/stores', ['marketplace' => 'trendyol', 'name' => 'TY Mağaza', 'credentials' => self::TY_CRED, 'sync_from' => '2026-11-15'] + $extra);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return $j['store'];
    }

    private function qv(int $cid, string $sql, array $p = []): int { return (int)$this->inTenant($cid, fn($db) => $db->val($sql, $p)); }

    public function testTrendyolEndToEndIdempotentAndNoSecretLeak(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'ty@mk.test', 'TY Firma')['company_id'];
        MarketplaceRegistry::useHttpClient($http = $this->tyFake());
        $responses = [];

        [$st, $mp] = $this->call($s, 'GET', '/api/v1/marketplaces');
        $codes = array_column($mp['data'], 'status', 'code');
        $this->assertSame('available', $codes['trendyol']);
        $this->assertSame('available', $codes['hepsiburada']);
        $this->assertSame('coming_soon', $codes['amazon_tr']);
        $this->assertSame('available', $codes['manual']);

        $store = $this->createTrendyol($s);
        $responses[] = $store;
        $this->assertSame('TYKE••••cdef', $store['credentials_hint']);
        $this->assertSame('123456', $store['external_seller_id']);
        $this->drainQueue();

        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM orders"));
        $this->assertSame(3, $this->qv($cid, "SELECT COUNT(*) FROM order_lines"));
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM products WHERE current_cost IS NULL"), 'eşleşmeyen ürünler maliyetsiz (NULL) açılır');
        $this->assertSame(0, $this->qv($cid, "SELECT COUNT(*) FROM cost_versions"));
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM product_listings WHERE product_id IS NOT NULL"));
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(DISTINCT product_id) FROM order_lines WHERE barcode='8680000000011'"), 'aynı barkod tek ürüne eşlenir');
        $this->assertSame(10, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions"));
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions WHERE needs_review=1"));
        $this->assertSame(-5036, $this->qv($cid, "SELECT amount FROM fin_transactions WHERE external_id='700001' AND type='COMMISSION'"));
        $oid = $this->qv($cid, "SELECT id FROM orders WHERE external_key='3001001'");
        $this->assertSame(7, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions WHERE order_id=?", [$oid]), 'sipariş numarasıyla eşleşir');
        $this->assertSame(100000, $this->qv($cid, "SELECT amount FROM payouts WHERE payment_ref='555001'"));
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM order_profit WHERE is_current=1"), 'kâr kuyruktan hesaplandı');
        $this->assertSame('INCOMPLETE', $this->inTenant($cid, fn($db) => $db->val("SELECT status FROM order_profit WHERE order_id=? AND is_current=1", [$oid])), 'maliyet yok → eksik verili, 0 kabul edilmez');
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM outbox WHERE event='order.imported.v1'"));
        $this->assertSame(0, $this->qv($cid, "SELECT COUNT(*) FROM raw_records WHERE payload LIKE '%Ayşe%' OR payload LIKE '%05321234567%'"), 'KVKK: ham kayıtta kişisel veri yok');
        $this->assertSame('İstanbul', $this->inTenant($cid, fn($db) => $db->val("SELECT customer_city FROM orders WHERE id=?", [$oid])));
        $this->assertSame(2, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]));
        $runs1 = $this->qv($cid, "SELECT COUNT(*) FROM sync_runs");
        $raw1 = $this->qv($cid, "SELECT COUNT(*) FROM raw_records");

        // yeniden senkronizasyon: mükerrer yok
        [$st, $j] = $this->call($s, 'POST', "/api/v1/stores/{$store['id']}/sync", ['kind' => 'full']);
        $this->assertSame(200, $st, json_encode($j));
        $this->assertNotEmpty($j['job_id']);
        $this->drainQueue();
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM orders"));
        $this->assertSame(3, $this->qv($cid, "SELECT COUNT(*) FROM order_lines"));
        $this->assertSame(10, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions"));
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM products"));
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM payouts"));
        $this->assertSame($raw1, $this->qv($cid, "SELECT COUNT(*) FROM raw_records"), 'aynı ham yük ikinci kez yazılmaz');
        $this->assertSame(2, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]), 'kullanım yalnız yeni siparişte artar');

        [$st, $runs] = $this->call($s, 'GET', "/api/v1/stores/{$store['id']}/sync-runs");
        $responses[] = $runs;
        $this->assertSame(200, $st);
        $this->assertCount($runs1 + 1, $runs['data']);
        $last = $runs['data'][0];
        $this->assertContains($last['status'], ['success', 'partial']);
        $this->assertSame(0, $last['stats']['orders_new']);
        $this->assertSame(0, $last['stats']['tx_new']);
        $this->assertGreaterThan(0, $last['stats']['duplicates_skipped']);
        $this->assertGreaterThan(0, $last['stats']['api_calls']);

        [, $list] = $this->call($s, 'GET', '/api/v1/stores'); $responses[] = $list;
        [, $status] = $this->call($s, 'GET', '/api/v1/sync/status'); $responses[] = $status;
        $this->assertSame(2, $status['stores'][0]['orders_count']);
        $this->assertSame(['ok' => true, 'message' => 'Trendyol bağlantısı başarılı.'], $this->call($s, 'POST', "/api/v1/stores/{$store['id']}/test")[1]);

        // kimlik bilgileri: yanıtlarda, loglarda, düz DB alanlarında yok; şifreli saklanır
        $all = json_encode($responses, JSON_UNESCAPED_UNICODE) . $this->logContents();
        foreach (['TYSECRET', 'TYKEY-abcdef', base64_encode('TYKEY-abcdef:TYSECRET-zyx987-GIZLI')] as $secret) $this->assertStringNotContainsString($secret, $all);
        $enc = $this->inTenant($cid, fn($db) => $db->val("SELECT credentials_enc FROM stores WHERE id=?", [$store['id']]));
        $this->assertStringStartsWith('v1:', $enc);
        $this->assertStringNotContainsString('TYSECRET', $enc);
        $this->assertArrayNotHasKey('credentials', $list['data'][0]);
        $this->assertArrayNotHasKey('credentials_enc', $list['data'][0]);
        $this->assertNotEmpty($http->requestsTo('#/finance/#'));
    }

    public function testManualReturnCorrectionSurvivesResync(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'manual-ret@mk.test', 'İade Firma')['company_id'];
        $state = [];
        MarketplaceRegistry::useHttpClient($this->tyFake($state));
        $store = $this->createTrendyol($s);
        $this->drainQueue();
        $line = $this->inTenant($cid, fn($db) => $db->one("SELECT l.* FROM order_lines l WHERE l.external_line_id='9001'"));
        // kullanıcı düzeltmesi (Orders modülünün yaptığı gibi): 1 iade, yeniden satılamaz + change_log
        $this->inTenant($cid, function ($db) use ($line) {
            $db->q("UPDATE order_lines SET returned_qty=1, return_resellable=0 WHERE id=?", [$line['id']]);
            $db->insert('change_log', ['entity' => 'order_line', 'entity_id' => (string)$line['id'], 'action' => 'return_correction', 'after_data' => ['returned_qty' => 1], 'created_at' => date('Y-m-d H:i:s')]);
        });
        // pazaryeri paketi değişmiş (ham yük farklı) ama iade bildirmiyor → kullanıcının değeri korunur
        $orders = self::fixture('trendyol_orders.json');
        $orders['content'][0]['lastModifiedDate'] = 1795538700000;
        $state['orders'] = $orders;
        $this->call($s, 'POST', "/api/v1/stores/{$store['id']}/sync", ['kind' => 'orders']);
        $this->drainQueue();
        $l = $this->inTenant($cid, fn($db) => $db->one("SELECT returned_qty, return_resellable FROM order_lines WHERE id=?", [$line['id']]));
        $this->assertSame([1, 0], [(int)$l['returned_qty'], (int)$l['return_resellable']]);
        // pazaryeri DAHA YÜKSEK iade bildirirse o alınır; return_resellable kullanıcının ayarı olarak kalır
        $orders['content'][0]['lines'][0]['orderLineItemStatusName'] = 'Returned';
        $state['orders'] = $orders;
        $this->call($s, 'POST', "/api/v1/stores/{$store['id']}/sync", ['kind' => 'orders']);
        $this->drainQueue();
        $l = $this->inTenant($cid, fn($db) => $db->one("SELECT returned_qty, return_resellable FROM order_lines WHERE id=?", [$line['id']]));
        $this->assertSame([2, 0], [(int)$l['returned_qty'], (int)$l['return_resellable']]);
        // ingest, düzeltilmemiş kalemde return_resellable'ı yazmaz (NULL kalır)
        $this->assertNull($this->inTenant($cid, fn($db) => $db->val("SELECT return_resellable FROM order_lines WHERE external_line_id='9002'")));
    }

    public function testHepsiburadaUnpackedThenPackagedIsNotDoubleCounted(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'hb@mk.test', 'HB Firma')['company_id'];
        $state = [];
        MarketplaceRegistry::useHttpClient($this->hbFake($state));
        [$st, $j] = $this->call($s, 'POST', '/api/v1/stores', ['marketplace' => 'hepsiburada', 'name' => 'HB Mağaza', 'credentials' => self::HB_CRED, 'sync_from' => '2026-11-20']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $sid = $j['store']['id'];
        $this->drainQueue();
        $o = $this->inTenant($cid, fn($db) => $db->one("SELECT * FROM orders"));
        $this->assertSame('OHB-5001', $o['external_key']);
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM order_lines"));

        // paketlendi + teslim edildi + finans
        $fx = self::fixture('hepsiburada.json');
        $state = ['open' => ['items' => []], 'packages' => $fx['packages'], 'delivered' => true, 'transactions' => $fx['transactions']];
        $this->call($s, 'POST', "/api/v1/stores/$sid/sync", ['kind' => 'full']);
        $this->drainQueue();
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM orders"), 'O kaydı paketle birleşti');
        $o2 = $this->inTenant($cid, fn($db) => $db->one("SELECT * FROM orders"));
        $this->assertSame((int)$o['id'], (int)$o2['id']);
        $this->assertSame('PKG-9001', $o2['external_key']);
        $this->assertSame('DELIVERED', $o2['status']);
        $this->assertSame(2, $this->qv($cid, "SELECT COUNT(*) FROM order_lines"));
        $this->assertSame(1, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]));
        $this->assertSame(6, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions WHERE order_id=?", [$o2['id']]));
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions WHERE needs_review=1"));
        $this->assertSame(1, $this->qv($cid, "SELECT returned_qty FROM order_lines WHERE sku='CORAP-02'"), 'iade hareketinin adedi kaleme yansır');
        $this->assertSame(1200, $this->qv($cid, "SELECT commission_bp FROM order_lines WHERE sku='TSHIRT-01'"));

        // açık liste geç kalıp aynı kalemleri yeniden gösterse bile ikinci kayıt oluşmaz
        $state['open'] = $fx['open'];
        $this->call($s, 'POST', "/api/v1/stores/$sid/sync", ['kind' => 'orders']);
        $this->drainQueue();
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM orders"));
    }

    public function testPlanOrderLimitStopsNewOrders(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'limit@mk.test', 'Limit Firma')['company_id'];
        Database::platform()->q("UPDATE subscriptions SET custom_limits=? WHERE company_id=?", ['{"orders_per_month":1}', $cid]);
        MarketplaceRegistry::useHttpClient($this->tyFake());
        $store = $this->createTrendyol($s);
        $this->drainQueue();
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM orders"));
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM integration_events WHERE company_id=? AND code='plan_order_limit'", [$cid]));
        $this->assertSame(1, $this->qv($cid, "SELECT COUNT(*) FROM outbox WHERE event='store.limit_reached.v1'"));
        [, $runs] = $this->call($s, 'GET', "/api/v1/stores/{$store['id']}/sync-runs");
        $this->assertGreaterThanOrEqual(1, $runs['data'][0]['stats']['orders_skipped_limit']);
        $this->assertSame(1, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]));
        $this->assertSame(10, $this->qv($cid, "SELECT COUNT(*) FROM fin_transactions"), 'finans hareketleri limitten etkilenmez');
    }

    public function testAuthFailureMarksStoreAndPublishesSanitizedEvent(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'auth@mk.test', 'Auth Firma')['company_id'];
        // bağlantı testi başarısız → 422 fields.credentials
        MarketplaceRegistry::useHttpClient((new FakeHttpClient())->on('GET', '#orders#', new HttpResponse(401, '{"message":"Unauthorized TYSECRET-zyx987-GIZLI"}')));
        [$st, $e] = $this->call($s, 'POST', '/api/v1/stores', ['marketplace' => 'trendyol', 'name' => 'Hatalı', 'credentials' => self::TY_CRED]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('credentials', $e['error']['fields']);
        $this->assertSame(0, $this->qv($cid, "SELECT COUNT(*) FROM stores"));
        [$st, $e] = $this->call($s, 'POST', '/api/v1/stores', ['marketplace' => 'trendyol', 'name' => 'Eksik', 'credentials' => ['seller_id' => '1']]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('credentials.api_secret', $e['error']['fields']);

        MarketplaceRegistry::useHttpClient($this->tyFake());
        $store = $this->createTrendyol($s);
        MarketplaceRegistry::useHttpClient((new FakeHttpClient())->on('GET', '#.*#', new HttpResponse(401, '{"message":"bad key TYSECRET-zyx987-GIZLI"}')));
        $this->drainQueue();
        $row = $this->inTenant($cid, fn($db) => $db->one("SELECT * FROM stores WHERE id=?", [$store['id']]));
        $this->assertSame('auth_failed', $row['status']);
        $this->assertSame(1, (int)$row['consecutive_failures']);
        $this->assertStringContainsString('yetkilendirme', $row['last_error']);
        $ev = $this->inTenant($cid, fn($db) => $db->one("SELECT payload FROM outbox WHERE event='store.sync_failed.v1'"));
        $payload = json_decode($ev['payload'], true);
        $this->assertSame(['store_id', 'kind', 'message', 'auth_failed'], array_keys($payload));
        $this->assertSame([(int)$store['id'], 'full', true], [$payload['store_id'], $payload['kind'], $payload['auth_failed']]);
        $ie = Database::platform()->one("SELECT * FROM integration_events WHERE company_id=? AND code='sync_auth'", [$cid]);
        $this->assertNotNull($ie);
        $this->assertSame('failed', $this->inTenant($cid, fn($db) => $db->val("SELECT status FROM sync_runs ORDER BY id DESC LIMIT 1")));
        $dump = json_encode([$row['last_error'], $payload, $ie, $this->call($s, 'GET', '/api/v1/stores')[1]]) . $this->logContents();
        $this->assertStringNotContainsString('TYSECRET', $dump);
        // zamanlanmış senkronizasyon auth_failed mağazayı atlar
        $this->assertSame(['queued' => 0], $this->inTenant($cid, fn() => (new \Profit360\Modules\Marketplace\SyncService())->scheduleAll()));
        // kimlik güncellenince mağaza yeniden etkin
        MarketplaceRegistry::useHttpClient($this->tyFake());
        [$st, $j] = $this->call($s, 'PUT', "/api/v1/stores/{$store['id']}", ['credentials' => ['api_secret' => 'YENI-SECRET-123']]);
        $this->assertSame(200, $st, json_encode($j));
        $this->assertSame('active', $j['store']['status']);
    }

    public function testStoreLimit402AndCrossTenant404(): void
    {
        $a = $this->browser(); $b = $this->browser();
        $ca = $this->register($a, 'a@mk.test', 'Firma A')['company_id'];
        $this->register($b, 'b@mk.test', 'Firma B');
        Database::platform()->q("UPDATE subscriptions SET plan_code='start', status='active', current_period_end=DATE_ADD(NOW(), INTERVAL 20 DAY) WHERE company_id=?", [$ca]);
        [$st, $j] = $this->call($a, 'POST', '/api/v1/stores', ['marketplace' => 'manual', 'name' => 'Excel Mağaza', 'rules' => ['commission_rate' => '21,5', 'shipping_estimate' => '48']]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame('21.50', $j['store']['rules']['commission_rate']);
        $this->assertSame('48.00', $j['store']['rules']['shipping_estimate']);
        $id = $j['store']['id'];
        [$st, $e] = $this->call($a, 'POST', '/api/v1/stores', ['marketplace' => 'manual', 'name' => 'İkinci']);
        $this->assertSame(402, $st);
        $this->assertSame('plan_limit', $e['error']['code']);
        [$st] = $this->call($a, 'POST', '/api/v1/stores', ['marketplace' => 'n11', 'name' => 'Yakında']);
        $this->assertSame(422, $st);
        [$st] = $this->call($a, 'POST', "/api/v1/stores/$id/sync", ['kind' => 'full']);
        $this->assertSame(422, $st, 'manuel mağaza senkronize edilmez');

        foreach ([['PUT', "/api/v1/stores/$id", ['name' => 'Hack']], ['DELETE', "/api/v1/stores/$id", []], ['POST', "/api/v1/stores/$id/test", []],
                     ['POST', "/api/v1/stores/$id/sync", ['kind' => 'full']], ['GET', "/api/v1/stores/$id/sync-runs", []]] as [$m, $p, $body]) {
            [$st] = $this->call($b, $m, $p, $body);
            $this->assertSame(404, $st, "$m $p başka firmadan erişilmemeli");
        }
        [, $lb] = $this->call($b, 'GET', '/api/v1/stores');
        $this->assertSame([], $lb['data']);
        [$st, $j] = $this->call($a, 'PUT', "/api/v1/stores/$id", ['status' => 'paused', 'rules' => ['commission_rate' => '19']]);
        $this->assertSame([200, 'paused', '19.00'], [$st, $j['store']['status'], $j['store']['rules']['commission_rate']]);
        [$st] = $this->call($a, 'DELETE', "/api/v1/stores/$id");
        $this->assertSame(200, $st);
        [, $la] = $this->call($a, 'GET', '/api/v1/stores');
        $this->assertSame([], $la['data']);
    }
}
