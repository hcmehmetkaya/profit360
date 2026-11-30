<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;

/** Abonelik yaşam döngüsü. Ödeme sağlayıcısından bağımsız: aktivasyon yalnız DOĞRULANMIŞ ödeme (ya da super admin onayı) ile. */
final class SubscriptionService
{
    public static function startTrial(int $companyId, string $plan = 'pro'): void
    {
        $days = (int)Config::get('billing.trial_days', 14);
        $now = date('Y-m-d H:i:s');
        Database::platform()->q("INSERT IGNORE INTO subscriptions(company_id, plan_code, status, billing_period, trial_ends_at, provider, created_at, updated_at) VALUES(?,?, 'trialing', 'monthly', ?, 'manual', ?, ?)",
            [$companyId, $plan, date('Y-m-d H:i:s', strtotime("+$days days")), $now, $now]);
        self::event($companyId, 'trial_started', null, $plan, ['days' => $days]);
    }

    /** Doğrulanmış ödeme sonrası dönemi başlatır/uzatır. Test ödemesi reddedilir. */
    public static function activateFromPayment(array $payment, ?int $actorUserId = null): void
    {
        if ((int)$payment['is_test'] === 1) throw new \DomainException('Test ödemesi aboneliği aktive edemez.');
        if ($payment['status'] !== 'paid') throw new \DomainException('Ödeme tamamlanmamış.');
        $db = Database::platform();
        $db->tx(function ($db) use ($payment, $actorUserId) {
            $s = $db->one("SELECT * FROM subscriptions WHERE company_id=? FOR UPDATE", [$payment['company_id']]);
            $start = $payment['period_start'] ?? date('Y-m-d H:i:s');
            $end = $payment['period_end'] ?? date('Y-m-d H:i:s', strtotime($start . ($payment['billing_period'] === 'yearly' ? ' +1 year' : ' +1 month')));
            if ($s) {
                $db->q("UPDATE subscriptions SET plan_code=?, status='active', billing_period=?, current_period_start=?, current_period_end=?, cancel_at_period_end=0, cancelled_at=NULL,
                        pending_plan_code=NULL, provider=?, updated_at=NOW() WHERE company_id=?", [$payment['plan_code'], $payment['billing_period'], $start, $end, $payment['provider'], $payment['company_id']]);
            } else {
                $db->q("INSERT INTO subscriptions(company_id, plan_code, status, billing_period, current_period_start, current_period_end, provider, created_at, updated_at) VALUES(?,?,'active',?,?,?,?,NOW(),NOW())",
                    [$payment['company_id'], $payment['plan_code'], $payment['billing_period'], $start, $end, $payment['provider']]);
            }
            self::event((int)$payment['company_id'], $s && $s['status'] === 'active' ? ($s['plan_code'] === $payment['plan_code'] ? 'renewed' : 'upgraded') : 'activated', $s['plan_code'] ?? null, $payment['plan_code'],
                ['payment_id' => $payment['id'], 'period_end' => $end], $actorUserId);
        });
        Audit::log('subscription.activated', 'payment:' . $payment['id'], ['plan' => $payment['plan_code'], 'provider' => $payment['provider']], (int)$payment['company_id']);
    }

    public static function event(int $companyId, string $type, ?string $from, ?string $to, array $data = [], ?int $actor = null): void
    {
        Database::platform()->insert('subscription_events', ['company_id' => $companyId, 'type' => $type, 'from_plan' => $from, 'to_plan' => $to, 'data' => $data, 'actor_user_id' => $actor, 'created_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Cron (her 10 dk): 1) dönem sonu gelen paket düşürmelerini uygula, 2) dönem sonunda iptal edilenleri kapat,
     * 3) süresi dolanları 'expired', 4) yarım kalmış kartlı ödemeleri iptal et.
     */
    public static function housekeeping(): array
    {
        $db = Database::platform(); $n = ['expired' => 0, 'downgraded' => 0, 'cancelled_closed' => 0, 'stale_payments' => 0];
        foreach ($db->all("SELECT * FROM subscriptions WHERE pending_plan_code IS NOT NULL AND current_period_end IS NOT NULL AND current_period_end <= NOW()") as $s) {
            $ok = $db->q("UPDATE subscriptions SET plan_code=pending_plan_code, pending_plan_code=NULL, updated_at=NOW() WHERE id=? AND pending_plan_code=?", [$s['id'], $s['pending_plan_code']])->rowCount();
            if ($ok) { self::event((int)$s['company_id'], 'downgraded', $s['plan_code'], $s['pending_plan_code'], ['period_end' => $s['current_period_end']]); $n['downgraded']++;
                Audit::log('subscription.downgrade_applied', 'company:' . $s['company_id'], ['from' => $s['plan_code'], 'to' => $s['pending_plan_code']], (int)$s['company_id']); }
        }
        foreach ($db->all("SELECT * FROM subscriptions WHERE status='cancelled' AND current_period_end IS NOT NULL AND current_period_end < NOW()") as $s) {
            $db->q("UPDATE subscriptions SET status='expired', updated_at=NOW() WHERE id=?", [$s['id']]);
            self::event((int)$s['company_id'], 'expired', $s['plan_code'], null, ['from_status' => 'cancelled']); $n['cancelled_closed']++;
        }
        foreach ($db->all("SELECT * FROM subscriptions WHERE (status='trialing' AND trial_ends_at < NOW()) OR (status IN ('active','past_due','cancelled') AND current_period_end < DATE_SUB(NOW(), INTERVAL " . Entitlements::GRACE_DAYS . " DAY))") as $s) {
            $db->q("UPDATE subscriptions SET status='expired', updated_at=NOW() WHERE id=?", [$s['id']]);
            self::event((int)$s['company_id'], 'expired', $s['plan_code'], null, ['from_status' => $s['status']]); $n['expired']++;
        }
        foreach ($db->all("SELECT * FROM subscriptions WHERE status='active' AND current_period_end < NOW() AND current_period_end >= DATE_SUB(NOW(), INTERVAL " . Entitlements::GRACE_DAYS . " DAY)") as $s) {
            $db->q("UPDATE subscriptions SET status='past_due', updated_at=NOW() WHERE id=?", [$s['id']]);
        }
        $n['stale_payments'] = BillingService::expireStalePayments();
        return $n;
    }

    /** Paket düşürme: dönem sonunda uygulanır (housekeeping). Ödeme gerekmez. */
    public static function scheduleDowngrade(int $companyId, string $planCode, ?int $actor = null): void
    {
        $db = Database::platform();
        $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]) ?? throw new \DomainException('Abonelik yok.');
        $db->q("UPDATE subscriptions SET pending_plan_code=?, updated_at=NOW() WHERE company_id=?", [$planCode, $companyId]);
        self::event($companyId, 'downgrade_scheduled', $s['plan_code'], $planCode, ['effective_at' => $s['current_period_end']], $actor);
        Audit::log('billing.downgrade_scheduled', "company:$companyId", ['from' => $s['plan_code'], 'to' => $planCode, 'effective_at' => $s['current_period_end']], $companyId);
    }

    /** Dönem sonunda iptal: dönem bitene kadar kullanım devam eder (cancelled_active), sonra salt okunur. */
    public static function cancelAtPeriodEnd(int $companyId, ?int $actor = null, string $reason = ''): array
    {
        $db = Database::platform();
        $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        if (!$s || in_array(Entitlements::effectiveStatus($s), ['expired', 'none'], true)) throw new \DomainException('İptal edilecek etkin bir abonelik yok.');
        if ((int)$s['cancel_at_period_end'] === 1) return $s;
        $status = in_array($s['status'], ['active', 'past_due'], true) ? 'cancelled' : $s['status'];
        $db->q("UPDATE subscriptions SET status=?, cancel_at_period_end=1, cancelled_at=NOW(), updated_at=NOW() WHERE company_id=?", [$status, $companyId]);
        self::event($companyId, 'cancelled', $s['plan_code'], null, ['effective_at' => $s['status'] === 'trialing' ? $s['trial_ends_at'] : $s['current_period_end'], 'reason' => mb_substr($reason, 0, 300)], $actor);
        Audit::log('billing.cancelled', "company:$companyId", ['reason' => mb_substr($reason, 0, 300)], $companyId);
        return $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
    }

    /** İptali geri al (dönem bitmeden). */
    public static function resume(int $companyId, ?int $actor = null): array
    {
        $db = Database::platform();
        $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        if (!$s || (int)$s['cancel_at_period_end'] !== 1) throw new \DomainException('İptal edilmiş bir abonelik yok.');
        $eff = Entitlements::effectiveStatus($s);
        if (!in_array($eff, ['cancelled_active', 'trialing'], true)) throw new \DomainException('Dönem sona erdiği için iptal geri alınamaz; yeni ödeme yapın.');
        $status = $s['status'] === 'cancelled' ? 'active' : $s['status'];
        $db->q("UPDATE subscriptions SET status=?, cancel_at_period_end=0, cancelled_at=NULL, updated_at=NOW() WHERE company_id=?", [$status, $companyId]);
        self::event($companyId, 'reactivated', $s['plan_code'], $s['plan_code'], [], $actor);
        Audit::log('billing.resumed', "company:$companyId", [], $companyId);
        return $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
    }

    /**
     * Super admin manuel düzenleme (ödeme dışı aktivasyon/uzatma/özel limit). Her çağrı denetim kaydı + abonelik olayı üretir.
     * $d: plan_code?, status? (trialing|active|past_due|cancelled|expired), billing_period?, extend_days?, current_period_end?, trial_ends_at?, custom_limits? (dizi|null), reason (zorunlu)
     */
    public static function adminUpdate(int $companyId, array $d, int $actor): array
    {
        $db = Database::platform();
        $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        $now = date('Y-m-d H:i:s');
        if (!$s) {
            $db->insert('subscriptions', ['company_id' => $companyId, 'plan_code' => 'start', 'status' => 'expired', 'billing_period' => 'monthly', 'provider' => 'manual', 'created_at' => $now, 'updated_at' => $now]);
            $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        }
        $set = [];
        if (isset($d['plan_code'])) $set['plan_code'] = (string)$d['plan_code'];
        if (isset($d['status'])) $set['status'] = (string)$d['status'];
        if (isset($d['billing_period'])) $set['billing_period'] = (string)$d['billing_period'];
        if (array_key_exists('custom_limits', $d)) $set['custom_limits'] = $d['custom_limits'] === null ? null : json_encode($d['custom_limits']);
        if (isset($d['trial_ends_at'])) $set['trial_ends_at'] = (string)$d['trial_ends_at'];
        if (isset($d['current_period_end'])) $set['current_period_end'] = (string)$d['current_period_end'];
        if (!empty($d['extend_days'])) {
            $base = max((string)($set['current_period_end'] ?? $s['current_period_end'] ?? $now), $now);
            $set['current_period_end'] = date('Y-m-d H:i:s', strtotime($base . ' +' . (int)$d['extend_days'] . ' days'));
            if (!isset($set['status']) && in_array($s['status'], ['expired', 'past_due', 'trialing'], true)) $set['status'] = 'active';
        }
        if (($set['status'] ?? null) === 'active' && $s['current_period_start'] === null) $set['current_period_start'] = $now;
        if (($set['status'] ?? null) === 'active') { $set['cancel_at_period_end'] = 0; $set['cancelled_at'] = null; }
        if (!$set) throw new \DomainException('Değişiklik yok.');
        $set['updated_at'] = $now;
        $db->update('subscriptions', $set, 'company_id=?', [$companyId]);
        $after = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        $diff = [];
        foreach ($set as $k => $v) if ($k !== 'updated_at') $diff[$k] = ['from' => $s[$k] ?? null, 'to' => $after[$k] ?? null];
        self::event($companyId, 'admin_updated', $s['plan_code'], $after['plan_code'], ['changes' => $diff, 'reason' => mb_substr((string)($d['reason'] ?? ''), 0, 300)], $actor);
        Audit::log('admin.subscription_updated', "company:$companyId", ['changes' => $diff, 'reason' => (string)($d['reason'] ?? '')], $companyId);
        return $after;
    }

    /** KVKK firma silme: abonelik dönem sonunda değil HEMEN iptal edilir (iade politikası ayrı yürütülür). */
    public static function cancelForDeletion(int $companyId, ?int $actor = null): void
    {
        $db = Database::platform();
        $s = $db->one("SELECT * FROM subscriptions WHERE company_id=?", [$companyId]);
        if (!$s) return;
        $db->q("UPDATE subscriptions SET status='expired', cancel_at_period_end=1, cancelled_at=NOW(), pending_plan_code=NULL, updated_at=NOW() WHERE company_id=?", [$companyId]);
        foreach ($db->all("SELECT id FROM payments WHERE company_id=? AND status='pending'", [$companyId]) as $p) BillingService::failPayment((int)$p['id'], 'Firma silindi', 'cancelled');
        self::event($companyId, 'cancelled', $s['plan_code'], null, ['reason' => 'company_deleted'], $actor);
    }
}
