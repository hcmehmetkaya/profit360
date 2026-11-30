<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/**
 * Tam sipariş yükü olmadan gelen durum değişikliği (Hepsiburada kargoda / teslim / teslim edilemedi listeleri, iptal kalemleri).
 *  - externalKey verilirse paket durumu güncellenir.
 *  - cancelLine: orderNumber (+ lineId; boşsa siparişin tüm kalemleri) iptal edilir.
 */
final class StatusUpdate
{
    public function __construct(
        public ?string $externalKey,
        public ?string $status,
        public ?string $rawStatus = null,
        public ?string $at = null,
        public ?string $orderNumber = null,
        public ?string $lineId = null,
        public bool $cancelLine = false,
    ) {}
}
