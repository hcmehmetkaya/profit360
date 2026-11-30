<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\Db\Database;
use Profit360\Core\Money;

/** Her genel bakış / rapor yanıtındaki veri kalitesi notları ve ortak etiketler. */
final class DataQuality
{
    public const MARKETPLACE_LABELS = ['trendyol' => 'Trendyol', 'hepsiburada' => 'Hepsiburada', 'amazon_tr' => 'Amazon Türkiye', 'n11' => 'n11', 'pazarama' => 'Pazarama',
        'ciceksepeti' => 'Çiçeksepeti', 'manual' => 'Manuel', 'ikas' => 'ikas', 'ideasoft' => 'IdeaSoft', 'ticimax' => 'Ticimax', 'woocommerce' => 'WooCommerce', 'shopify' => 'Shopify'];

    /** @param array|null $totals Metrics::totals($f) önceden hesaplandıysa */
    public static function build(Filters $f, ?array $totals = null): array
    {
        $t = $totals ?? Metrics::totals($f);
        $notes = [];
        if ($t['incomplete_orders'] > 0)
            $notes[] = $t['incomplete_orders'] . ' sipariş eksik veri (maliyet ya da ürün eşleşmesi yok) nedeniyle kâr ve maliyet toplamlarına dahil edilmedi; satış tutarlarında yer alır.';
        if ($t['estimated_orders'] > 0)
            $notes[] = $t['estimated_orders'] . ' siparişin giderleri kısmen kural tabanlı tahmindir (Tahmini); pazaryeri hareketleri geldikçe kesinleşir.';
        if ($f->productLevel())
            $notes[] = 'Kategori / marka / ürün filtresinde genel giderler ve dağıtılamayan reklam ürüne bağlanamadığı için faaliyet kârı hesaplanmaz.';
        elseif ($f->storeFiltered())
            $notes[] = 'Mağaza / pazaryeri filtresinde firma geneli giderler ve mağazaya bağlanmamış reklam harcamaları dahil edilmez.';
        return [
            'incomplete_orders' => $t['incomplete_orders'],
            'estimated_orders' => $t['estimated_orders'],
            'excluded_net_sales' => Money::toDecimal($t['net_sales'] - $t['complete_net_sales']),
            'note' => $notes ? implode(' ', $notes) : 'Seçilen dönemde eksik verili ya da tahmini sipariş yok.',
            'notes' => $notes,
        ];
    }

    public static function marketplaceLabel(?string $code): string
    {
        if ($code === null || $code === '') return 'Belirtilmemiş';
        return self::MARKETPLACE_LABELS[$code] ?? ucfirst($code);
    }

    /** id → [name, marketplace] (tek sorgu; silinmiş mağazalar dahil — geçmiş veriler için). */
    public static function stores(): array
    {
        $out = [];
        foreach (Database::tenant()->all("SELECT id, name, marketplace, deleted_at FROM stores") as $s) $out[(int)$s['id']] = $s;
        return $out;
    }
}
