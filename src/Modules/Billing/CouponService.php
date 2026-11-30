<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;

/**
 * Kuponlar: yüzde (baz puan) ya da sabit tutar (kuruş) indirim; paket kısıtı, son kullanma, en fazla kullanım, yalnız ilk ödeme.
 * Kullanım sayacı ödeme oluşturulurken ATOMİK olarak artırılır (UPDATE ... WHERE redeemed < max_redemptions) ve
 * ödeme başarısız / reddedilir / iptal olursa geri alınır. Böylece eşzamanlı isteklerde limit aşılamaz.
 */
final class CouponService
{
    public static function normalize(string $code): string { return strtoupper(trim($code)); }

    /** Kuponu doğrular (rezerve etmez). Geçersizse 422. */
    public static function validate(string $code, string $planCode, ?int $companyId): array
    {
        $code = self::normalize($code);
        $err = fn(string $m) => HttpError::validation(['coupon_code' => $m], $m);
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) throw $err('Kupon kodu geçersiz.');
        $c = Database::platform()->one("SELECT * FROM coupons WHERE code=?", [$code]);
        if (!$c || !(int)$c['active']) throw $err('Kupon kodu bulunamadı ya da artık geçerli değil.');
        if ($c['valid_until'] !== null && $c['valid_until'] < date('Y-m-d H:i:s')) throw $err('Kuponun son kullanma tarihi geçmiş.');
        if ($c['max_redemptions'] !== null && (int)$c['redeemed'] >= (int)$c['max_redemptions']) throw $err('Kupon kullanım limiti dolmuş.');
        $plans = json_decode((string)$c['plan_codes'], true);
        if (is_array($plans) && $plans && !in_array($planCode, $plans, true)) throw $err('Bu kupon seçtiğiniz pakette geçerli değil.');
        if ($companyId) {
            $db = Database::platform();
            if ($db->val("SELECT 1 FROM coupon_redemptions WHERE coupon_code=? AND company_id=?", [$code, $companyId])) throw $err('Bu kuponu daha önce kullandınız.');
            if ((int)$c['first_payment_only'] && $db->val("SELECT 1 FROM payments WHERE company_id=? AND status='paid' AND is_test=0", [$companyId]))
                throw $err('Bu kupon yalnız ilk ödemede geçerlidir.');
        }
        return $c;
    }

    /** İndirim tutarı (kuruş, KDV hariç). Sabit tutar indirim tutarı aşamaz. */
    public static function discount(array $coupon, int $amount): int
    {
        $d = $coupon['kind'] === 'percent' ? Money::pct($amount, min(10000, max(0, (int)$coupon['value']))) : max(0, (int)$coupon['value']);
        return min($amount, $d);
    }

    /** Ödeme için kuponu rezerve eder: sayaç atomik artar. Ödemeyle aynı işlem içinde çağrılmalı. */
    public static function reserve(Db $db, string $code, int $companyId, int $paymentId): void
    {
        $n = $db->q("UPDATE coupons SET redeemed = redeemed + 1 WHERE code=? AND active=1 AND (max_redemptions IS NULL OR redeemed < max_redemptions)
                     AND (valid_until IS NULL OR valid_until >= NOW())", [$code])->rowCount();
        if ($n !== 1) throw HttpError::validation(['coupon_code' => 'Kupon kullanım limiti dolmuş.'], 'Kupon kullanım limiti dolmuş.');
        try {
            $db->insert('coupon_redemptions', ['coupon_code' => $code, 'company_id' => $companyId, 'payment_id' => $paymentId, 'status' => 'reserved', 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') throw HttpError::validation(['coupon_code' => 'Bu kuponu daha önce kullandınız.'], 'Bu kuponu daha önce kullandınız.');
            throw $e;
        }
    }

    /** Ödeme başarısız / iptal: rezervasyon kaldırılır, sayaç geri alınır. Tekrar çağrılması zararsızdır. */
    public static function release(Db $db, int $paymentId): void
    {
        $r = $db->one("SELECT * FROM coupon_redemptions WHERE payment_id=? AND status='reserved'", [$paymentId]);
        if (!$r) return;
        if ($db->q("DELETE FROM coupon_redemptions WHERE id=? AND status='reserved'", [$r['id']])->rowCount() === 1)
            $db->q("UPDATE coupons SET redeemed = GREATEST(0, redeemed - 1) WHERE code=?", [$r['coupon_code']]);
    }

    public static function markRedeemed(Db $db, int $paymentId): void
    {
        $db->q("UPDATE coupon_redemptions SET status='redeemed' WHERE payment_id=?", [$paymentId]);
    }

    public static function present(array $c): array
    {
        return [
            'code' => $c['code'], 'kind' => $c['kind'],
            'value' => $c['kind'] === 'percent' ? Money::bpToDecimal((int)$c['value']) : Money::toDecimal((int)$c['value']),
            'plan_codes' => json_decode((string)$c['plan_codes'], true), 'max_redemptions' => $c['max_redemptions'] === null ? null : (int)$c['max_redemptions'],
            'redeemed' => (int)$c['redeemed'], 'valid_until' => $c['valid_until'], 'first_payment_only' => (bool)$c['first_payment_only'], 'active' => (bool)$c['active'],
            'created_at' => $c['created_at'],
        ];
    }
}
