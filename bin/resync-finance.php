<?php
// Bir firmanın pazaryeri finans hareketlerini SİLİP baştan yeniden çeker (sınıflandırma kuralları düzeltildikten sonra).
//   php bin/resync-finance.php <firma-kodu|firma-id> [mağaza-id] [--yes]
// Siparişler, ürünler ve maliyetler KORUNUR. Silinenler: bu mağazanın API'den gelen finans hareketleri ve onlardan türeyen ödeme (payout) kayıtları.
// Sonra finans senkronizasyonu mağazanın başlangıç tarihinden itibaren kuyruğa alınır; worker birkaç dakika içinde yeniden çeker ve kârı yeniden hesaplar.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\SyncService;

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$yes = in_array('--yes', $argv, true);
if (!$args) { fwrite(STDERR, "Kullanım: php bin/resync-finance.php <firma-kodu|firma-id> [mağaza-id] [--yes]\n"); exit(1); }
$c = Database::platform()->one("SELECT * FROM companies WHERE (slug=? OR id=?) AND status<>'deleted'", [$args[0], ctype_digit($args[0]) ? (int)$args[0] : 0]);
if (!$c) { fwrite(STDERR, "Firma bulunamadı: {$args[0]}\n"); exit(1); }
Tenant::set($c);
$db = Database::tenant();
$stores = $db->all("SELECT * FROM stores WHERE deleted_at IS NULL AND marketplace IN ('trendyol','hepsiburada')" . (isset($args[1]) ? " AND id=" . (int)$args[1] : ''));
if (!$stores) { fwrite(STDERR, "Pazaryeri mağazası yok.\n"); exit(1); }

echo "Firma: {$c['name']} ({$c['slug']})\n";
foreach ($stores as $s) {
    $rows = $db->all("SELECT type, COUNT(*) n FROM fin_transactions WHERE store_id=? AND source NOT IN ('import','manual') GROUP BY type ORDER BY n DESC", [$s['id']]);
    echo "  Mağaza #{$s['id']} {$s['name']} ({$s['marketplace']}): " . (implode(', ', array_map(fn($r) => "{$r['type']}={$r['n']}", $rows)) ?: 'hareket yok') . "\n";
}
if (!$yes) {
    echo "\nYukarıdaki API finans hareketleri silinip yeniden çekilecek (siparişler, ürünler, maliyetler korunur). Devam? (evet/hayır): ";
    if (trim((string)fgets(STDIN)) !== 'evet') { echo "Vazgeçildi.\n"; exit(0); }
}
foreach ($stores as $s) {
    $sid = (int)$s['id'];
    $orders = array_map('intval', array_column($db->all("SELECT DISTINCT order_id FROM fin_transactions WHERE store_id=? AND order_id IS NOT NULL AND source NOT IN ('import','manual')", [$sid]), 'order_id'));
    $n = $db->tx(function (Db $db) use ($sid) {
        $n = $db->q("DELETE FROM fin_transactions WHERE store_id=? AND source NOT IN ('import','manual')", [$sid])->rowCount();
        $db->q("DELETE FROM payouts WHERE store_id=?", [$sid]);
        $cur = json_decode((string)$db->val("SELECT sync_cursor FROM stores WHERE id=?", [$sid]), true) ?: [];
        unset($cur['finance_synced_to'], $cur['finance_deep_on'], $cur['job']);
        $db->q("UPDATE stores SET sync_cursor=? WHERE id=?", [json_encode($cur), $sid]);
        return $n;
    });
    foreach (array_chunk($orders, 500) as $chunk) Queue::push('profit.recalculate_orders', ['order_ids' => $chunk, 'reason' => 'finance_resync'], (int)$c['id']);
    Database::platform()->q("DELETE FROM jobs WHERE status='queued' AND unique_key LIKE ?", ['sync:' . $c['id'] . ':' . $sid . '%']);
    $job = SyncService::enqueue($sid, 'finance', 'manual');
    Audit::log('finance.resync', "store:$sid", ['deleted_transactions' => $n, 'orders_recalculated' => count($orders)], (int)$c['id']);
    echo "  ✓ Mağaza #$sid: $n hareket silindi, " . count($orders) . " sipariş yeniden hesaplanacak, finans senkronizasyonu kuyrukta (iş #$job).\n";
}
echo "\nWorker (cron) birkaç dakika içinde hareketleri yeniden çeker. Senkronizasyon geçmişinden izleyebilirsiniz.\n";
