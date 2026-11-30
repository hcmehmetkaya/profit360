<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Log;
use Profit360\Core\Mailer;
use Profit360\Core\Money;
use Profit360\Modules\Billing\Providers\IyzicoProvider;
use Profit360\Modules\Billing\Providers\ManualProvider;
use Profit360\Modules\Billing\Providers\PaymentProvider;
use Profit360\Modules\Billing\Providers\PaytrProvider;

/**
 * Ödeme akışı: fiyat teklifi → ödeme kaydı (pending) → sağlayıcı → doğrulanmış ödeme (markPaid) → abonelik aktivasyonu.
 *
 * Tutarlar (kuruş): amount = paket liste fiyatı (KDV hariç), discount = kupon indirimi (KDV hariç),
 * vat = (amount − discount) × %20, total = amount − discount + vat (tahsil edilen).
 * Yıllık fiyat tanımlı değilse yıllık = 12 × aylık (indirim uydurulmaz).
 *
 * Dönem kuralları (markPaid):
 *   - subscribe : yeni abonelik. Deneme süresi devam ediyorsa ödenen dönem deneme bitiminden başlar (kalan günler yanmaz).
 *   - renewal   : aynı paket, dönem devam ediyorsa yeni dönem mevcut dönem bitiminden başlar.
 *   - upgrade   : üst paket ŞİMDİ başlar ve tam dönem ücretlendirilir; eski paketin kalan günleri iade/mahsup EDİLMEZ (docs/API.md).
 * Paket düşürme ödeme gerektirmez: pending_plan_code dönem sonunda housekeeping ile uygulanır.
 */
final class BillingService
{
    public const VAT_BP = 2000;
    public const PERIODS = ['monthly', 'yearly'];

    /** @return array<string, PaymentProvider> */
    public static function providerObjects(): array
    {
        return ['manual' => new ManualProvider(), 'paytr' => new PaytrProvider(), 'iyzico' => new IyzicoProvider()];
    }

    /** Checkout'ta sunulan sağlayıcılar (manual her zaman; paytr kimlik bilgisi varsa; iyzico doğrulanana kadar asla). */
    public static function providers(): array
    {
        return array_values(array_keys(array_filter(self::providerObjects(), fn(PaymentProvider $p) => $p->available())));
    }

    public static function plan(string $code, bool $activeOnly = true): array
    {
        $p = Database::platform()->one("SELECT * FROM plans WHERE code=?" . ($activeOnly ? ' AND active=1' : ''), [$code]);
        if (!$p) throw HttpError::validation(['plan_code' => 'Paket bulunamadı.']);
        return $p;
    }

    /** Paketin dönem fiyatı (kuruş, KDV hariç) ya da null (özel teklif). */
    public static function periodPrice(array $plan, string $period): ?int
    {
        if ($plan['price_monthly'] === null && $plan['price_yearly'] === null) return null;
        if ($period === 'yearly') return $plan['price_yearly'] !== null ? (int)$plan['price_yearly'] : ($plan['price_monthly'] !== null ? (int)$plan['price_monthly'] * 12 : null);
        return $plan['price_monthly'] !== null ? (int)$plan['price_monthly'] : null;
    }

    /** Aylık eşdeğer fiyat (MRR ve paket sıralaması için). */
    public static function monthlyEquivalent(array $plan, string $period): ?int
    {
        $p = self::periodPrice($plan, $period);
        return $p === null ? null : ($period === 'yearly' ? Money::mulDiv($p, 1, 12) : $p);
    }

    /** @return array{plan:array, period:string, amount:int, discount:int, vat:int, total:int, coupon:?array} */
    public static function quote(string $planCode, string $period, ?string $couponCode, ?int $companyId): array
    {
        if (!in_array($period, self::PERIODS, true)) throw HttpError::validation(['billing_period' => 'Dönem aylık ya da yıllık olmalı.']);
        $plan = self::plan($planCode);
        if ((int)$plan['is_custom_quote'] === 1) throw new HttpError(422, 'custom_quote', 'Bu paket için özel teklif hazırlanır. Lütfen bizimle iletişime geçin.', ['plan_code' => 'Özel teklif paketi']);
        $amount = self::periodPrice($plan, $period);
        if ($amount === null || $amount <= 0) throw HttpError::validation(['plan_code' => 'Paket fiyatı tanımlı değil.']);
        $coupon = null; $discount = 0;
        if ($couponCode !== null && trim($couponCode) !== '') {
            $coupon = CouponService::validate($couponCode, $planCode, $companyId);
            $discount = CouponService::discount($coupon, $amount);
        }
        $net = $amount - $discount;
        $vat = Money::pct($net, self::VAT_BP);
        return ['plan' => $plan, 'period' => $period, 'amount' => $amount, 'discount' => $discount, 'vat' => $vat, 'total' => $net + $vat, 'coupon' => $coupon];
    }

    public static function presentQuote(array $q): array
    {
        return [
            'plan_code' => $q['plan']['code'], 'plan_name' => $q['plan']['name'], 'billing_period' => $q['period'],
            'amount' => Money::toDecimal($q['amount']), 'discount' => Money::toDecimal($q['discount']), 'vat' => Money::toDecimal($q['vat']),
            'vat_pct' => Money::bpToDecimal(self::VAT_BP), 'total' => Money::toDecimal($q['total']), 'currency' => 'TRY',
            'coupon' => $q['coupon'] ? ['code' => $q['coupon']['code'], 'kind' => $q['coupon']['kind']] : null,
        ];
    }

    private static function isPaidStatus(string $eff): bool { return in_array($eff, ['active', 'past_due', 'cancelled_active'], true); }

    private static function rank(array $plan): int { return (int)(self::monthlyEquivalent($plan, 'monthly') ?? PHP_INT_MAX); }

    /**
     * Ödeme başlatır. $d: plan_code, billing_period, coupon_code?, provider.
     * @param string $purpose '' = otomatik belirlenir
     */
    public static function checkout(array $company, array $user, array $d, string $ip, string $purpose = ''): array
    {
        if ((int)$company['is_demo'] === 1) throw HttpError::validation(['company' => 'Demo firması için ödeme yapılamaz.'], 'Demo firması için ödeme yapılamaz.');
        $providerCode = (string)($d['provider'] ?? 'manual');
        $objs = self::providerObjects();
        if (!isset($objs[$providerCode])) throw HttpError::validation(['provider' => 'Geçersiz ödeme yöntemi.']);
        $provider = $objs[$providerCode];
        if (!$provider->available()) throw new HttpError(422, 'provider_unavailable', $providerCode === 'iyzico' ? 'iyzico ile ödeme henüz etkin değil.' : 'Bu ödeme yöntemi şu anda kullanılamıyor.', ['provider' => 'Kullanılamıyor']);

        $planCode = (string)($d['plan_code'] ?? '');
        $q = self::quote($planCode, (string)($d['billing_period'] ?? 'monthly'), isset($d['coupon_code']) ? (string)$d['coupon_code'] : null, (int)$company['id']);
        $sub = Entitlements::subscription((int)$company['id']);
        $eff = Entitlements::effectiveStatus($sub);
        if ($purpose === '') {
            if ($sub && self::isPaidStatus($eff) && $sub['plan_code'] !== $planCode) {
                $cur = Database::platform()->one("SELECT * FROM plans WHERE code=?", [$sub['plan_code']]);
                if ($cur && self::rank($q['plan']) <= self::rank($cur))
                    throw new HttpError(422, 'downgrade_requires_change_plan', 'Daha düşük pakete geçiş dönem sonunda uygulanır. Paket değiştir seçeneğini kullanın.');
                $purpose = 'upgrade';
            } else {
                $purpose = $sub && self::isPaidStatus($eff) ? 'renewal' : 'subscribe';
            }
        }
        $db = Database::platform();
        if ((int)$db->val("SELECT COUNT(*) FROM payments WHERE company_id=? AND status='pending' AND provider='manual'", [$company['id']]) >= 3 && $providerCode === 'manual')
            throw HttpError::validation(['provider' => 'Onay bekleyen 3 havale ödemeniz var. Yeni ödeme oluşturmadan önce destek ekibiyle iletişime geçin.'], 'Onay bekleyen 3 havale ödemeniz var.');

        $payment = $db->tx(function (Db $db) use ($company, $user, $q, $providerCode, $purpose, $ip) {
            $now = date('Y-m-d H:i:s');
            for ($i = 0; ; $i++) {
                $ref = $providerCode === 'paytr' ? PaytrProvider::newOid((int)$company['id']) : ($providerCode === 'manual' ? ManualProvider::newReference() : 'IYZ' . bin2hex(random_bytes(8)));
                if (!$db->val("SELECT 1 FROM payments WHERE provider=? AND provider_ref=?", [$providerCode, $ref])) break;
                if ($i > 20) throw new \RuntimeException('Ödeme referansı üretilemedi.');
            }
            $id = $db->insert('payments', [
                'company_id' => $company['id'], 'plan_code' => $q['plan']['code'], 'billing_period' => $q['period'], 'purpose' => $purpose,
                'amount' => $q['amount'], 'discount' => $q['discount'], 'vat' => $q['vat'], 'total' => $q['total'], 'currency' => 'TRY',
                'coupon_code' => $q['coupon']['code'] ?? null, 'provider' => $providerCode, 'provider_ref' => $ref, 'status' => 'pending',
                'is_test' => $providerCode === 'paytr' && PaytrProvider::testMode() ? 1 : 0,
                'user_ip' => mb_substr($ip, 0, 64), 'created_by' => $user['id'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($q['coupon']) CouponService::reserve($db, $q['coupon']['code'], (int)$company['id'], $id);
            return $db->one("SELECT * FROM payments WHERE id=?", [$id]);
        });
        Audit::log('billing.checkout', 'payment:' . $payment['id'], ['plan' => $planCode, 'period' => $q['period'], 'provider' => $providerCode, 'purpose' => $purpose,
            'total' => Money::toDecimal($q['total']), 'coupon' => $payment['coupon_code']], (int)$company['id']);
        try {
            $res = $provider->start($payment, ['email' => $user['email'], 'name' => $user['name'], 'phone' => $company['phone'] ?? null, 'address' => $company['city'] ?? null,
                'ip' => $ip, 'plan_name' => $q['plan']['name']]);
        } catch (\Throwable $e) {
            self::failPayment((int)$payment['id'], 'Sağlayıcı başlatılamadı', 'failed');
            throw $e;
        }
        return ['payment_id' => (int)$payment['id'], 'provider' => $providerCode, 'purpose' => $purpose, 'reference' => $payment['provider_ref']] + $res
            + ['quote' => self::presentQuote($q), 'payment' => self::presentPayment($payment)];
    }

    /** Ödenen dönemin başlangıç/bitişi. */
    public static function periodFor(array $payment, ?array $sub): array
    {
        $now = date('Y-m-d H:i:s');
        $start = $now;
        if ($payment['purpose'] !== 'upgrade' && $sub) {
            if ($sub['status'] === 'trialing' && $sub['trial_ends_at'] !== null && $sub['trial_ends_at'] > $now) $start = $sub['trial_ends_at'];
            elseif ($sub['plan_code'] === $payment['plan_code'] && in_array($sub['status'], ['active', 'past_due', 'cancelled'], true)
                && $sub['current_period_end'] !== null && $sub['current_period_end'] > $now) $start = $sub['current_period_end'];
        }
        $end = date('Y-m-d H:i:s', strtotime($start . ($payment['billing_period'] === 'yearly' ? ' +1 year' : ' +1 month')));
        return [$start, $end];
    }

    /**
     * Doğrulanmış ödeme: kilit altında (SELECT ... FOR UPDATE) idempotent. Test ödemesi kaydedilir ama aboneliği ASLA aktive etmez.
     * $o: actor (super admin kullanıcı id, manuel onayda), raw (sağlayıcı bildirimi), is_test, paid_amount (kuruş, sağlayıcının bildirdiği)
     * @return string activated | test_recorded | duplicate | not_found | amount_mismatch
     */
    public static function markPaid(int $paymentId, array $o = []): string
    {
        $db = Database::platform();
        $result = $db->tx(function (Db $db) use ($paymentId, $o) {
            $p = $db->one("SELECT * FROM payments WHERE id=? FOR UPDATE", [$paymentId]);
            if (!$p) return 'not_found';
            if ($p['status'] !== 'pending') return 'duplicate';                 // aynı bildirim / onay ikinci kez: hiçbir şey değişmez
            $isTest = (int)$p['is_test'] === 1 || !empty($o['is_test']);
            $raw = $o['raw'] ?? null;
            if (isset($o['paid_amount']) && $o['paid_amount'] !== null && (int)$o['paid_amount'] < (int)$p['total']) {
                $db->update('payments', ['status' => 'failed', 'fail_reason' => 'Tahsil edilen tutar (' . Money::toDecimal((int)$o['paid_amount']) . ') beklenenden az — inceleme gerekli', 'raw' => $raw, 'is_test' => $isTest ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$p['id']]);
                CouponService::release($db, (int)$p['id']);
                return 'amount_mismatch';
            }
            $sub = $db->one("SELECT * FROM subscriptions WHERE company_id=? FOR UPDATE", [$p['company_id']]);
            [$start, $end] = self::periodFor($p, $sub);
            $db->update('payments', ['status' => 'paid', 'paid_at' => date('Y-m-d H:i:s'), 'period_start' => $start, 'period_end' => $end, 'is_test' => $isTest ? 1 : 0,
                'approved_by' => $o['actor'] ?? null, 'approved_at' => isset($o['actor']) ? date('Y-m-d H:i:s') : null, 'raw' => $raw, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$p['id']]);
            $p = $db->one("SELECT * FROM payments WHERE id=?", [$p['id']]);
            if ($isTest) {
                CouponService::release($db, (int)$p['id']);
                SubscriptionService::event((int)$p['company_id'], 'test_payment', $sub['plan_code'] ?? null, $p['plan_code'], ['payment_id' => (int)$p['id'], 'note' => 'Test ödemesi: abonelik aktive edilmedi']);
                return 'test_recorded';
            }
            CouponService::markRedeemed($db, (int)$p['id']);
            SubscriptionService::activateFromPayment($p, $o['actor'] ?? null);
            return 'activated';
        });
        if ($result === 'activated') self::notifyPaid($paymentId);
        if ($result === 'amount_mismatch') Log::error('payment_amount_mismatch', ['payment' => $paymentId, 'paid' => $o['paid_amount'] ?? null]);
        if ($result === 'test_recorded') Audit::log('billing.test_payment_recorded', 'payment:' . $paymentId, [], (int)$db->val("SELECT company_id FROM payments WHERE id=?", [$paymentId]));
        return $result;
    }

    /** Ödeme başarısız / reddedildi / iptal. Yalnız pending ödemeler değişir; kupon rezervasyonu geri alınır. */
    public static function failPayment(int $paymentId, string $reason, string $status = 'failed', ?array $raw = null): bool
    {
        if (!in_array($status, ['failed', 'cancelled'], true)) throw new \InvalidArgumentException('status');
        return Database::platform()->tx(function (Db $db) use ($paymentId, $reason, $status, $raw) {
            $p = $db->one("SELECT * FROM payments WHERE id=? FOR UPDATE", [$paymentId]);
            if (!$p || $p['status'] !== 'pending') return false;
            $set = ['status' => $status, 'fail_reason' => mb_substr($reason, 0, 300), 'updated_at' => date('Y-m-d H:i:s')];
            if ($raw !== null) $set['raw'] = $raw;
            $db->update('payments', $set, 'id=?', [$paymentId]);
            CouponService::release($db, $paymentId);
            return true;
        });
    }

    private static function notifyPaid(int $paymentId): void
    {
        try {
            $db = Database::platform();
            $p = $db->one("SELECT p.*, pl.name plan_name FROM payments p JOIN plans pl ON pl.code=p.plan_code WHERE p.id=?", [$paymentId]);
            $u = $p && $p['created_by'] ? $db->one("SELECT email, name FROM users WHERE id=?", [$p['created_by']]) : null;
            if ($u) Mailer::queue($u['email'], 'Ödemeniz alındı · ' . $p['plan_name'], 'Aboneliğiniz aktif',
                '<p>' . htmlspecialchars($p['plan_name']) . ' paketi için ' . Money::format((int)$p['total']) . ' tutarındaki ödemeniz alındı.</p><p>Kullanım dönemi: '
                . date('d.m.Y', strtotime((string)$p['period_start'])) . ' – ' . date('d.m.Y', strtotime((string)$p['period_end'])) . '</p>',
                rtrim((string)Config::get('app_url'), '/') . '/app/billing', 'Aboneliği görüntüle');
        } catch (\Throwable $e) { Log::error('billing_notify_failed', ['err' => $e->getMessage()]); }
    }

    /**
     * Paket değişikliği. Ücretli dönem yoksa normal ödeme başlatır.
     *  - üst paket: yeni ödeme (purpose=upgrade), ödendiğinde yeni paket ŞİMDİ başlar
     *  - alt paket: pending_plan_code, dönem sonunda housekeeping uygular (ödeme yok)
     *  - aynı paket + bekleyen düşürme: düşürme iptal edilir
     */
    public static function changePlan(array $company, array $user, array $d, string $ip): array
    {
        $planCode = (string)($d['plan_code'] ?? '');
        $target = self::plan($planCode);
        if ((int)$target['is_custom_quote'] === 1) throw new HttpError(422, 'custom_quote', 'Bu paket için özel teklif hazırlanır. Lütfen bizimle iletişime geçin.', ['plan_code' => 'Özel teklif paketi']);
        $cid = (int)$company['id'];
        $sub = Entitlements::subscription($cid);
        $eff = Entitlements::effectiveStatus($sub);
        if (!$sub || !self::isPaidStatus($eff)) {
            return ['action' => 'checkout'] + self::checkout($company, $user, $d + ['billing_period' => $sub['billing_period'] ?? 'monthly'], $ip, 'subscribe');
        }
        $current = Database::platform()->one("SELECT * FROM plans WHERE code=?", [$sub['plan_code']]);
        if ($planCode === $sub['plan_code']) {
            if ($sub['pending_plan_code']) {
                Database::platform()->q("UPDATE subscriptions SET pending_plan_code=NULL, updated_at=NOW() WHERE company_id=?", [$cid]);
                SubscriptionService::event($cid, 'downgrade_cancelled', $sub['plan_code'], $sub['pending_plan_code'], [], (int)$user['id']);
                Audit::log('billing.downgrade_cancelled', "company:$cid", ['pending' => $sub['pending_plan_code']], $cid);
                return ['action' => 'downgrade_cancelled', 'subscription' => Entitlements::summary($company)];
            }
            throw HttpError::validation(['plan_code' => 'Zaten bu paketi kullanıyorsunuz.']);
        }
        if ($current && self::rank($target) > self::rank($current)) {
            return ['action' => 'upgrade'] + self::checkout($company, $user, $d + ['billing_period' => $sub['billing_period']], $ip, 'upgrade');
        }
        SubscriptionService::scheduleDowngrade($cid, $planCode, (int)$user['id']);
        return ['action' => 'downgrade_scheduled', 'effective_at' => $sub['current_period_end'], 'subscription' => Entitlements::summary($company)];
    }

    public static function presentPayment(array $p): array
    {
        return [
            'id' => (int)$p['id'], 'plan_code' => $p['plan_code'], 'billing_period' => $p['billing_period'], 'purpose' => $p['purpose'] ?? 'subscribe',
            'amount' => Money::toDecimal((int)$p['amount']), 'discount' => Money::toDecimal((int)$p['discount']), 'vat' => Money::toDecimal((int)$p['vat']),
            'total' => Money::toDecimal((int)$p['total']), 'currency' => $p['currency'], 'coupon_code' => $p['coupon_code'], 'provider' => $p['provider'],
            'reference' => $p['provider_ref'], 'status' => $p['status'], 'is_test' => (bool)$p['is_test'], 'period_start' => $p['period_start'], 'period_end' => $p['period_end'],
            'paid_at' => $p['paid_at'], 'fail_reason' => $p['fail_reason'], 'created_at' => $p['created_at'],
        ];
    }

    public static function payments(int $companyId, int $limit = 100): array
    {
        return array_map([self::class, 'presentPayment'], Database::platform()->all("SELECT * FROM payments WHERE company_id=? ORDER BY id DESC LIMIT " . max(1, min(500, $limit)), [$companyId]));
    }

    public static function events(int $companyId, int $limit = 100): array
    {
        return array_map(fn($e) => ['id' => (int)$e['id'], 'type' => $e['type'], 'from_plan' => $e['from_plan'], 'to_plan' => $e['to_plan'], 'data' => json_decode((string)$e['data'], true), 'created_at' => $e['created_at']],
            Database::platform()->all("SELECT * FROM subscription_events WHERE company_id=? ORDER BY id DESC LIMIT " . max(1, min(500, $limit)), [$companyId]));
    }

    public static function overview(array $company): array
    {
        $providers = self::providers();
        return [
            'subscription' => Entitlements::summary($company),
            'plans' => Module::publicPlans(),
            'payments' => self::payments((int)$company['id']),
            'events' => self::events((int)$company['id'], 50),
            'providers' => $providers,
            'bank_info' => ManualProvider::bankInfo(),
            'paytr' => ['enabled' => in_array('paytr', $providers, true), 'test_mode' => in_array('paytr', $providers, true) ? PaytrProvider::testMode() : null],
            'vat_pct' => Money::bpToDecimal(self::VAT_BP),
            'auto_renew' => false,
            'notes' => ['Fiyatlar KDV hariçtir; ödemede %20 KDV eklenir.', 'Ödemeler dönemseldir; otomatik yenileme yoktur. Dönem bitmeden yenileme ödemesi yapabilirsiniz.'],
        ];
    }

    /** ENTERPRISE: ödeme yok, iletişim talebi (contact_requests kind=enterprise). */
    public static function enterpriseRequest(array $company, array $user, array $d, string $ip): array
    {
        $msg = trim((string)($d['message'] ?? ''));
        if (mb_strlen($msg) < 10) throw HttpError::validation(['message' => 'İhtiyaçlarınızı kısaca yazın (en az 10 karakter).']);
        $id = Database::platform()->insert('contact_requests', [
            'name' => mb_substr((string)$user['name'], 0, 160), 'email' => $user['email'], 'phone' => isset($d['phone']) ? mb_substr(preg_replace('/[^\d+ ]/', '', (string)$d['phone']), 0, 30) : null,
            'company' => mb_substr((string)$company['name'], 0, 200), 'message' => mb_substr($msg, 0, 5000), 'kind' => 'enterprise', 'ip' => mb_substr($ip, 0, 64), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        Audit::log('billing.enterprise_request', "contact_request:$id", [], (int)$company['id']);
        return ['ok' => true, 'id' => $id, 'message' => 'Talebiniz alındı. Ekibimiz en kısa sürede sizinle iletişime geçecek.'];
    }

    /** Housekeeping: yarım kalmış kartlı ödemeleri (24 saat) iptal eder, kupon rezervasyonlarını geri alır. */
    public static function expireStalePayments(): int
    {
        $n = 0;
        foreach (Database::platform()->all("SELECT id FROM payments WHERE status='pending' AND provider IN ('paytr','iyzico') AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)") as $p)
            if (self::failPayment((int)$p['id'], 'Ödeme 24 saat içinde tamamlanmadı', 'cancelled')) $n++;
        return $n;
    }
}
