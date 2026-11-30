<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\App;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\Request;
use Profit360\Core\Tenant;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;
use Profit360\Modules\Imports\ImportRegistry;
use Profit360\Modules\Integration\IntegrationService;

/** Gerçek işleyiciler diğer ekiplerce yazılıyor: sözleşmeyi (ImportHandler) uygulayan sahte işleyici. */
final class StubProductsHandler implements ImportHandler
{
    public static array $calls = [];
    public function kind(): string { return 'products'; }
    public function label(): string { return 'Ürünler (test)'; }
    public function permission(): string { return 'costs.manage'; }
    public function feature(): ?string { return null; }
    public function fields(): array { return ['sku' => ['label' => 'SKU', 'required' => true, 'type' => 'text', 'synonyms' => ['sku']], 'name' => ['label' => 'Ad', 'required' => true, 'type' => 'text', 'synonyms' => []]]; }
    public function sampleRows(): array { return [['sku' => 'A-1', 'name' => 'Örnek']]; }
    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        self::$calls[] = ['rows' => $rows, 'options' => $options, 'source' => $ctx->source, 'tenant' => Tenant::id()];
        foreach ($rows as $n => $r) {
            if (($r['sku'] ?? '') === '') { $ctx->error($n, 'sku', 'SKU zorunlu.'); continue; }
            $ctx->created();
        }
    }
}

/** KOBIFIX360 entegrasyonu: HMAC imza, zaman penceresi, nonce tekrar önleme, anahtar rotasyonu, SSO, toplu veri, kâr özeti. */
final class IntegrationApiTest extends ApiTestCase
{
    use CommercialHelpers;

    private function signed(array $key, string $method, string $path, array|string|null $body = null, array $query = [], ?int $ts = null, ?string $nonce = null, ?string $secret = null): array
    {
        $raw = is_array($body) ? json_encode($body) : (string)$body;
        $ts = (string)($ts ?? time()); $nonce ??= bin2hex(random_bytes(12));
        $canon = $path;
        if ($query) { $q = $query; ksort($q); $canon .= '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986); }
        $sig = IntegrationService::sign($secret ?? $key['secret'], $ts, $nonce, $method, $canon, $raw);
        $h = ['x-p360-key-id' => $key['key_id'], 'x-p360-timestamp' => $ts, 'x-p360-nonce' => $nonce, 'x-p360-signature' => $sig, 'content-type' => 'application/json'];
        Session::swap([]);
        $res = App::get()->handle(new Request($method, $path, $query, [], $h, $raw, [], '10.1.0.' . random_int(1, 250)));
        Session::swap(null);
        return [$res->status, json_decode($res->body, true) ?? ['raw' => $res->body], $nonce, $ts];
    }

    private function setupKey(string $email, string $company): array
    {
        $o = $this->browser();
        $j = $this->register($o, $email, $company);
        [$st, $k] = $this->call($o, 'POST', '/api/v1/integration/keys', ['label' => 'KOBIFIX360 canlı']);
        $this->assertSame(200, $st, json_encode($k, JSON_UNESCAPED_UNICODE));
        return [$o, $j, $k];
    }

    public function testKeyManagementIsOwnerOnlyAndSecretEncrypted(): void
    {
        [$o, $j, $k] = $this->setupKey('owner@int-keys.test', 'Anahtar Firma');
        $this->assertMatchesRegularExpression('/^p360k_[0-9a-f]{16}$/', $k['key_id']);
        $enc = Database::platform()->val("SELECT secret_enc FROM integration_keys WHERE key_id=?", [$k['key_id']]);
        $this->assertStringStartsWith('v1:', $enc);
        $this->assertStringNotContainsString($k['secret'], $enc);
        [, $list] = $this->call($o, 'GET', '/api/v1/integration/keys');
        $this->assertStringNotContainsString($k['secret'], json_encode($list), 'sır listede gösterilmez');
        [, $inv] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'adm@int-keys.test', 'role' => 'admin']);
        $a = $this->browser();
        $this->call($a, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'Yönetici', 'password' => 'GucluSifre456']);
        [$st] = $this->call($a, 'POST', '/api/v1/integration/keys', []);
        $this->assertSame(403, $st, 'yalnız firma sahibi');
    }

    public function testHmacReplayOldTimestampAndBadSignatureRejected(): void
    {
        [$o, $j, $k] = $this->setupKey('owner@int-hmac.test', 'HMAC Firma');
        [$st, $r, $nonce, $ts] = $this->signed($k, 'GET', '/api/integration/v1/ping');
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame($j['company_id'], $r['company_id']);

        // aynı nonce ile tekrar (replay) → 401
        [$st, $r] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], (int)$ts, $nonce);
        $this->assertSame(401, $st);
        $this->assertSame('replayed_nonce', $r['error']['reason']);
        // eski zaman damgası (±300 sn dışı) → 401
        [$st, $r] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], time() - 301);
        $this->assertSame(401, $st);
        $this->assertSame('timestamp_out_of_window', $r['error']['reason']);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], time() + 400);
        $this->assertSame(401, $st);
        // yanlış sır
        [$st, $r] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], null, null, 'yanlis-sir');
        $this->assertSame(401, $st);
        $this->assertSame('signature_mismatch', $r['error']['reason']);
        // gövde imzadan sonra değiştirilirse → 401
        $ts = (string)time(); $n = bin2hex(random_bytes(12));
        $sig = IntegrationService::sign($k['secret'], $ts, $n, 'POST', '/api/integration/v1/products', json_encode(['items' => [['sku' => 'A']]]));
        Session::swap([]);
        $res = App::get()->handle(new Request('POST', '/api/integration/v1/products', [], [], ['x-p360-key-id' => $k['key_id'], 'x-p360-timestamp' => $ts, 'x-p360-nonce' => $n, 'x-p360-signature' => $sig], json_encode(['items' => [['sku' => 'B']]])));
        Session::swap(null);
        $this->assertSame(401, $res->status);
        // başlıksız
        Session::swap([]);
        $res = App::get()->handle(new Request('GET', '/api/integration/v1/ping'));
        Session::swap(null);
        $this->assertSame(401, $res->status);

        // rotasyon: yeni sır çalışır, eski sır geçiş süresince çalışır, iptal sonrası hiçbiri
        [$st, $rot] = $this->call($o, 'POST', '/api/v1/integration/keys/' . $k['id'] . '/rotate');
        $this->assertSame(200, $st);
        $this->assertNotSame($k['secret'], $rot['secret']);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], null, null, $rot['secret']);
        $this->assertSame(200, $st);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/ping');
        $this->assertSame(200, $st, 'önceki sır 24 saat geçerli');
        Database::platform()->q("UPDATE integration_keys SET prev_valid_until=DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id=?", [$k['id']]);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/ping');
        $this->assertSame(401, $st);
        $this->call($o, 'DELETE', '/api/v1/integration/keys/' . $k['id']);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/ping', null, [], null, null, $rot['secret']);
        $this->assertSame(401, $st);
    }

    public function testBatchDispatchesThroughImportRegistryWithKobifixSource(): void
    {
        ImportRegistry::register(new StubProductsHandler());
        StubProductsHandler::$calls = [];
        [$o, $j, $k] = $this->setupKey('owner@int-batch.test', 'Toplu Firma');
        [$st, $r] = $this->signed($k, 'POST', '/api/integration/v1/products', ['items' => [['sku' => 'KFX-1', 'name' => 'Ürün 1', 'active' => true], ['sku' => '', 'name' => 'Hatalı']], 'options' => ['store_id' => 3, 'Bad-Key' => 1]]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['rows' => 2, 'created' => 1, 'updated' => 0, 'skipped' => 0, 'errors' => 1], $r['stats']);
        $this->assertSame([['row' => 2, 'field' => 'sku', 'message' => 'SKU zorunlu.']], $r['errors']);
        $call = StubProductsHandler::$calls[0];
        $this->assertSame('kobifix', $call['source']);
        $this->assertSame('kobifix', $call['options']['source']);
        $this->assertSame(3, $call['options']['store_id']);
        $this->assertArrayNotHasKey('Bad-Key', $call['options']);
        $this->assertSame($j['company_id'], $call['tenant'], 'işleyici anahtarın firmasının bağlamında çalışır');
        $this->assertSame('1', $call['rows'][1]['active']);

        // 500 üstü → 413 ; boş → 422 ; işleyicisi olmayan tür → 503
        [$st] = $this->signed($k, 'POST', '/api/integration/v1/products', ['items' => array_fill(0, 501, ['sku' => 'x', 'name' => 'y'])]);
        $this->assertSame(413, $st);
        [$st] = $this->signed($k, 'POST', '/api/integration/v1/products', ['items' => []]);
        $this->assertSame(422, $st);
        if (!ImportRegistry::get('orders')) {
            [$st, $r] = $this->signed($k, 'POST', '/api/integration/v1/orders', ['items' => [['order_number' => '1']]]);
            $this->assertSame(503, $st);
            $this->assertSame('handler_unavailable', $r['error']['code']);
        }
        [$st, $sch] = $this->signed($k, 'GET', '/api/integration/v1/schema/products');
        $this->assertSame(200, $st);
        $this->assertArrayHasKey('sku', $sch['fields']);
        // süresi dolmuş abonelik: veri gönderimi durur (402), okuma çalışır
        $this->setSub($j['company_id'], ['trial_ends_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        [$st] = $this->signed($k, 'POST', '/api/integration/v1/products', ['items' => [['sku' => 'A', 'name' => 'B']]]);
        $this->assertSame(402, $st);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/profit/summary');
        $this->assertSame(200, $st);
    }

    public function testSsoLinksCompanyCreatesUserAndLogsIn(): void
    {
        [$o, $j, $k] = $this->setupKey('owner@int-sso.test', 'SSO Firma');
        $token = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-acme', 'email' => 'Muhasebe@Acme.test', 'name' => 'Muhasebe Kişisi', 'role' => 'finance', 'exp' => time() + 120]);
        [$st, $r] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $token]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['user_created']);
        $this->assertSame('finance', $r['role']);
        $c = Database::platform()->one("SELECT * FROM companies WHERE id=?", [$j['company_id']]);
        $this->assertSame('kfx-acme', $c['kobifix_tenant']);
        $this->assertSame('integrated', $c['mode']);
        $this->assertSame('kfx-acme:muhasebe@acme.test', Database::platform()->val("SELECT kobifix_ref FROM users WHERE email='muhasebe@acme.test'"));

        // aynı belirteç tekrar kullanılamaz
        [$st, $e] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $token]);
        $this->assertSame(401, $st);
        $this->assertSame('replayed', $e['error']['reason']);

        // tarayıcı bileti → oturum
        parse_str((string)parse_url($r['redirect_url'], PHP_URL_QUERY), $qs);
        $b = $this->browser();
        Session::swap($b);
        $res = App::get()->handle(new Request('GET', '/api/integration/v1/sso/consume', ['ticket' => $qs['ticket']]));
        $b = Session::swap(null) ?? [];
        $this->assertSame(302, $res->status);
        $this->assertSame((int)$r['user_id'], (int)$b['uid']);
        $this->assertSame($j['company_id'], (int)$b['cid']);
        [$st, $me] = $this->call($b, 'GET', '/api/v1/auth/me');
        $this->assertSame(200, $st);
        $this->assertSame('finance', $me['role']);
        // bilet tek kullanımlık
        Session::swap([]);
        $res = App::get()->handle(new Request('GET', '/api/integration/v1/sso/consume', ['ticket' => $qs['ticket']]));
        Session::swap(null);
        $this->assertSame(400, $res->status);

        // süresi dolmuş / çok uzun ömürlü / başka KOBIFIX firması / owner rolü talebi
        $bad = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-acme', 'email' => 'x@acme.test', 'name' => 'X', 'exp' => time() - 1]);
        [$st, $e] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $bad]);
        $this->assertSame([401, 'expired'], [$st, $e['error']['reason']]);
        $long = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-acme', 'email' => 'x@acme.test', 'name' => 'X', 'exp' => time() + 3600]);
        [$st, $e] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $long]);
        $this->assertSame([401, 'ttl_too_long'], [$st, $e['error']['reason']]);
        $other = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-baska', 'email' => 'x@acme.test', 'name' => 'X', 'exp' => time() + 60]);
        [$st] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $other]);
        $this->assertSame(403, $st);
        $forged = IntegrationService::makeSsoToken('baska-sir', ['kobifix_tenant' => 'kfx-acme', 'email' => 'x@acme.test', 'name' => 'X', 'exp' => time() + 60]);
        [$st, $e] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $forged]);
        $this->assertSame([401, 'signature'], [$st, $e['error']['reason']]);
        $own = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-acme', 'email' => 'boss@acme.test', 'name' => 'Patron', 'role' => 'owner', 'exp' => time() + 60]);
        [$st, $r2] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $own]);
        $this->assertSame('viewer', $r2['role'], 'SSO ile firma sahibi rolü verilmez');
        // mevcut firma sahibinin rolü SSO ile değişmez
        $ownerTok = IntegrationService::makeSsoToken($k['secret'], ['kobifix_tenant' => 'kfx-acme', 'email' => 'owner@int-sso.test', 'name' => 'Sahip', 'role' => 'viewer', 'exp' => time() + 60]);
        [, $r3] = $this->signed($k, 'POST', '/api/integration/v1/sso', ['token' => $ownerTok]);
        $this->assertSame('owner', $r3['role']);
    }

    public function testProfitSummaryReadOnly(): void
    {
        [$o, $j, $k] = $this->setupKey('owner@int-sum.test', 'Özet Firma');
        $this->inTenant($j['company_id'], function ($db) {
            $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            $db->q("INSERT INTO daily_summary(day, store_id, orders, incomplete_orders, loss_orders, units_sold, units_returned, gross_sales, sales_incl_vat, net_sales, complete_net_sales, product_cost, commission, shipping,
                    service_fee, packaging, return_cost, ad_cost, other_direct, contribution_profit, withholding, expected_payout, updated_at) VALUES (CURDATE(), 1, 4, 1, 0, 4, 0, 150000, 150000, 125000, 100000, 50000, 20000, 9000, 0, 0, 0, 0, 0, 21000, 1000, 100000, NOW())");
        });
        [$st, $r] = $this->signed($k, 'GET', '/api/integration/v1/profit/summary', null, ['date_to' => date('Y-m-d'), 'date_from' => date('Y-m-d', strtotime('-7 days'))]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('210.00', $r['totals']['contribution_profit']);
        $this->assertSame('21.00', $r['totals']['margin_pct']);
        $this->assertSame(1, $r['data_quality']['incomplete_orders']);
        $this->assertCount(1, $r['by_store']);
        // imzasız sorgu parametresi değişikliği → imza tutmaz
        $ts = (string)time(); $n = bin2hex(random_bytes(12));
        $sig = IntegrationService::sign($k['secret'], $ts, $n, 'GET', '/api/integration/v1/profit/summary?date_from=2026-01-01', '');
        Session::swap([]);
        $res = App::get()->handle(new Request('GET', '/api/integration/v1/profit/summary', ['date_from' => '2020-01-01'], [], ['x-p360-key-id' => $k['key_id'], 'x-p360-timestamp' => $ts, 'x-p360-nonce' => $n, 'x-p360-signature' => $sig]));
        Session::swap(null);
        $this->assertSame(401, $res->status);
        [$st] = $this->signed($k, 'GET', '/api/integration/v1/profit/summary', null, ['date_from' => 'dün']);
        $this->assertSame(422, $st);
    }

    /** Uçtan uca: KOBIFIX360 imzalı toplu veri → GERÇEK ürün ve maliyet işleyicileri → firma veritabanı. */
    public function testKobifixBatchThroughRealCatalogHandlers(): void
    {
        \Profit360\Core\App::resetForTests(); \Profit360\Core\App::get();   // önceki testteki sahte işleyiciyi temizle
        $this->assertInstanceOf(\Profit360\Modules\Catalog\Imports\ProductImportHandler::class, ImportRegistry::get('products'));
        [$o, $j, $k] = $this->setupKey('owner@int-real.test', 'Gerçek İşleyici');
        [$st, $r] = $this->signed($k, 'POST', '/api/integration/v1/products', ['items' => [['sku' => 'KFX-9', 'barcode' => '8690000000099', 'name' => 'Entegre Ürün', 'kobifix_product_id' => '991']]]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $r['stats']['errors'], json_encode($r, JSON_UNESCAPED_UNICODE));
        [$st, $r] = $this->signed($k, 'POST', '/api/integration/v1/costs', ['items' => [['sku' => 'KFX-9', 'purchase' => '123,45']]]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $r['stats']['errors'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->inTenant($j['company_id'], function ($db) {
            $p = $db->one("SELECT * FROM products WHERE sku='KFX-9'");
            $this->assertSame('991', $p['kobifix_product_id']);
            $cv = $db->one("SELECT * FROM cost_versions WHERE product_id=?", [$p['id']]);
            $this->assertSame(12345, (int)$cv['total']);
            $this->assertSame('kobifix', $cv['source']);
        });
    }
}
