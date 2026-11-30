<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/** Bir adaptör çağrısının çıktısı. nextCursor null → bu pencere bitti. */
final class FetchResult
{
    /** @var NormalizedOrder[] */ public array $orders = [];
    /** @var NormalizedTransaction[] */ public array $transactions = [];
    /** @var NormalizedListing[] */ public array $listings = [];
    /** @var StatusUpdate[] */ public array $statusUpdates = [];
    public ?array $nextCursor = null;
    public int $apiCalls = 0;
    /** İşlenemeyen ama senkronizasyonu durdurmayan uyarılar (kimlik bilgisi içermez) */
    public array $warnings = [];
    /** Mağaza düzeyinde kalıcı adaptör durumu (ör. Trendyol sipariş servisi sürümü) */
    public array $state = [];
}
