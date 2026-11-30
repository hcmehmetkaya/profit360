<?php
// Trendyol kargo faturalarını sipariş bazında gerçek kargo hareketlerine ayırır (senkron bunu her çalışmada kendiliğinden yapar; bu komut hemen çalıştırmak içindir).
//   php bin/expand-cargo.php <firma-kodu> [en-fazla-fatura=200]
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Db\Database;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\CargoInvoiceService;
use Profit360\Modules\Marketplace\MarketplaceRegistry;

$slug = $argv[1] ?? ''; $max = (int)($argv[2] ?? 200);
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
foreach ($db->all("SELECT * FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL AND credentials_enc IS NOT NULL") as $store) {
    $adapter = MarketplaceRegistry::adapter('trendyol', Crypto::decryptJson($store['credentials_enc']), [], 'store:' . $c['id'] . ':' . $store['id'], (bool)$store['is_test_env']);
    if (!$adapter instanceof TrendyolAdapter) continue;
    $total = ['invoices' => 0, 'items' => 0, 'review' => 0];
    do {
        $r = (new CargoInvoiceService($store, $db))->expand($adapter, 30, 120);
        foreach ($r as $k => $v) $total[$k] += $v;
        echo "\r  mağaza #{$store['id']}: {$total['invoices']} fatura, {$total['items']} sipariş kalemi";
    } while ($r['invoices'] > 0 && $total['invoices'] < $max);
    echo "\n  ✓ tamam" . ($total['review'] ? " — {$total['review']} faturada KDV oranı doğrulanamadı (Hakedişler → İnceleme)" : '') . "\n";
}
echo "Kâr yeniden hesabı kuyrukta; worker birkaç dakika içinde işler.\n";
