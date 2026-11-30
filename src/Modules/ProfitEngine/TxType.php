<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

/**
 * Normalize edilmiş finansal hareket türleri. Pazaryeri adaptörleri ham türleri bunlara eşler.
 * Tutar işareti satıcı açısındandır: + satıcıya alacak (credit), − satıcıdan kesinti (debit).
 */
final class TxType
{
    // --- Gelir tarafı: kâr hesabında KULLANILMAZ (gelir sipariş kalemlerinden gelir), yalnız mutabakat/doğrulama içindir.
    public const SALE = 'SALE';                       // satış hakedişi
    public const RETURN = 'RETURN';                   // iade nedeniyle satış iptali (negatif)
    public const DISCOUNT = 'DISCOUNT';               // satıcı indirimi mahsubu
    public const DISCOUNT_CANCEL = 'DISCOUNT_CANCEL';
    public const COUPON = 'COUPON';
    public const COUPON_CANCEL = 'COUPON_CANCEL';
    public const MARKETPLACE_SUBSIDY = 'MARKETPLACE_SUBSIDY'; // pazaryerinin karşıladığı indirim iadesi

    // --- Gider tarafı: kâr hesabına GERÇEK değer olarak girer.
    public const COMMISSION = 'COMMISSION';           // komisyon kesintisi (negatif) / iadesi (pozitif)
    public const SHIPPING = 'SHIPPING';               // gönderi kargo bedeli
    public const RETURN_SHIPPING = 'RETURN_SHIPPING'; // iade kargo bedeli
    public const SERVICE_FEE = 'SERVICE_FEE';         // platform / hizmet bedeli
    public const AD_SPEND = 'AD_SPEND';               // pazaryeri reklam kesintisi
    public const PENALTY = 'PENALTY';                 // ceza, gecikme bedeli
    public const OTHER_DEDUCTION = 'OTHER_DEDUCTION'; // sınıflandırılamayan kesinti (inceleme gerekir)
    public const OTHER_CREDIT = 'OTHER_CREDIT';       // sınıflandırılamayan alacak

    // --- Gider DEĞİL
    public const WITHHOLDING = 'WITHHOLDING';         // e-ticaret stopajı: gelir/kurumlar vergisinden mahsup edilebilir alacak
    public const PAYMENT = 'PAYMENT';                 // satıcıya yapılan ödeme (nakit hareketi)
    public const INFO = 'INFO';                       // bilgi amaçlı: kâra da hakedişe de girmez (ör. dönemsel komisyon faturası — komisyon satış başına zaten düşülür; virman)

    public const REVENUE_SIDE = [self::SALE, self::RETURN, self::DISCOUNT, self::DISCOUNT_CANCEL, self::COUPON, self::COUPON_CANCEL, self::MARKETPLACE_SUBSIDY];
    public const COST_SIDE = [self::COMMISSION, self::SHIPPING, self::RETURN_SHIPPING, self::SERVICE_FEE, self::AD_SPEND, self::PENALTY, self::OTHER_DEDUCTION, self::OTHER_CREDIT];
    public const ALL = [...self::REVENUE_SIDE, ...self::COST_SIDE, self::WITHHOLDING, self::PAYMENT, self::INFO];

    public const LABELS = [
        self::SALE => 'Satış', self::RETURN => 'İade', self::DISCOUNT => 'İndirim', self::DISCOUNT_CANCEL => 'İndirim iptali',
        self::COUPON => 'Kupon', self::COUPON_CANCEL => 'Kupon iptali', self::MARKETPLACE_SUBSIDY => 'Pazaryeri indirim katkısı',
        self::COMMISSION => 'Komisyon', self::SHIPPING => 'Kargo', self::RETURN_SHIPPING => 'İade kargosu', self::SERVICE_FEE => 'Hizmet bedeli',
        self::AD_SPEND => 'Reklam', self::PENALTY => 'Ceza / gecikme', self::OTHER_DEDUCTION => 'Diğer kesinti', self::OTHER_CREDIT => 'Diğer alacak',
        self::WITHHOLDING => 'Stopaj (mahsup edilebilir)', self::PAYMENT => 'Ödeme', self::INFO => 'Bilgi amaçlı (kâra dahil değil)',
    ];

    public static function valid(string $t): bool { return in_array($t, self::ALL, true); }
}
