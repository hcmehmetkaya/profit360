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

    /** Cron: süresi dolanları 'expired', dönem sonunda planlanmış düşürmeleri uygula. */
    public static function housekeeping(): array
    {
        $db = Database::platform(); $n = ['expired' => 0, 'downgraded' => 0];
        foreach ($db->all("SELECT * FROM subscriptions WHERE (status='trialing' AND trial_ends_at < NOW()) OR (status IN ('active','past_due','cancelled') AND current_period_end < DATE_SUB(NOW(), INTERVAL " . Entitlements::GRACE_DAYS . " DAY))") as $s) {
            $db->q("UPDATE subscriptions SET status='expired', updated_at=NOW() WHERE id=?", [$s['id']]);
            self::event((int)$s['company_id'], 'expired', $s['plan_code'], null); $n['expired']++;
        }
        foreach ($db->all("SELECT * FROM subscriptions WHERE status='active' AND current_period_end < NOW() AND current_period_end >= DATE_SUB(NOW(), INTERVAL " . Entitlements::GRACE_DAYS . " DAY)") as $s) {
            $db->q("UPDATE subscriptions SET status='past_due', updated_at=NOW() WHERE id=?", [$s['id']]);
        }
        return $n;
    }
}
