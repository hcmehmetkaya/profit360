<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing\Providers;

/**
 * Ödeme sağlayıcısı sözleşmesi. Sağlayıcı ödemeyi BAŞLATIR; aboneliği asla doğrudan aktive etmez.
 * Aktivasyon tek kapıdan yapılır: BillingService::markPaid → SubscriptionService::activateFromPayment
 * (doğrulanmış sağlayıcı bildirimi ya da super admin onayı ile, test ödemeleri hariç).
 */
interface PaymentProvider
{
    public function code(): string;

    /** Kimlik bilgileri / bayraklar tamam mı (değilse checkout'ta sunulmaz). */
    public function available(): bool;

    /** Para birimi ve tutarlar payments satırındadır. Dönen dizi checkout yanıtına eklenir. */
    public function start(array $payment, array $ctx): array;
}
