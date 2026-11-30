<?php
declare(strict_types=1);

namespace Profit360\Modules\Integration;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Log;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Money;
use Profit360\Core\Security\RateLimiter;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportRegistry;

/**
 * KOBIFIX360 entegrasyon API'si: /api/integration/v1/* (HMAC imzalı, oturum/CSRF yok) + firma sahibinin anahtar yönetimi.
 * Toplu veri ImportRegistry işleyicilerine source='kobifix' ile verilir: dosya aktarımıyla aynı doğrulama ve yazma yolu.
 */
final class Module extends BaseModule
{
    public const MAX_ITEMS = 500;
    public const BATCH_KINDS = ['products' => 'products', 'costs' => 'costs', 'orders' => 'orders'];
    private const API = '/api/integration/v1';

    public function routes(Router $r): void
    {
        // ---------------- firma sahibi: anahtar yönetimi (oturumlu)
        $o = ['perm' => 'settings.manage', 'write_requires_active' => false];
        $r->get('/api/v1/integration/keys', fn(Request $q) => ['data' => IntegrationService::listKeys((int)self::owner($q))] + self::status(), $o);
        $r->post('/api/v1/integration/keys', fn(Request $q) => IntegrationService::createKey(self::owner($q), (int)$q->user['id'], (string)$q->input('label', '')), $o + ['rate' => ['int_key', 10, 3600]]);
        $r->post('/api/v1/integration/keys/{id}/rotate', fn(Request $q) => IntegrationService::rotateKey(self::owner($q), $q->intParam('id'), (int)$q->user['id']), $o + ['rate' => ['int_key', 10, 3600]]);
        $r->delete('/api/v1/integration/keys/{id}', function (Request $q) { IntegrationService::revokeKey(self::owner($q), $q->intParam('id')); return ['ok' => true]; }, $o);

        // ---------------- KOBIFIX360 → PROFIT360 (HMAC)
        $w = ['auth' => 'webhook', 'csrf' => false];
        $r->get(self::API . '/ping', fn(Request $q) => self::signed($q, fn(array $a) => ['ok' => true, 'company_id' => (int)$a['company']['id'], 'company' => $a['company']['name'],
            'mode' => $a['company']['mode'], 'kobifix_tenant' => $a['company']['kobifix_tenant'], 'api_version' => 'v1', 'time' => date('c')]), $w);

        $r->post(self::API . '/sso', fn(Request $q) => self::signed($q, fn(array $a) => IntegrationService::sso($a, $q->json(), $q->ip)), $w);

        // tarayıcı: tek kullanımlık bilet → oturum → panel
        $r->get(self::API . '/sso/consume', function (Request $q) {
            [$uid, $cid] = IntegrationService::consumeTicket((string)($q->query['ticket'] ?? ''));
            Session::login($uid, $cid);
            Audit::context($uid, 'user', $q->ip, $q->userAgent());
            Audit::log('auth.sso_login', "user:$uid", ['via' => 'kobifix360'], $cid);
            Database::platform()->q("UPDATE users SET last_login_at=NOW(), last_login_ip=? WHERE id=?", [$q->ip, $uid]);
            return Response::redirect('/app/');
        }, ['auth' => 'none', 'rate' => ['sso_consume', 30, 60]]);

        foreach (self::BATCH_KINDS as $path => $kind)
            $r->post(self::API . '/' . $path, fn(Request $q) => self::signed($q, fn(array $a) => self::batch($kind, $a, $q), true), $w);

        $r->get(self::API . '/schema/{kind}', fn(Request $q) => self::signed($q, function () use ($q) {
            $h = ImportRegistry::get($q->param('kind')) ?? throw HttpError::notFound('Veri türü');
            return ['kind' => $h->kind(), 'label' => $h->label(), 'fields' => $h->fields(), 'max_items' => self::MAX_ITEMS];
        }), $w);

        $r->get(self::API . '/profit/summary', fn(Request $q) => self::signed($q, fn() => self::profitSummary($q)), $w);
    }

    private static function owner(Request $q): int
    {
        if (($q->membership['role'] ?? null) !== 'owner') throw HttpError::forbidden('Entegrasyon anahtarlarını yalnız firma sahibi yönetebilir.');
        return (int)Tenant::id();
    }

    private static function status(): array
    {
        $c = Tenant::require();
        return ['mode' => $c['mode'], 'kobifix_tenant' => $c['kobifix_tenant'], 'api_base' => self::API];
    }

    /** İmzalı istek çerçevesi: doğrula → firma bağlamı → işleyici; hata olursa integration_events'e yazar. */
    private static function signed(Request $q, callable $fn, bool $write = false): mixed
    {
        Audit::context(null, 'integration', $q->ip, mb_substr((string)$q->header('user-agent'), 0, 255));
        $a = IntegrationService::authenticate($q);
        RateLimiter::hit('int|' . $a['key']['key_id'], 600, 60);
        Tenant::set($a['company']);
        if ($write && !Entitlements::canWrite($a['company']))
            throw HttpError::planLimit('Firmanın PROFIT360 aboneliği etkin değil; veri gönderimi durduruldu.', ['reason' => 'subscription_inactive']);
        try {
            return $fn($a);
        } catch (HttpError $e) {
            if ($e->status >= 500 || $e->status === 402) self::event((int)$a['company']['id'], 'warning', $e->errorCode, $e->getMessage());
            throw $e;
        } catch (\Throwable $e) {
            self::event((int)$a['company']['id'], 'error', 'integration_failed', $q->method . ' ' . $q->path . ': ' . $e->getMessage());
            throw $e;
        }
    }

    private static function event(int $cid, string $level, string $code, string $msg): void
    {
        try {
            Database::platform()->insert('integration_events', ['company_id' => $cid, 'marketplace' => 'kobifix360', 'level' => $level, 'code' => mb_substr($code, 0, 60),
                'message' => mb_substr((string)Log::redact($msg), 0, 1000), 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable) {}
    }

    /** Toplu veri: ≤500 öğe, ImportRegistry işleyicisi (source='kobifix'). */
    private static function batch(string $kind, array $a, Request $q): array
    {
        $body = $q->json();
        $items = $body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || !$items) throw HttpError::validation(['items' => 'items boş olmayan bir dizi olmalı.']);
        if (count($items) > self::MAX_ITEMS) throw new HttpError(413, 'batch_too_large', 'Bir istekte en fazla ' . self::MAX_ITEMS . ' öğe gönderilebilir.', [], ['max_items' => self::MAX_ITEMS]);
        $h = ImportRegistry::get($kind) ?? throw new HttpError(503, 'handler_unavailable', 'Bu veri türü için işleyici henüz etkin değil.');
        $company = $a['company'];
        if ($h->feature() && !Entitlements::hasFeature($company, (string)$h->feature()))
            throw HttpError::planLimit('Bu veri türü firmanın paketinde bulunmuyor.', ['feature' => $h->feature()]);
        $rows = [];
        foreach ($items as $i => $it) {
            if (!is_array($it) || array_is_list($it)) throw HttpError::validation(["items.$i" => 'Her öğe bir nesne olmalı.']);
            // satır numarası 1'den başlar (dosya aktarımında 2 = ilk veri satırı; entegrasyonda dizideki sıra + 1)
            $rows[$i + 1] = array_map(fn($v) => is_bool($v) ? ($v ? '1' : '0') : (is_scalar($v) ? (string)$v : $v), $it);
        }
        $opts = [];
        foreach ((array)($body['options'] ?? []) as $k => $v) if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) && (is_scalar($v) || $v === null)) $opts[$k] = $v;
        $opts['source'] = 'kobifix';
        $ctx = new ImportContext(null, null, 'kobifix', [$h->permission()]);
        $h->process($rows, $opts, $ctx);
        $cid = (int)$company['id'];
        Audit::log('integration.batch', "kind:$kind", ['items' => count($rows), 'stats' => $ctx->stats], $cid);
        if ($ctx->stats['errors'] > 0) self::event($cid, 'warning', 'batch_row_errors', "$kind: " . $ctx->stats['errors'] . ' satır hatalı');
        return ['kind' => $kind, 'received' => count($rows), 'stats' => $ctx->stats, 'errors' => $ctx->errors];
    }

    /** Salt okunur kârlılık özeti (daily_summary). Eksik verili siparişler kâra katılmaz, ayrıca sayılır. */
    private static function profitSummary(Request $q): array
    {
        $from = (string)($q->query['date_from'] ?? date('Y-m-d', strtotime('-29 days')));
        $to = (string)($q->query['date_to'] ?? date('Y-m-d'));
        foreach (['date_from' => $from, 'date_to' => $to] as $k => $v) if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) throw HttpError::validation([$k => 'Tarih YYYY-AA-GG olmalı.']);
        if ($from > $to) throw HttpError::validation(['date_from' => 'Başlangıç bitişten sonra olamaz.']);
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) throw HttpError::validation(['date_to' => 'En fazla 366 günlük aralık sorgulanabilir.']);
        $db = Database::tenant();
        $sum = "COALESCE(SUM(orders),0) orders, COALESCE(SUM(incomplete_orders),0) incomplete_orders, COALESCE(SUM(loss_orders),0) loss_orders, COALESCE(SUM(units_sold),0) units_sold,
                COALESCE(SUM(gross_sales),0) gross_sales, COALESCE(SUM(net_sales),0) net_sales, COALESCE(SUM(complete_net_sales),0) complete_net_sales, COALESCE(SUM(product_cost),0) product_cost,
                COALESCE(SUM(commission),0) commission, COALESCE(SUM(shipping),0) shipping, COALESCE(SUM(service_fee),0) service_fee, COALESCE(SUM(return_cost),0) return_cost,
                COALESCE(SUM(ad_cost),0) ad_cost, COALESCE(SUM(contribution_profit),0) contribution_profit, COALESCE(SUM(expected_payout),0) expected_payout";
        $present = function (array $r): array {
            $o = [];
            foreach (['orders', 'incomplete_orders', 'loss_orders', 'units_sold'] as $k) $o[$k] = (int)$r[$k];
            foreach (['gross_sales', 'net_sales', 'product_cost', 'commission', 'shipping', 'service_fee', 'return_cost', 'ad_cost', 'contribution_profit', 'expected_payout'] as $k) $o[$k] = Money::toDecimal((int)$r[$k]);
            $o['margin_pct'] = Money::bpToDecimal(Money::ratioBp((int)$r['contribution_profit'], (int)$r['complete_net_sales']));
            return $o;
        };
        $tot = $db->one("SELECT $sum FROM daily_summary WHERE day BETWEEN ? AND ?", [$from, $to]);
        $stores = $db->all("SELECT s.id store_id, s.name, s.marketplace, $sum FROM daily_summary d JOIN stores s ON s.id=d.store_id WHERE d.day BETWEEN ? AND ? GROUP BY s.id, s.name, s.marketplace ORDER BY s.id", [$from, $to]);
        return [
            'period' => ['from' => $from, 'to' => $to], 'currency' => 'TRY', 'totals' => $present($tot),
            'by_store' => array_map(fn($s) => ['store_id' => (int)$s['store_id'], 'name' => $s['name'], 'marketplace' => $s['marketplace']] + $present($s), $stores),
            'data_quality' => ['incomplete_orders' => (int)$tot['incomplete_orders'], 'note' => 'Eksik verili (maliyeti bilinmeyen) siparişler kâr toplamına katılmaz.'],
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }
}
