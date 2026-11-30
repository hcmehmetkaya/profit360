<?php
// Kayıtlı Trendyol siparişlerini, saklanan HAM veriden güncel eşleme kurallarıyla yeniden işler (API çağrısı yapmaz).
// Eşleme kuralı düzeltildiğinde (ör. 0.5.6: birim fiyat / birim indirim) eski siparişleri düzeltmek için.
//   php bin/reprocess-orders.php <firma-kodu>
// Sonra: bağlanmamış finans hareketleri eşleştirilir, kâr yeniden hesaba kuyruğa alınır, ürün satış fiyatları en güncel siparişten güncellenir.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\Http\CurlHttpClient;
use Profit360\Modules\Marketplace\IngestService;
use Profit360\Modules\Marketplace\MarketplaceMapping;

$slug = $argv[1] ?? '';
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
foreach ($db->all("SELECT * FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL") as $store) {
    $sid = (int)$store['id'];
    $adapter = new TrendyolAdapter(['seller_id' => '0', 'api_key' => '', 'api_secret' => ''], new CurlHttpClient(), MarketplaceMapping::for('trendyol'));   // yalnız eşleme; ağa çıkmaz
    $before = (int)$db->val("SELECT COUNT(*) FROM fin_transactions WHERE store_id=? AND order_id IS NOT NULL", [$sid]);
    // her paketin EN SON ham kaydı, sipariş tarihine göre eskiden yeniye (ürün satış fiyatı en güncel siparişle kalsın)
    $rows = $db->all("SELECT r.payload FROM raw_records r
        JOIN (SELECT external_id, MAX(id) id FROM raw_records WHERE store_id=? AND source='trendyol.order' GROUP BY external_id) last ON last.id=r.id
        LEFT JOIN orders o ON o.store_id=r.store_id AND o.external_key=r.external_id
        ORDER BY o.order_date, r.id", [$sid]);
    $n = 0; $warn = 0;
    foreach (array_chunk($rows, 200) as $chunk) {
        $ing = new IngestService($store, 'api', $db); $ing->force = true;
        $orders = [];
        foreach ($chunk as $r) {
            $w = [];
            $o = $adapter->mapPackage((array)json_decode((string)$r['payload'], true), $w);
            $warn += count($w);
            if ($o) $orders[] = $o;
        }
        $ing->ingestOrders($orders); $ing->finish();
        $n += count($orders);
        echo "\r  mağaza #$sid: $n / " . count($rows) . " sipariş yeniden işlendi";
    }
    $relink = (new IngestService($store, 'api', $db))->relinkUnmatched();
    $after = (int)$db->val("SELECT COUNT(*) FROM fin_transactions WHERE store_id=? AND order_id IS NOT NULL", [$sid]);
    $unmatched = $db->one("SELECT COUNT(*) n, SUM(f.order_number IS NULL OR f.order_number='') no_number,
        SUM(f.order_number<>'' AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.store_id=f.store_id AND o.order_number=f.order_number)) order_not_imported
        FROM fin_transactions f WHERE f.store_id=? AND f.order_id IS NULL", [$sid]);
    echo "\n  ✓ siparişe bağlı finans hareketi: $before → $after (bu çalıştırmada eşleşen: {$relink['linked']})\n";
    echo "    bağlanamayan: {$unmatched['n']} — sipariş numarası yok: " . (int)$unmatched["no_number"] . " (ör. ödeme, stopaj, fatura), siparişi sistemde olmayan: " . (int)$unmatched["order_not_imported"] . "\n";
    if ($warn) echo "    eşleme uyarısı: $warn\n";
    Audit::log('orders.reprocessed', "store:$sid", ['orders' => $n, 'linked_before' => $before, 'linked_after' => $after], (int)$c['id']);
}
echo "Kâr yeniden hesabı kuyrukta; worker birkaç dakika içinde işler.\n";
