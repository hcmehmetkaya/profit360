<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Core\Config;
use Profit360\Core\Tenant;
use Profit360\Modules\ProfitEngine\TxType as T;

/**
 * TEK DÜZENLENEBİLİR EŞLEME KAYNAĞI: ham finans türü (+ açıklama kalıpları) → ProfitEngine\TxType ve
 * anlamı gerçek veriyle doğrulanması gereken alanların ayarları. Ayrıntı ve doğrulama listesi: docs/MARKETPLACE_MAPPING.md.
 *
 * Ezme sırası (sonraki kazanır): bu sınıftaki varsayılanlar → config `marketplace.mapping.<pazaryeri>` → firma ayarı
 * (tenant_settings `marketplace_mapping` = {"trendyol": {...}}). Böylece gerçek satıcı verisiyle doğrulama sonrası kod değişmeden düzeltilebilir.
 *
 * Tür kaydı: ['type' => TxType|null, 'review' => bool, 'invert' => bool, 'patterns' => bool]
 *   type null    → sınıflandırılamadı: tutar işaretine göre OTHER_DEDUCTION / OTHER_CREDIT + needs_review=1
 *   invert       → tutar işareti ters çevrilir (ödeme emri: ekstrede borç, satıcı için + nakit girişi)
 *   patterns     → açıklama kalıplarıyla alt sınıflandırma (Trendyol DeductionInvoices)
 * Kalıp: [normalize edilmiş metin regex'i, TxType, review]. Metin küçük harfe ve aksansız biçime çevrilir (ç→c, ğ→g, ı→i, ö→o, ş→s, ü→u).
 */
final class MarketplaceMapping
{
    public const DEFAULTS = [
        'trendyol' => [
            'finance_types' => [
                // cari hesap ekstresi — settlements
                'Sale' => ['type' => T::SALE], 'Return' => ['type' => T::RETURN],
                'Discount' => ['type' => T::DISCOUNT], 'DiscountCancel' => ['type' => T::DISCOUNT_CANCEL],
                'Coupon' => ['type' => T::COUPON], 'CouponCancel' => ['type' => T::COUPON_CANCEL],
                'ProvisionPositive' => ['type' => null], 'ProvisionNegative' => ['type' => null],
                // otherfinancials
                'PaymentOrder' => ['type' => T::PAYMENT, 'invert' => true],
                'Stoppage' => ['type' => T::WITHHOLDING],
                'DeductionInvoices' => ['type' => null, 'patterns' => true],
                'CashAdvance' => ['type' => null], 'WireTransfer' => ['type' => null], 'IncomingTransfer' => ['type' => null],
                'ReturnInvoice' => ['type' => null], 'CommissionAgreementInvoice' => ['type' => null], 'FinancialItem' => ['type' => null],
            ],
            // Trendyol kesinti faturalarının (DeductionInvoices vb.) yanıttaki Türkçe tür ETİKETİ → tür. Açıklama kalıplarından ÖNCE uygulanır.
            // ✅ HİKWO gerçek verisiyle görülen etiketler (2026-12-01). Etiket normalize edilir (küçük harf, aksansız).
            'label_types' => [
                // Kargo faturasının TOPLAMI bilgi amaçlıdır: kargo maliyeti ve nakit etkisi sipariş bazındaki fatura KALEMLERİNDEN gelir
                // (CargoInvoiceService). Toplam da sayılırsa kargo iki kez düşülürdü.
                'kargo fatura' => [T::INFO, false], 'kargo faturasi' => [T::INFO, false],
                'platform hizmet bedeli' => [T::SERVICE_FEE, false], 'az-platform hizmet bedeli' => [T::SERVICE_FEE, false],
                'az-uluslararasi hizmet bedeli' => [T::SERVICE_FEE, false], 'uluslararasi hizmet bedeli' => [T::SERVICE_FEE, false],
                'komisyon faturasi' => [T::INFO, false],          // dönemsel komisyon e-faturası: komisyon her SALE hareketinde zaten düşülür
                'virman odemesi' => [T::INFO, false],             // hesaplar arası transfer (ör. kargo virmanı)
                'termin gecikme bedeli' => [T::PENALTY, false], 'eksik urun faturasi' => [T::PENALTY, false],
                'yanlis urun faturasi' => [T::PENALTY, false], 'kusurlu urun faturasi' => [T::PENALTY, false], 'tedarik edememe' => [T::PENALTY, false],
                'erken odeme kesinti faturasi' => [T::OTHER_DEDUCTION, false],   // erken ödeme (finansman) kesintisi: gerçek gider
                'tedarikci faturasi' => [T::OTHER_CREDIT, true],                // kurumsal faturalı siparişlerde Trendyol katkısı — doğrulanmalı
                'tahsilat fisi' => [T::OTHER_CREDIT, true],                     // anlamı doğrulanmalı → inceleme (kâra girmez)
            ],
            'patterns' => [
                ['/(iade|donus).{0,40}kargo|kargo.{0,40}(iade|donus)/', T::RETURN_SHIPPING, false],
                ['/kargo|gonderi|tasima|desi/', T::SHIPPING, false],
                ['/reklam|sponsorlu|influencer|ads\b/', T::AD_SPEND, false],
                ['/platform hizmet|hizmet bedeli|islem bedeli|servis bedeli/', T::SERVICE_FEE, false],
                ['/ceza|gecikme|termin|tedarik edeme/', T::PENALTY, false],
                // komisyon faturası satış hakedişindeki commissionAmount ile mükerrer olabilir → incelemeye düşer
                ['/komisyon/', T::COMMISSION, true],
            ],
            // Sale/Return/... satırındaki commissionAmount'tan türetilen COMMISSION hareketinin işareti (−1 kesinti, +1 iade)
            'commission_sign' => ['Sale' => -1, 'Return' => 1, 'Discount' => 1, 'DiscountCancel' => -1, 'Coupon' => 1, 'CouponCancel' => -1],
            'commission_vat_included' => true,       // commissionAmount KDV dahil mi
            'deduction_vat_included' => true,        // DeductionInvoices tutarları KDV dahil mi
            'fee_vat_bp' => 2000,
            'line_amount_is_unit' => true,
            'line_discount_is_unit' => true,         // ✅ doğrulandı (HİKWO, Trendyol panel karşılaştırması): satır indirimi birim başınadır           // ✅ doğrulandı (HİKWO): satırdaki amount / lineGrossAmount birim tutardır (price yoksa kullanılır)
            'aggregate_discount_funded_by' => 'seller', // satırda yalnız toplam "discount" varsa: seller | marketplace
            'vat_rate_fields' => [],                 // satırda KDV oranı (yüzde) taşıyan alan adları, ör. ["vatBaseAmount"] — doğrulanınca açılır
            'unpacked_as_cancelled' => true,         // UnPacked (bölünen) paket: yeni paketler geldiği için eski paket gelir üretmez
            'order_lookback_days' => 29, 'order_window_days' => 14, 'order_rescan_days' => 14,
            'finance_window_days' => 15, 'finance_rescan_days' => 7, 'finance_deep_rescan_days' => 45,
            'min_interval_ms' => 250,
        ],
        'hepsiburada' => [
            'finance_types' => [],                  // birebir ham tür eşlemesi (doğrulandıkça doldurulur); boşsa kalıplar kullanılır
            'patterns' => [
                ['/stopaj|withholding/', T::WITHHOLDING, false],
                ['/(iade|return).{0,40}(kargo|cargo|shipping)|(kargo|cargo|shipping).{0,40}(iade|return)/', T::RETURN_SHIPPING, false],
                ['/komisyon|commission/', T::COMMISSION, false],
                ['/kargo|cargo|shipping|lojistik|logistic/', T::SHIPPING, false],
                ['/hizmet|service|islem bedeli/', T::SERVICE_FEE, false],
                ['/reklam|advert|sponsor/', T::AD_SPEND, false],
                ['/ceza|penalty|gecikme/', T::PENALTY, false],
                ['/odeme|payment|payout/', T::PAYMENT, true],
                ['/iade|return|refund/', T::RETURN, false],
                ['/indirim|discount|kampanya|campaign|kupon|coupon/', T::DISCOUNT, true],
                ['/satis|sale|siparis|order/', T::SALE, false],
            ],
            'amount_field' => 'amount',              // amount | netAmount
            'fee_vat_included' => true,
            'fee_vat_bp' => 2000,
            'price_gap_funded_by' => 'seller',       // birim fiyat × adet − satır toplamı farkı kimin indirimi: seller | marketplace
            'vat_rate_fields' => [],
            'infer_returns_from_finance' => true,    // iade hareketindeki quantity ile kalem returned_qty güncellenir
            'order_lookback_days' => 29, 'order_window_days' => 31, 'order_rescan_days' => 7,
            'finance_window_days' => 15, 'finance_rescan_days' => 14, 'finance_deep_rescan_days' => 60,
            'open_offset_max' => 5000, 'packages_offset_max' => 2000, 'finance_max_pages' => 50,
            'min_interval_ms' => 300,
        ],
    ];

    /** Birleştirilmiş eşleme (varsayılan → config → firma ayarı). */
    public static function for(string $marketplace): array
    {
        $m = self::DEFAULTS[$marketplace] ?? [];
        $cfg = (array)Config::get("marketplace.mapping.$marketplace", []);
        $tenant = [];
        if (Tenant::current()) {
            try { $all = (array)Tenant::setting('marketplace_mapping', []); $tenant = (array)($all[$marketplace] ?? []); }
            catch (\Throwable) { $tenant = []; }
        }
        foreach ([$cfg, $tenant] as $over) foreach ($over as $k => $v) $m[$k] = is_array($v) && isset($m[$k]) && is_array($m[$k]) && !array_is_list($v) ? array_replace($m[$k], $v) : $v;
        return $m;
    }

    /**
     * Ham tür (+ açıklama) → [TxType, needs_review, invert].
     * $sign: ham tutarın satıcı açısından işareti (bilinmeyen türde OTHER_DEDUCTION/OTHER_CREDIT seçimi için).
     */
    public static function classify(array $map, string $rawType, string $text, int $sign, ?string $label = null): array
    {
        $entry = $map['finance_types'][$rawType] ?? null;
        if ($entry === null) {
            foreach ($map['finance_types'] ?? [] as $k => $e) if (strcasecmp((string)$k, $rawType) === 0) { $entry = $e; break; }
        }
        $usePatterns = $entry === null ? !empty($map['patterns']) && empty($map['finance_types_exclusive']) : !empty($entry['patterns']);
        if ($entry !== null && !empty($entry['type'])) return [$entry['type'], (bool)($entry['review'] ?? false), (bool)($entry['invert'] ?? false)];
        // yanıttaki tür etiketi (ör. "Platform Hizmet Bedeli") açıklama kalıplarından daha güvenilirdir
        if ($label !== null && ($lt = $map['label_types'][trim(preg_replace('/\s+/', ' ', self::norm($label)))] ?? null)) return [$lt[0], (bool)$lt[1], false];
        if ($usePatterns) {
            $norm = self::norm($text);
            foreach ($map['patterns'] ?? [] as [$re, $type, $review]) if (preg_match($re, $norm)) return [$type, (bool)$review, $type === T::PAYMENT && $sign < 0];
        }
        return [$sign < 0 ? T::OTHER_DEDUCTION : T::OTHER_CREDIT, true, false];
    }

    /**
     * Trendyol'un yanıtta döndürdüğü Türkçe işlem etiketi → sorguda kullanılan kanonik İngilizce tür.
     * Doğrulanan etiketler (HİKWO gerçek verisi, 2026-12-01): Satış, İndirim, Kupon. Diğerleri aynı adlandırmayla eklendi;
     * eşleşmeyen etiket null döner ve kayıt "inceleme gerekli" olarak işaretlenir (kârı ARTIRMAZ).
     */
    public const TRENDYOL_TR_LABELS = [
        'satis' => 'Sale', 'iade' => 'Return', 'indirim' => 'Discount', 'indirim iptal' => 'DiscountCancel', 'indirim iptali' => 'DiscountCancel',
        'kupon' => 'Coupon', 'kupon iptal' => 'CouponCancel', 'kupon iptali' => 'CouponCancel',
        'odeme' => 'PaymentOrder', 'odeme emri' => 'PaymentOrder', 'stopaj' => 'Stoppage', 'e-ticaret stopaji' => 'Stoppage', 'e ticaret stopaji' => 'Stoppage',
        'kesinti faturasi' => 'DeductionInvoices',
    ];

    public static function canonicalTrendyolType(string $label): ?string
    {
        $n = trim(preg_replace('/\s+/', ' ', self::norm($label)));
        return self::TRENDYOL_TR_LABELS[$n] ?? null;
    }

    /** Türkçe duyarlı küçük harf + aksansız. */
    public static function norm(string $s): string
    {
        $s = strtr($s, ['İ' => 'i', 'I' => 'ı']);
        $s = mb_strtolower($s, 'UTF-8');
        return strtr($s, ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
    }
}
