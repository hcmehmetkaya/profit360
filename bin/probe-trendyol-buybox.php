<?php
// SALT-OKUNUR: Trendyol Ürün Buybox Kontrol Servisi'nin bu hesapta çalıştığını doğrular (3 barkod). Hiçbir şey YAZMAZ, API anahtarı yazdırılmaz.
//   php bin/probe-trendyol-buybox.php <firma-kodu>
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Db\Database;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Buybox\BuyboxService;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceRegistry;

$slug = $argv[1] ?? '';
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
$st = $db->one("SELECT * FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL ORDER BY id LIMIT 1") ?? exit("Trendyol mağazası yok.\n");
$codes = array_slice(array_keys(BuyboxService::barcodes($db, (int)$st['id'])), 0, 3);
echo "Mağaza #{$st['id']} — taranacak barkod sayısı: " . count(BuyboxService::barcodes($db, (int)$st['id'])) . "; denenen: " . implode(', ', $codes) . "\n";
$a = MarketplaceRegistry::adapter('trendyol', Crypto::decryptJson($st['credentials_enc']), [], 'probe', (bool)$st['is_test_env']);
if (!$a instanceof TrendyolAdapter) exit("Adaptör oluşturulamadı.\n");
try {
    foreach ($a->fetchBuybox($codes) as $r) echo "  {$r['barcode']}: sıra=" . var_export($r['order'], true) . " fiyat=" . var_export($r['price'], true) . " çok satıcı=" . var_export($r['multiple'], true)
        . " 2.=" . var_export($r['second'], true) . " | alanlar: " . implode(', ', array_keys($r['raw'])) . "\n";
    echo "✓ Servis çalışıyor.\n";
} catch (MarketplaceError $e) { echo "✗ Hata ({$e->kind}, HTTP {$e->httpStatus}): {$e->getMessage()}\n"; }
