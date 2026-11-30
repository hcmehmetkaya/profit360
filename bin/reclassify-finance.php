<?php
// Kayıtlı pazaryeri finans hareketlerini GÜNCEL sınıflandırma kurallarıyla yeniden sınıflandırır (API çağrısı yok, saniyeler sürer).
//   php bin/reclassify-finance.php <firma-kodu>
// Kullanım: eşleme kuralları düzeldiğinde (ör. 0.5.8: Trendyol kesinti faturası etiketleri). İncelenmiş (reviewed) hareketlere dokunulmaz.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\MarketplaceMapping;

$slug = $argv[1] ?? '';
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
$map = MarketplaceMapping::for('trendyol');
$changes = []; $orders = [];
foreach ($db->all("SELECT f.id, f.type, f.source, f.raw_type, f.description, f.amount, f.order_id FROM fin_transactions f JOIN stores s ON s.id=f.store_id
    WHERE s.marketplace='trendyol' AND f.source LIKE 'trendyol.%' AND f.reviewed_at IS NULL AND (f.raw_type IS NULL OR f.raw_type NOT LIKE '%:commissionAmount')") as $t) {
    $label = trim((string)$t['raw_type']);
    if ($label === '') continue;                                                            // tür adı yoksa dokunma
    $kind = MarketplaceMapping::canonicalTrendyolType($label);
    if ($kind === null) {
        if ($t['source'] !== 'trendyol.otherfinancial') continue;                           // hakediş ekstresinde tanınmayan etiket: dokunma
        $kind = 'DeductionInvoices';                                                        // kesinti faturası kuralları + etiket tablosu
    }
    [$type, $review] = MarketplaceMapping::classify($map, $kind, (string)$t['description'], (int)$t['amount'] < 0 ? -1 : 1, $label);
    if ($type === $t['type']) continue;
    try {
        $db->q("UPDATE fin_transactions SET type=?, needs_review=?, updated_at=NOW() WHERE id=?", [$type, (int)$review, $t['id']]);
        $k = "$label: {$t['type']} → $type"; $changes[$k] = ($changes[$k] ?? 0) + 1;
        if ($t['order_id']) $orders[(int)$t['order_id']] = true;
    } catch (\Throwable $e) { echo "  ! #{$t['id']} atlandı: " . $e->getMessage() . "\n"; }
}
arsort($changes);
foreach ($changes as $k => $n) echo "  {$n}× $k\n";
foreach (array_chunk(array_keys($orders), 500) as $chunk) Queue::push('profit.recalculate_orders', ['order_ids' => $chunk, 'reason' => 'reclassify'], (int)$c['id']);
Audit::log('finance.reclassified', 'company:' . $c['id'], ['changes' => $changes], (int)$c['id']);
echo "✓ " . array_sum($changes) . " hareket yeniden sınıflandı, " . count($orders) . " sipariş yeniden hesaba alındı.\n";
