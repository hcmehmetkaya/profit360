<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/**
 * Bir PROFIT360 siparişi = bir pazaryeri PAKETİ (Trendyol shipmentPackageId, Hepsiburada packageNumber;
 * Hepsiburada'da henüz paketlenmemiş kalemler "O"+orderNumber anahtarıyla). KVKK: müşteri adı/adresi/telefonu TAŞINMAZ.
 */
final class NormalizedOrder
{
    public const STATUSES = ['CREATED', 'PROCESSING', 'SHIPPED', 'DELIVERED', 'UNDELIVERED', 'CANCELLED', 'RETURNED', 'PARTIALLY_RETURNED'];

    /** @param NormalizedLine[] $lines */
    public function __construct(
        public string $externalKey,
        public string $orderNumber,
        public string $orderDate,                 // Y-m-d H:i:s (Europe/Istanbul)
        public string $status,                    // STATUSES
        public ?string $rawStatus = null,
        public array $lines = [],
        public string $currency = 'TRY',
        public int $packageCount = 1,
        public ?string $customerCity = null,
        public ?string $cargoProvider = null,
        public ?string $deliveredAt = null,
        public array $raw = [],                   // ham yük (değiştirilmeden raw_records'a)
        public string $rawSource = '',            // trendyol.order | hepsiburada.order | import.orders
        /** Bu kayıt geldiğinde yerini alacağı geçici anahtarlar (Hepsiburada "O"+sipariş no) */
        public array $supersedes = [],
        /** false: durum zayıf kaynaktan (ör. HB paket listesi) — mevcut daha ileri durum korunur */
        public bool $statusAuthoritative = true,
        /** Geçici kayıt (HB paketlenmemiş "O" siparişi): kalemleri başka pakette zaten varsa o kalemler alınmaz */
        public bool $provisional = false,
        public ?int $cargoDesi = null,            // kargo desisi (Trendyol cargoDeci) — öğrenilmiş kargo tahmini için
    ) {}
}
