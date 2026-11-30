<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing\Providers;

use Profit360\Core\Config;
use Profit360\Core\Mailer;
use Profit360\Core\Money;

/**
 * Havale / EFT. Ödeme "pending" olarak benzersiz referansla (P360-XXXXXX) açılır; müşteri açıklamaya referansı yazar.
 * Abonelik YALNIZ super admin ödemeyi banka hesabında görüp onayladığında aktive olur (POST /admin/payments/{id}/approve, denetim kaydıyla).
 */
final class ManualProvider implements PaymentProvider
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // karışabilecek 0/O, 1/I yok

    public function code(): string { return 'manual'; }
    public function available(): bool { return true; }

    public static function newReference(): string
    {
        $s = '';
        for ($i = 0; $i < 6; $i++) $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        return 'P360-' . $s;
    }

    public static function bankInfo(): string { return (string)Config::get('billing.bank_info', ''); }

    public function start(array $payment, array $ctx): array
    {
        $bank = self::bankInfo();
        if (!empty($ctx['email'])) {
            Mailer::queue((string)$ctx['email'], 'Havale / EFT ödeme bilgileri · ' . $payment['provider_ref'], 'Ödeme talimatı',
                '<p>Aboneliğinizi başlatmak için <b>' . Money::format((int)$payment['total']) . '</b> (KDV dahil) tutarını aşağıdaki hesaba gönderin.</p>'
                . '<p><b>Açıklama alanına mutlaka şu referansı yazın: ' . htmlspecialchars((string)$payment['provider_ref']) . '</b></p>'
                . '<p style="white-space:pre-line">' . htmlspecialchars($bank !== '' ? $bank : 'Banka bilgileri için destek ekibiyle iletişime geçin.') . '</p>'
                . '<p>Ödemeniz ekibimizce kontrol edilip onaylandığında aboneliğiniz aktive edilir ve size e-posta gönderilir.</p>');
        }
        return [
            'status' => 'pending', 'reference' => $payment['provider_ref'], 'bank_info' => $bank,
            'message' => 'Havale / EFT açıklamasına referans kodunu yazın. Ödemeniz onaylandığında aboneliğiniz aktive edilir.',
        ];
    }
}
