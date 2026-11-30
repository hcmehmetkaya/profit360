<?php
declare(strict_types=1);

namespace Profit360\Modules\Admin;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Billing\BillingService;
use Profit360\Modules\Billing\Entitlements;
use Profit360\Modules\Support\SupportService;

/** Super Admin okuma tarafı: metrikler, firma görünümü, sağlık. Firma FİNANS verisi yalnız etkin destek erişimi varken ve yalnız özet olarak. */
final class AdminService
{
    public const FEATURE_KEYS = ['profit', 'costs', 'orders', 'products', 'reports_basic', 'reports_advanced', 'imports', 'alerts', 'pricing', 'settlements', 'expenses',
        'production_costs', 'advanced_finance', 'priority_support', 'multi_company', 'custom_integrations'];
    public const LIMIT_KEYS = ['stores', 'orders_per_month', 'users', 'companies'];

    /**
     * MRR: demo olmayan, silinmemiş firmalarda etkin durumu 'active' olan aboneliklerin paket fiyatının aylık eşdeğeri (KDV hariç, kuruş).
     * Yıllık dönem → yıllık fiyat / 12 (yıllık fiyat yoksa aylık fiyat). Özel teklif (fiyatsız) paketler MRR'a katılmaz, ayrıca sayılır.
     * Churn (30 gün): son 30 günde ücretli durumdan (active/past_due/cancelled) 'expired'a düşen abonelik sayısı / (şu an aktif + bu sayı).
     */
    public static function metrics(): array
    {
        $db = Database::platform();
        $subs = $db->all("SELECT s.*, p.price_monthly, p.price_yearly, p.name plan_name FROM subscriptions s JOIN companies c ON c.id=s.company_id JOIN plans p ON p.code=s.plan_code
                          WHERE c.is_demo=0 AND c.status<>'deleted'");
        $counts = ['active' => 0, 'trialing' => 0, 'past_due' => 0, 'cancelled_active' => 0, 'expired' => 0];
        $mrr = 0; $customPriced = 0; $dist = [];
        foreach ($subs as $s) {
            $eff = Entitlements::effectiveStatus($s);
            $counts[$eff] = ($counts[$eff] ?? 0) + 1;
            if (in_array($eff, ['active', 'past_due', 'cancelled_active', 'trialing'], true)) $dist[$s['plan_code']] = ($dist[$s['plan_code']] ?? 0) + 1;
            if ($eff !== 'active') continue;
            $m = BillingService::monthlyEquivalent($s, (string)$s['billing_period']);
            if ($m === null) { $customPriced++; continue; }
            $mrr += $m;
        }
        $churned = (int)$db->val("SELECT COUNT(DISTINCT e.company_id) FROM subscription_events e JOIN companies c ON c.id=e.company_id
            WHERE c.is_demo=0 AND e.type='expired' AND e.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
              AND JSON_UNQUOTE(JSON_EXTRACT(e.data, '$.from_status')) IN ('active','past_due','cancelled')");
        $base = $counts['active'] + $churned;
        $plans = $db->all("SELECT code, name FROM plans ORDER BY sort");
        return [
            'users' => ['total' => (int)$db->val("SELECT COUNT(*) FROM users WHERE status<>'deleted'"), 'active_30d' => (int)$db->val("SELECT COUNT(*) FROM users WHERE last_login_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"),
                'new_30d' => (int)$db->val("SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")],
            'companies' => ['total' => (int)$db->val("SELECT COUNT(*) FROM companies WHERE status<>'deleted' AND is_demo=0"), 'suspended' => (int)$db->val("SELECT COUNT(*) FROM companies WHERE status='suspended'"),
                'deleted' => (int)$db->val("SELECT COUNT(*) FROM companies WHERE status='deleted'"), 'demo' => (int)$db->val("SELECT COUNT(*) FROM companies WHERE is_demo=1 AND status<>'deleted'"),
                'integrated' => (int)$db->val("SELECT COUNT(*) FROM companies WHERE mode='integrated' AND status<>'deleted'")],
            'subscriptions' => ['active' => $counts['active'], 'trialing' => $counts['trialing'], 'past_due' => $counts['past_due'], 'cancelled' => $counts['cancelled_active'], 'expired' => $counts['expired']],
            'mrr' => Money::toDecimal($mrr), 'arr' => Money::toDecimal($mrr * 12), 'currency' => 'TRY', 'mrr_note' => 'KDV hariç; demo ve test ödemeleri hariç; özel teklif paketleri dahil değil',
            'custom_priced_active' => $customPriced,
            'plan_distribution' => array_map(fn($p) => ['plan' => $p['code'], 'name' => $p['name'], 'count' => $dist[$p['code']] ?? 0], $plans),
            'churn_30d_pct' => $base > 0 ? Money::bpToDecimal(Money::ratioBp($churned, $base)) : '0.00', 'churned_30d' => $churned,
            'revenue_30d' => Money::toDecimal((int)$db->val("SELECT COALESCE(SUM(amount - discount),0) FROM payments WHERE status='paid' AND is_test=0 AND paid_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")),
            'pending_manual_payments' => (int)$db->val("SELECT COUNT(*) FROM payments WHERE status='pending' AND provider='manual'"),
            'open_tickets' => (int)$db->val("SELECT COUNT(*) FROM support_tickets WHERE status='open'"),
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    public static function companies(array $f, int $per, int $off): array
    {
        $w = ['1=1']; $p = [];
        if (!empty($f['q'])) { $w[] = "(c.name LIKE ? OR c.slug LIKE ? OR c.tax_no = ? OR EXISTS (SELECT 1 FROM memberships m2 JOIN users u2 ON u2.id=m2.user_id WHERE m2.company_id=c.id AND u2.email LIKE ?))";
            $like = '%' . addcslashes((string)$f['q'], '%_\\') . '%'; array_push($p, $like, $like, (string)$f['q'], $like); }
        if (!empty($f['status'])) { $w[] = 'c.status=?'; $p[] = (string)$f['status']; }
        if (isset($f['is_demo']) && $f['is_demo'] !== '') { $w[] = 'c.is_demo=?'; $p[] = (int)$f['is_demo']; }
        if (!empty($f['plan'])) { $w[] = 's.plan_code=?'; $p[] = (string)$f['plan']; }
        $where = implode(' AND ', $w);
        $db = Database::platform();
        $total = (int)$db->val("SELECT COUNT(*) FROM companies c LEFT JOIN subscriptions s ON s.company_id=c.id WHERE $where", $p);
        $rows = $db->all("SELECT c.id, c.name, c.slug, c.status, c.is_demo, c.mode, c.kobifix_tenant, c.created_at, c.deleted_at, s.plan_code, s.status sub_status, s.trial_ends_at, s.current_period_end,
                (SELECT u.email FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.company_id=c.id AND m.role='owner' ORDER BY m.created_at LIMIT 1) owner_email,
                (SELECT COUNT(*) FROM memberships m WHERE m.company_id=c.id) users
            FROM companies c LEFT JOIN subscriptions s ON s.company_id=c.id WHERE $where ORDER BY c.id DESC LIMIT $per OFFSET $off", $p);
        foreach ($rows as &$r) {
            $r['subscription_status'] = $r['plan_code'] === null ? 'none' : Entitlements::effectiveStatus(['status' => $r['sub_status'], 'trial_ends_at' => $r['trial_ends_at'], 'current_period_end' => $r['current_period_end']]);
            $r['is_demo'] = (bool)$r['is_demo']; $r['users'] = (int)$r['users']; unset($r['sub_status']);
        }
        return ['data' => $rows, 'meta' => ['total' => $total]];
    }

    /** Firma detayı. Finans verisi YOK; etkin destek erişimi varsa yalnız daily_summary'den özet (erişim denetim kaydına yazılır). */
    public static function company(int $id): array
    {
        $db = Database::platform();
        $c = $db->one("SELECT id, slug, name, legal_name, tax_office, tax_no, phone, city, sector, currency, status, is_demo, mode, kobifix_tenant, db_name, created_at, updated_at, deleted_at FROM companies WHERE id=?", [$id])
            ?? throw HttpError::notFound('Firma');
        $out = ['company' => $c];
        $out['members'] = $db->all("SELECT u.id, u.name, u.email, u.status, m.role, m.created_at joined_at, u.last_login_at FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.company_id=? ORDER BY m.created_at", [$id]);
        $out['subscription'] = Entitlements::summary($c) + ['raw' => $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$id])];
        $out['payments'] = BillingService::payments($id, 50);
        $out['events'] = BillingService::events($id, 50);
        $out['tickets'] = $db->all("SELECT id, subject, status, priority, created_at, updated_at FROM support_tickets WHERE company_id=? ORDER BY id DESC LIMIT 20", [$id]);
        $out['integration_events'] = $db->all("SELECT id, level, code, message, created_at FROM integration_events WHERE company_id=? ORDER BY id DESC LIMIT 20", [$id]);
        $out['usage'] = ['orders_this_month' => Entitlements::usage($id)];
        $grant = SupportService::activeGrant($id);
        $out['support_access'] = $grant ? SupportService::presentGrant($grant) : null;
        $out['financial_summary'] = null;
        if ($grant && $c['db_name'] && $c['status'] !== 'deleted') {
            $out['financial_summary'] = self::financialSummary((string)$c['db_name']);
            Audit::log('admin.support_data_viewed', "company:$id", ['grant_id' => (int)$grant['id']], $id);
        }
        unset($out['company']['db_name']);
        return $out;
    }

    /** Destek erişimi altında: yalnız günlük özet tablosundan toplamlar (sipariş/kalem/müşteri ayrıntısı YOK). */
    private static function financialSummary(string $dbName): array
    {
        $db = Database::forTenantDb($dbName);
        $q = fn(string $from) => $db->one("SELECT COALESCE(SUM(orders),0) orders, COALESCE(SUM(incomplete_orders),0) incomplete_orders, COALESCE(SUM(net_sales),0) net_sales,
            COALESCE(SUM(complete_net_sales),0) complete_net_sales, COALESCE(SUM(contribution_profit),0) contribution_profit, MIN(day) first_day, MAX(day) last_day FROM daily_summary WHERE day >= ?", [$from]);
        $fmt = fn(array $r) => ['orders' => (int)$r['orders'], 'incomplete_orders' => (int)$r['incomplete_orders'], 'net_sales' => Money::toDecimal((int)$r['net_sales']),
            'contribution_profit' => Money::toDecimal((int)$r['contribution_profit']), 'margin_pct' => Money::bpToDecimal(Money::ratioBp((int)$r['contribution_profit'], (int)$r['complete_net_sales'])),
            'first_day' => $r['first_day'], 'last_day' => $r['last_day']];
        return ['last_30_days' => $fmt($q(date('Y-m-d', strtotime('-29 days')))), 'all_time' => $fmt($q('2000-01-01')), 'source' => 'daily_summary'];
    }

    public static function health(): array
    {
        $out = ['time' => date('c')];
        try { $db = Database::platform(); $out['db'] = ['ok' => (int)$db->val("SELECT 1") === 1]; }
        catch (\Throwable $e) { return $out + ['db' => ['ok' => false, 'error' => 'Veritabanına bağlanılamadı']]; }
        $out['queue'] = [
            'backlog' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE status='queued' AND run_at <= NOW()"),
            'scheduled' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE status='queued' AND run_at > NOW()"),
            'running' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE status='running'"),
            'dead' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE status='dead'"),
            'oldest_queued_age_seconds' => ($v = $db->val("SELECT TIMESTAMPDIFF(SECOND, MIN(run_at), NOW()) FROM jobs WHERE status='queued' AND run_at <= NOW()")) === null ? null : (int)$v,
            'stale_running' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE status='running' AND locked_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)"),
        ];
        $out['mail'] = ['pending' => (int)$db->val("SELECT COUNT(*) FROM mail_outbox WHERE status='pending'"), 'failed' => (int)$db->val("SELECT COUNT(*) FROM mail_outbox WHERE status='failed'"),
            'failed_24h' => (int)$db->val("SELECT COUNT(*) FROM mail_outbox WHERE status='failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")];
        $dir = (string)Config::get('storage');
        $free = @disk_free_space($dir); $tot = @disk_total_space($dir);
        $out['disk'] = ['free_bytes' => $free === false ? null : (int)$free, 'total_bytes' => $tot === false ? null : (int)$tot,
            'free_pct' => $free && $tot ? Money::bpToDecimal(Money::ratioBp((int)$free, (int)$tot)) : null];
        $out['integration_errors_24h'] = (int)$db->val("SELECT COUNT(*) FROM integration_events WHERE level='error' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
        $out['maintenance'] = $db->val("SELECT v FROM system_settings WHERE k='maintenance_mode'") === '1';
        $out['php'] = PHP_VERSION;
        $out['ok'] = $out['db']['ok'] && $out['queue']['stale_running'] === 0 && ($out['queue']['oldest_queued_age_seconds'] ?? 0) < 900 && ($out['disk']['free_pct'] === null || (float)$out['disk']['free_pct'] > 10);
        return $out;
    }

    /** Paket gövdesini doğrular (fiyatlar decimal string → kuruş). */
    public static function planInput(array $d, bool $create): array
    {
        $set = []; $err = [];
        if ($create) {
            $code = strtolower(trim((string)($d['code'] ?? '')));
            if (!preg_match('/^[a-z0-9_]{2,30}$/', $code)) $err['code'] = 'Kod 2-30 karakter: küçük harf, rakam, alt çizgi.';
            $set['code'] = $code;
        }
        if ($create || array_key_exists('name', $d)) { $n = trim((string)($d['name'] ?? '')); if (mb_strlen($n) < 2) $err['name'] = 'Paket adı gerekli.'; $set['name'] = mb_substr($n, 0, 80); }
        if (array_key_exists('description', $d)) $set['description'] = $d['description'] === null ? null : mb_substr((string)$d['description'], 0, 400);
        foreach (['price_monthly', 'price_yearly'] as $k) if (array_key_exists($k, $d)) {
            try { $v = $d[$k] === null || $d[$k] === '' ? null : Money::parse(is_string($d[$k]) ? $d[$k] : (string)$d[$k]); } catch (\InvalidArgumentException) { $err[$k] = 'Geçersiz tutar.'; continue; }
            if ($v !== null && $v < 0) $err[$k] = 'Fiyat negatif olamaz.';
            $set[$k] = $v;
        }
        if ($create || array_key_exists('limits', $d)) {
            $l = (array)($d['limits'] ?? []); $lim = [];
            foreach (self::LIMIT_KEYS as $k) { if (!isset($l[$k]) || !is_numeric($l[$k]) || (int)$l[$k] < 0) $err["limits.$k"] = 'Sıfır ya da pozitif tam sayı olmalı.'; else $lim[$k] = (int)$l[$k]; }
            $set['limits'] = json_encode($lim);
        }
        if ($create || array_key_exists('features', $d)) {
            $f = array_values(array_unique(array_map('strval', (array)($d['features'] ?? []))));
            if ($bad = array_diff($f, self::FEATURE_KEYS)) $err['features'] = 'Bilinmeyen özellik: ' . implode(', ', $bad);
            $set['features'] = json_encode($f);
        }
        if (array_key_exists('highlights', $d)) $set['highlights'] = json_encode(array_values(array_map(fn($x) => mb_substr((string)$x, 0, 120), (array)$d['highlights'])), JSON_UNESCAPED_UNICODE);
        foreach (['is_public', 'is_custom_quote', 'active'] as $k) if (array_key_exists($k, $d)) $set[$k] = !empty($d[$k]) ? 1 : 0;
        if (array_key_exists('sort', $d)) $set['sort'] = (int)$d['sort'];
        if ($err) throw HttpError::validation($err);
        $set['updated_at'] = date('Y-m-d H:i:s');
        return $set;
    }

    public static function couponInput(array $d, bool $create): array
    {
        $set = []; $err = [];
        if ($create) {
            $code = strtoupper(trim((string)($d['code'] ?? '')));
            if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) $err['code'] = 'Kod 2-40 karakter: harf, rakam, - _';
            $set['code'] = $code; $set['created_at'] = date('Y-m-d H:i:s');
        }
        $kind = $create ? (string)($d['kind'] ?? '') : (string)($d['kind'] ?? $d['_current_kind'] ?? '');
        if ($create || array_key_exists('kind', $d)) { if (!in_array($kind, ['percent', 'amount'], true)) $err['kind'] = 'Tür percent ya da amount olmalı.'; else $set['kind'] = $kind; }
        if ($create || array_key_exists('value', $d)) {
            try { $v = $kind === 'percent' ? Money::parseBp((string)($d['value'] ?? '')) : Money::parse((string)($d['value'] ?? '')); } catch (\InvalidArgumentException) { $v = null; }
            if ($v === null || $v <= 0) $err['value'] = 'Pozitif bir değer girin.';
            elseif ($kind === 'percent' && $v > 10000) $err['value'] = 'Yüzde 100\'ü aşamaz.';
            $set['value'] = $v;
        }
        if (array_key_exists('plan_codes', $d)) {
            $pc = $d['plan_codes'] === null ? null : array_values(array_map('strval', (array)$d['plan_codes']));
            if ($pc) { $known = array_column(Database::platform()->all("SELECT code FROM plans"), 'code'); if ($bad = array_diff($pc, $known)) $err['plan_codes'] = 'Bilinmeyen paket: ' . implode(', ', $bad); }
            $set['plan_codes'] = $pc ? json_encode($pc) : null;
        }
        if (array_key_exists('max_redemptions', $d)) { $m = $d['max_redemptions']; if ($m !== null && (!is_numeric($m) || (int)$m < 1)) $err['max_redemptions'] = 'En az 1 olmalı ya da boş bırakılmalı.'; else $set['max_redemptions'] = $m === null ? null : (int)$m; }
        if (array_key_exists('valid_until', $d)) { $v = $d['valid_until']; if ($v !== null && $v !== '' && !strtotime((string)$v)) $err['valid_until'] = 'Geçersiz tarih.'; else $set['valid_until'] = $v ? date('Y-m-d H:i:s', strtotime((string)$v)) : null; }
        foreach (['first_payment_only', 'active'] as $k) if (array_key_exists($k, $d)) $set[$k] = !empty($d[$k]) ? 1 : 0;
        if ($err) throw HttpError::validation($err);
        return $set;
    }
}
