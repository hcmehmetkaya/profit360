<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/** Sipariş kalemi. Tutarlar kuruş (int). İndirimler SATIR TOPLAMI, KDV dahil. */
final class NormalizedLine
{
    public function __construct(
        public string $externalLineId,
        public ?string $sku,
        public ?string $barcode,
        public ?string $name,
        public int $qty,
        public int $unitPrice,                  // KDV dahil birim liste fiyatı (kuruş)
        public int $sellerDiscount = 0,         // satıcının karşıladığı (kupon dahil), satır toplamı
        public int $marketplaceDiscount = 0,    // pazaryerinin karşıladığı, satır toplamı
        public ?int $vatBp = null,              // null → eşleşen ürünün KDV'si, o da yoksa 2000
        public ?int $commissionBp = null,
        public int $cancelledQty = 0,
        public int $returnedQty = 0,
        public ?string $rawStatus = null,
    ) {}
}
