<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing\Providers;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Log;
use Profit360\Core\Money;
use Profit360\Modules\Billing\BillingService;

/**
 * PayTR iFrame API — dönemsel TEK SEFERLİK ödeme (otomatik yenileme YOK).
 * Token alanları ve hash sırası KOBIFIX360'ın üretimde kullandığı paytr.php / platform.php ile birebir aynıdır:
 *   paytr_token = base64( HMAC-SHA256( merchant_id + user_ip + merchant_oid + email + payment_amount + user_basket
 *                                       + no_installment + max_installment + currency + test_mode + merchant_salt, merchant_key ) )
 * Bildirim (callback) imzası:
 *   hash = base64( HMAC-SHA256( merchant_oid + merchant_salt + status + total_amount, merchant_key ) )   → hash_equals ile doğrulanır
 * merchant_oid yalnız harf/rakam: "P360" + firma + "X" + rastgele hex (PayTR özel karakter kabul etmez).
 * Yapılandırma: config billing.paytr = ['merchant_id' => .., 'key' => .., 'salt' => .., 'test_mode' => true|false, 'max_installment' => 0]
 *   test_mode VARSAYILAN olarak AÇIK kabul edilir; canlı tahsilat için açıkça false verilmelidir. Test ödemeleri aboneliği ASLA aktive etmez.
 */
final class PaytrProvider implements PaymentProvider
{
    /** Testler için HTTP taşıyıcısı: fn(string $url, array $post): string|false */
    public static $http = null;

    public function code(): string { return 'paytr'; }

    public static function cfg(): array { return (array)Config::get('billing.paytr', []); }

    public function available(): bool
    {
        $c = self::cfg();
        return ($c['enabled'] ?? true) !== false && (string)($c['merchant_id'] ?? '') !== '' && (string)($c['key'] ?? '') !== '' && (string)($c['salt'] ?? '') !== '';
    }

    public static function testMode(): bool { return (self::cfg()['test_mode'] ?? true) !== false; }

    public static function newOid(int $companyId): string { return 'P360' . $companyId . 'X' . strtoupper(bin2hex(random_bytes(5))); }

    /** Token hash'i (KOBIFIX360 paytr.php ile aynı sıra). */
    public static function tokenHash(string $mid, string $ip, string $oid, string $email, string $amount, string $basket, string $noInst, string $maxInst, string $currency, string $test, string $salt, string $key): string
    {
        return base64_encode(hash_hmac('sha256', $mid . $ip . $oid . $email . $amount . $basket . $noInst . $maxInst . $currency . $test . $salt, $key, true));
    }

    /** Bildirim imzası (KOBIFIX360 paytr_callback ile aynı). */
    public static function callbackHash(string $oid, string $status, string $totalAmount, string $salt, string $key): string
    {
        return base64_encode(hash_hmac('sha256', $oid . $salt . $status . $totalAmount, $key, true));
    }

    public function start(array $payment, array $ctx): array
    {
        if (!$this->available()) throw new HttpError(503, 'provider_unavailable', 'Kartla ödeme şu anda kullanılamıyor. Havale / EFT ile ödeme yapabilirsiniz.');
        $c = self::cfg();
        $mid = (string)$c['merchant_id']; $key = (string)$c['key']; $salt = (string)$c['salt'];
        $amount = (string)(int)$payment['total'];                                  // kuruş, KDV dahil
        $basket = base64_encode(json_encode([[mb_substr('KOBIFIX PROFIT360 · ' . ($ctx['plan_name'] ?? $payment['plan_code']) . ' (' . ($payment['billing_period'] === 'yearly' ? 'yıllık' : 'aylık') . ')', 0, 100),
            Money::toDecimal((int)$payment['total']), 1]], JSON_UNESCAPED_UNICODE));
        $noInst = '0'; $maxInst = (string)max(0, min(12, (int)($c['max_installment'] ?? 0)));
        $currency = 'TL'; $test = (int)$payment['is_test'] === 1 ? '1' : '0';
        $email = filter_var((string)($ctx['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string)$ctx['email'] : 'odeme@' . (parse_url((string)Config::get('app_url'), PHP_URL_HOST) ?: 'profit360.local');
        $ip = (string)($ctx['ip'] ?? '127.0.0.1');
        $oid = (string)$payment['provider_ref'];
        $back = rtrim((string)Config::get('app_url'), '/') . '/app/billing?payment=' . (int)$payment['id'];
        $post = [
            'merchant_id' => $mid, 'user_ip' => $ip, 'merchant_oid' => $oid, 'email' => $email, 'payment_amount' => $amount,
            'paytr_token' => self::tokenHash($mid, $ip, $oid, $email, $amount, $basket, $noInst, $maxInst, $currency, $test, $salt, $key),
            'user_basket' => $basket, 'debug_on' => $test, 'no_installment' => $noInst, 'max_installment' => $maxInst,
            'user_name' => mb_substr((string)($ctx['name'] ?? 'Müşteri'), 0, 60), 'user_address' => mb_substr((string)($ctx['address'] ?? '') ?: 'Türkiye', 0, 400),
            'user_phone' => preg_replace('/\D/', '', (string)($ctx['phone'] ?? '')) ?: '05000000000',
            'merchant_ok_url' => $back . '&sonuc=ok', 'merchant_fail_url' => $back . '&sonuc=hata',
            'timeout_limit' => '30', 'currency' => $currency, 'test_mode' => $test, 'lang' => 'tr',
        ];
        $url = rtrim((string)($c['base_url'] ?? 'https://www.paytr.com'), '/') . '/odeme/api/get-token';
        $raw = self::$http ? (self::$http)($url, $post) : self::httpPost($url, $post);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (($d['status'] ?? '') !== 'success' || empty($d['token'])) {
            Log::warning('paytr_token_failed', ['payment' => $payment['id'], 'reason' => is_array($d) ? ($d['reason'] ?? null) : 'no_response']);
            throw new HttpError(502, 'payment_provider_error', 'Ödeme sayfası şu anda açılamadı. Lütfen biraz sonra tekrar deneyin ya da havale / EFT ile ödeyin.');
        }
        return ['status' => 'pending', 'iframe_token' => (string)$d['token'], 'iframe_url' => 'https://www.paytr.com/odeme/guvenli/' . $d['token'], 'is_test' => $test === '1'];
    }

    private static function httpPost(string $url, array $post): string|false
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 12]);
        $raw = curl_exec($ch);
        curl_close($ch);
        return is_string($raw) ? $raw : false;
    }

    /**
     * PayTR bildirimi. İmza doğrulanmazsa istisna (HTTP 400). Aksi halde kayıt yapılır ve her durumda "OK" döner
     * (PayTR "OK" almadıkça bildirimi tekrarlar). İşlem kilit altında ve idempotenttir: aynı bildirim ikinci kez aboneliği uzatmaz.
     */
    public static function handleCallback(array $p): string
    {
        $c = self::cfg();
        $key = (string)($c['key'] ?? ''); $salt = (string)($c['salt'] ?? '');
        $oid = (string)($p['merchant_oid'] ?? ''); $status = (string)($p['status'] ?? ''); $total = (string)($p['total_amount'] ?? '');
        if ($key === '' || $salt === '') throw new HttpError(400, 'bad_hash', 'PAYTR notification failed: bad hash');
        if (!hash_equals(self::callbackHash($oid, $status, $total, $salt, $key), (string)($p['hash'] ?? ''))) {
            Log::warning('paytr_bad_hash', ['oid' => mb_substr($oid, 0, 64)]);
            throw new HttpError(400, 'bad_hash', 'PAYTR notification failed: bad hash');
        }
        $db = Database::platform();
        $pay = $db->one("SELECT id, status, company_id FROM payments WHERE provider='paytr' AND provider_ref=?", [$oid]);
        if (!$pay) { Log::warning('paytr_unknown_oid', ['oid' => mb_substr($oid, 0, 64)]); return 'OK'; }   // bilinmeyen: PayTR tekrar denemesin
        // kart verisi içermeyen alanlar saklanır
        $raw = array_intersect_key($p, array_flip(['merchant_oid', 'status', 'total_amount', 'payment_amount', 'payment_type', 'installment_count', 'currency', 'test_mode', 'failed_reason_code', 'failed_reason_msg']));
        $isTest = (string)($p['test_mode'] ?? '0') !== '0';
        if ($status !== 'success') {
            $reason = trim(($p['failed_reason_code'] ?? '') . ' ' . ($p['failed_reason_msg'] ?? '')) ?: 'Ödeme başarısız';
            BillingService::failPayment((int)$pay['id'], mb_substr($reason, 0, 300), 'failed', $raw);
            return 'OK';
        }
        BillingService::markPaid((int)$pay['id'], ['raw' => $raw, 'is_test' => $isTest, 'paid_amount' => is_numeric($total) ? (int)$total : null, 'actor' => null]);
        Audit::log('billing.paytr_callback', 'payment:' . $pay['id'], ['status' => $status, 'test' => $isTest], (int)$pay['company_id']);
        return 'OK';
    }
}
