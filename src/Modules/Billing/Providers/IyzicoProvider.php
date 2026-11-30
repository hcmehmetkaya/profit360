<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing\Providers;

use Profit360\Core\Config;
use Profit360\Core\FeatureFlags;
use Profit360\Core\Http\HttpError;

/**
 * iyzico abonelik (tekrarlayan ödeme) sağlayıcısı — İSKELET. ETKİN DEĞİL.
 *
 * ARCHITECTURE.md P-009: "Tekrarlayan ödeme kabiliyeti doğrulanmış sağlayıcı" şartı. Bu sınıf:
 *   - `billing_iyzico` özellik bayrağı kapalıyken (varsayılan) hiçbir yerde sunulmaz,
 *   - bayrak açılsa bile VERIFIED=false olduğu sürece available() false döner ve start() 503 verir.
 * Etkinleştirmeden önce yapılması gerekenler (docs/API.md → Abonelik):
 *   1. iyzico üye işyeri + Abonelik ürünü sözleşmesi, sandbox ve canlı API anahtarları (config billing.iyzico: api_key, secret_key, base_url)
 *   2. Abonelik planlarının iyzico tarafında (pricingPlanReferenceCode) oluşturulması ve plans tablosuyla eşlenmesi
 *   3. Checkout form başlatma + webhook imza doğrulaması + "subscription.order.success/failure" olaylarının işlenmesi
 *   4. Sandbox'ta yenileme, başarısız tahsilat, iptal senaryolarının uçtan uca doğrulanması; ardından VERIFIED=true
 * Kart verisi hiçbir zaman PROFIT360 sunucusuna gelmez (iyzico checkout form).
 */
final class IyzicoProvider implements PaymentProvider
{
    /** Tekrarlayan ödeme akışı doğrulanana kadar false KALMALIDIR. */
    public const VERIFIED = false;

    public function code(): string { return 'iyzico'; }

    public function available(): bool
    {
        $c = (array)Config::get('billing.iyzico', []);
        return self::VERIFIED && FeatureFlags::enabled('billing_iyzico') && (string)($c['api_key'] ?? '') !== '' && (string)($c['secret_key'] ?? '') !== '';
    }

    public function start(array $payment, array $ctx): array
    {
        throw new HttpError(503, 'provider_unavailable', 'iyzico ile abonelik ödemesi henüz etkin değil. Havale / EFT ya da kartla tek seferlik ödeme yapabilirsiniz.');
    }
}
