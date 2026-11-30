<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/** Pazaryeri ürün kaydı (listing). */
final class NormalizedListing
{
    public function __construct(
        public ?string $externalId,
        public ?string $sku,
        public ?string $barcode,
        public ?string $title,
        public ?int $listPrice = null,           // KDV dahil, kuruş
        public ?int $commissionBp = null,
        public ?int $vatBp = null,
    ) {}
}
