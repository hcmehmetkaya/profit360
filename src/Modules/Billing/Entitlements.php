<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;

/**
 * Paket hakları ve kullanım limitleri — BACKEND'DE uygulanır (frontend yalnız gösterir).
 * Abonelik durumu → yazma izni:
 *   trialing (deneme bitmedi) | active | past_due (3 gün tolerans) → yazma açık
 *   expired | cancelled (dönem bitti) → salt okunur (veriler korunur)
 * Demo firmaları her zaman tam yetkili ama demo verisiyle yalıtılmıştır.
 */
final class Entitlements
{
    public const GRACE_DAYS = 3;

    public static function subscription(int $companyId): ?array
    {
        return Database::platform()->one("SELECT s.*, p.name plan_name, p.limits, p.features FROM subscriptions s JOIN plans p ON p.code=s.plan_code WHERE s.company_id=?", [$companyId]);
    }

    /** Etkin durum (süre geçmişse 'expired' olarak yorumlanır; kalıcı güncellemeyi cron yapar). */
    public static function effectiveStatus(?array $s): string
    {
        if (!$s) return 'none';
        $now = date('Y-m-d H:i:s');
        return match ($s['status']) {
            'trialing' => $s['trial_ends_at'] !== null && $s['trial_ends_at'] < $now ? 'expired' : 'trialing',
            'active' => $s['current_period_end'] !== null && $s['current_period_end'] < $now ? ($s['current_period_end'] > date('Y-m-d H:i:s', strtotime('-' . self::GRACE_DAYS . ' days')) ? 'past_due' : 'expired') : 'active',
            'past_due' => $s['current_period_end'] !== null && $s['current_period_end'] > date('Y-m-d H:i:s', strtotime('-' . self::GRACE_DAYS . ' days')) ? 'past_due' : 'expired',
            'cancelled' => $s['current_period_end'] !== null && $s['current_period_end'] > $now ? 'cancelled_active' : 'expired',
            default => (string)$s['status'],
        };
    }

    public static function canWrite(array $company): bool
    {
        if ((int)$company['is_demo'] === 1) return true;
        return in_array(self::effectiveStatus(self::subscription((int)$company['id'])), ['trialing', 'active', 'past_due', 'cancelled_active'], true);
    }

    public static function limits(int $companyId): array
    {
        $s = self::subscription($companyId);
        $l = $s ? (json_decode((string)$s['limits'], true) ?: []) : [];
        if ($s && $s['custom_limits']) $l = array_replace($l, json_decode((string)$s['custom_limits'], true) ?: []);
        return $l + ['stores' => 0, 'orders_per_month' => 0, 'users' => 1, 'companies' => 1];
    }

    public static function features(int $companyId): array
    {
        $s = self::subscription($companyId);
        if (!$s) return [];
        $f = json_decode((string)$s['features'], true) ?: [];
        // deneme süresince PRO özellikleri açık: kullanıcı ürünü tam görerek karar verir (limitler seçilen paketinki)
        if (self::effectiveStatus($s) === 'trialing') $f = array_values(array_unique(array_merge($f, json_decode((string)Database::platform()->val("SELECT features FROM plans WHERE code='pro'"), true) ?: [])));
        return $f;
    }

    public static function hasFeature(array $company, string $feature): bool
    {
        if ((int)$company['is_demo'] === 1) return true;
        return in_array($feature, self::features((int)$company['id']), true);
    }

    public static function usage(int $companyId, string $metric = 'orders', ?string $period = null): int
    {
        return (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND period=? AND metric=?", [$companyId, $period ?? date('Y-m'), $metric]);
    }

    /** Aylık sipariş sayacı. Limit aşımında yeni sipariş KAYDEDİLMEZ değil — kaydedilir ama aşım bayrağı uyarı üretir; içe aktarım limitte durdurulur. */
    public static function addUsage(int $companyId, int $n, string $metric = 'orders', ?string $period = null): void
    {
        if ($n <= 0) return;
        Database::platform()->q("INSERT INTO usage_counters(company_id, period, metric, value) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE value=value+VALUES(value)", [$companyId, $period ?? date('Y-m'), $metric, $n]);
    }

    /** Bu ay kaç sipariş daha alınabilir (null = sınırsız). */
    public static function remainingOrders(array $company): ?int
    {
        if ((int)$company['is_demo'] === 1) return null;
        $lim = (int)(self::limits((int)$company['id'])['orders_per_month'] ?? 0);
        if ($lim <= 0) return null;
        return max(0, $lim - self::usage((int)$company['id']));
    }

    public static function assertCanAddStore(array $company, int $currentStores): void
    {
        $lim = (int)self::limits((int)$company['id'])['stores'];
        if ((int)$company['is_demo'] !== 1 && $currentStores >= $lim)
            throw HttpError::planLimit("Paketiniz en fazla $lim mağaza bağlamaya izin veriyor. Daha fazla mağaza için paketinizi yükseltin.", ['limit' => 'stores', 'max' => $lim]);
    }

    public static function assertCanAddUser(array $company): void
    {
        $lim = (int)self::limits((int)$company['id'])['users'];
        $db = Database::platform();
        $n = (int)$db->val("SELECT COUNT(*) FROM memberships WHERE company_id=?", [$company['id']]) + (int)$db->val("SELECT COUNT(*) FROM invitations WHERE company_id=? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > NOW()", [$company['id']]);
        if ($n >= $lim) throw HttpError::planLimit("Paketiniz en fazla $lim kullanıcıya izin veriyor.", ['limit' => 'users', 'max' => $lim]);
    }

    public static function summary(array $company): array
    {
        $s = self::subscription((int)$company['id']);
        return [
            'plan' => $s['plan_code'] ?? null, 'plan_name' => $s['plan_name'] ?? null, 'status' => self::effectiveStatus($s),
            'trial_ends_at' => $s['trial_ends_at'] ?? null, 'current_period_end' => $s['current_period_end'] ?? null, 'cancel_at_period_end' => (bool)($s['cancel_at_period_end'] ?? false),
            'pending_plan' => $s['pending_plan_code'] ?? null,
            'limits' => self::limits((int)$company['id']), 'features' => (int)$company['is_demo'] === 1 ? ['*'] : self::features((int)$company['id']),
            'usage' => ['orders' => self::usage((int)$company['id'])], 'can_write' => self::canWrite($company),
        ];
    }
}
