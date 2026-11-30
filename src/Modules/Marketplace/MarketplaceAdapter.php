<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Modules\Marketplace\Dto\FetchResult;
use Profit360\Modules\Marketplace\Dto\Window;

/**
 * Ortak pazaryeri adaptörü sözleşmesi. Adaptör yalnız pazaryeri API'sini çağırır ve NORMALİZE DTO üretir;
 * veritabanına yazmaz (yazma IngestService'tedir). İmleç (cursor) adaptöre özeldir ve stores.sync_cursor'da saklanır;
 * her çağrı tek bir sayfa / adım işler → senkronizasyon zaman kutulu ve kaldığı yerden devam edebilir.
 * Hatalar: MarketplaceError (kind: auth | rate_limit | network | http | config) — mesajlar Türkçe ve kimlik bilgisi içermez.
 */
interface MarketplaceAdapter
{
    public function code(): string;

    /**
     * @return array{orders:bool, finance:bool, products:bool, order_lookback_days:int, order_window_days:int, finance_window_days:int,
     *               order_rescan_days:int, finance_rescan_days:int, finance_deep_rescan_days:int}
     */
    public function capabilities(): array;

    /** @return array{ok:bool, message:string, seller_id?:?string} — kimlik hatası ok=false döner, ağ hatası MarketplaceError fırlatır */
    public function testConnection(): array;

    public function fetchOrders(Window $window, ?array $cursor): FetchResult;

    public function fetchFinance(Window $window, ?array $cursor): FetchResult;

    /** Desteklenmiyorsa boş sonuç döner (capabilities.products=false). */
    public function fetchProducts(?array $cursor): FetchResult;
}
