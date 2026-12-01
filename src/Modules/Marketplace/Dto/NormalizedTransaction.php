<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/** Finans hareketi. Tutar satıcı açısından işaretli (+ alacak, − kesinti); PAYMENT için + = satıcıya ödenen. */
final class NormalizedTransaction
{
    public function __construct(
        public string $source,                   // trendyol.settlement | trendyol.otherfinancial | hepsiburada.transaction | import
        public string $externalId,               // (store, source, external_id, type) benzersiz
        public string $type,                     // ProfitEngine\TxType
        public ?string $rawType,
        public int $amount,
        public string $txDate,                   // Y-m-d H:i:s
        public bool $vatIncluded = true,
        public int $vatBp = 2000,
        public ?string $orderNumber = null,
        public ?string $packageKey = null,       // eşleşme için paket anahtarı (biliniyorsa)
        public ?string $barcode = null,
        public ?string $description = null,
        public ?string $dueDate = null,          // Y-m-d
        public ?string $paymentDate = null,      // Y-m-d
        public ?string $paymentRef = null,
        public bool $isPaid = false,
        public bool $needsReview = false,
        public array $raw = [],
        public string $rawSource = '',
        public ?string $rawId = null,            // raw_records.external_id (bir ham kayıttan birden çok hareket doğabilir)
        /** İade hareketi kalem adedi bildiriyorsa (Hepsiburada quantity): kalemin returned_qty'si için */
        public ?int $returnQty = null,
        public ?string $sku = null,
        public ?int $cargoDesi = null,            // kargo faturası kaleminin desisi
    ) {}
}
