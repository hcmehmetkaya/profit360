<?php
/**
 * Satış sitesindeki entegrasyon durumlarının TEK kaynağı.
 * Canlı mağaza doğrulaması tamamlanınca ilgili satırda 'status' => 'active' yapmanız yeterlidir;
 * ana sayfa, entegrasyonlar sayfası ve SSS bu diziden beslenir.
 *
 * status: active (Aktif) | beta (Beta) | available (Kullanılabilir — dosya içe aktarma vb.) | soon (Yakında)
 * Not: Üçüncü taraf logoları/markalı görseller KULLANILMAZ; yalnız metin adları gösterilir.
 */
return [
    ['key' => 'trendyol', 'name' => 'Trendyol', 'group' => 'marketplace', 'status' => 'beta',
        'note' => 'Bağlantı altyapısı hazır, canlı mağaza doğrulaması sürüyor.'],
    ['key' => 'hepsiburada', 'name' => 'Hepsiburada', 'group' => 'marketplace', 'status' => 'beta',
        'note' => 'Bağlantı altyapısı hazır, canlı mağaza doğrulaması sürüyor.'],
    ['key' => 'excel_csv', 'name' => 'Excel / CSV içe aktarma', 'group' => 'file', 'status' => 'available',
        'note' => 'Sipariş, ürün, maliyet ve gider verilerinizi şablon dosyalarla yükleyin; her satır doğrulanır, hatalı satırlar raporlanır.'],
    ['key' => 'amazon_tr', 'name' => 'Amazon Türkiye', 'group' => 'marketplace', 'status' => 'soon', 'note' => null],
    ['key' => 'amazon_global', 'name' => 'Amazon Global', 'group' => 'marketplace', 'status' => 'soon', 'note' => null],
    ['key' => 'n11', 'name' => 'n11', 'group' => 'marketplace', 'status' => 'soon', 'note' => null],
    ['key' => 'pazarama', 'name' => 'Pazarama', 'group' => 'marketplace', 'status' => 'soon', 'note' => null],
    ['key' => 'ciceksepeti', 'name' => 'ÇiçekSepeti', 'group' => 'marketplace', 'status' => 'soon', 'note' => null],
    ['key' => 'ikas', 'name' => 'ikas', 'group' => 'store', 'status' => 'soon', 'note' => null],
    ['key' => 'ideasoft', 'name' => 'IdeaSoft', 'group' => 'store', 'status' => 'soon', 'note' => null],
    ['key' => 'ticimax', 'name' => 'Ticimax', 'group' => 'store', 'status' => 'soon', 'note' => null],
    ['key' => 'woocommerce', 'name' => 'WooCommerce', 'group' => 'store', 'status' => 'soon', 'note' => null],
    ['key' => 'shopify', 'name' => 'Shopify', 'group' => 'store', 'status' => 'soon', 'note' => null],
];
