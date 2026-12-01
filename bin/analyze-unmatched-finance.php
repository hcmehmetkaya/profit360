<?php
// SALT-OKUNUR: siparişe bağlanamamış finans hareketlerinin nedene, türe, aya ve mağazaya göre dökümü (V0.8.2 veri bütünlüğü).
//   php bin/analyze-unmatched-finance.php <firma-kodu> [--samples]
// Hiçbir şey yazmaz/değiştirmez. Kişisel veri yazdırmaz (yalnız sipariş numarası örnekleri, --samples ile).
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Db\Database;
use Profit360\Core\Money;
use Profit360\Core\Tenant;

$slug = $argv[1] ?? '';
$samples = in_array('--samples', $argv, true);
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
$tl = fn($k) => number_format(((int)$k) / 100, 2, ',', '.');

foreach ($db->all("SELECT id, name, marketplace FROM stores WHERE deleted_at IS NULL ORDER BY id") as $st) {
    $sid = (int)$st['id'];
    $o = $db->one("SELECT COUNT(*) n, MIN(order_date) first, MAX(order_date) last FROM orders WHERE store_id=?", [$sid]);
    $first = $o['first'] ? (string)$o['first'] : null;
    $tot = $db->one("SELECT COUNT(*) n, SUM(order_id IS NOT NULL) linked, MIN(tx_date) first_tx, MAX(tx_date) last_tx FROM fin_transactions WHERE store_id=?", [$sid]);
    echo "\n=== Mağaza #$sid {$st['name']} ({$st['marketplace']}) ===\n";
    echo "Siparişler: {$o['n']} (" . ($first ? substr($first, 0, 10) : '—') . " → " . ($o['last'] ? substr((string)$o['last'], 0, 10) : '—') . ")\n";
    echo "Finans hareketleri: {$tot['n']} (" . substr((string)$tot['first_tx'], 0, 10) . " → " . substr((string)$tot['last_tx'], 0, 10) . "), siparişe bağlı: {$tot['linked']}, bağlı değil: " . ((int)$tot['n'] - (int)$tot['linked']) . "\n";

    // neden sınıflandırması (sipariş numarası olanlarda siparişin sistemde olup olmadığı)
    $reason = "CASE
        WHEN f.order_number IS NULL OR f.order_number='' THEN '1_siparis_no_yok'
        WHEN o.n IS NOT NULL THEN '4_siparis_var_baglanmamis'
        WHEN ? IS NULL OR f.tx_date < ? THEN '2a_siparisler_baslamadan_once'
        WHEN f.tx_date < DATE_ADD(?, INTERVAL 45 DAY) THEN '2b_ilk_45_gun_eski_siparis_gecikmeli_hakedis'
        ELSE '3_siparis_sistemde_yok_incelenmeli' END";
    $base = "FROM fin_transactions f LEFT JOIN (SELECT order_number, COUNT(*) n FROM orders WHERE store_id=? GROUP BY order_number) o ON o.order_number=f.order_number
        WHERE f.store_id=? AND f.order_id IS NULL";
    $p = [$first, $first, $first, $sid, $sid];
    $labels = ['1_siparis_no_yok' => 'Sipariş numarası yok (ödeme, stopaj, fatura vb. — siparişe ait değil)',
        '2a_siparisler_baslamadan_once' => 'Sistemdeki ilk siparişten ÖNCEKİ hareket (sipariş API penceresi dışında kalan eski sipariş)',
        '2b_ilk_45_gun_eski_siparis_gecikmeli_hakedis' => 'İlk 45 gün içinde, siparişi sistemde yok (pencere öncesi siparişin geç gelen hakedişi olası)',
        '3_siparis_sistemde_yok_incelenmeli' => 'Siparişi sistemde YOK (pencere içinde — incelenmeli)',
        '4_siparis_var_baglanmamis' => 'Siparişi sistemde VAR ama bağlanmamış (eşleştirme hatası — incelenmeli)'];
    echo "\n-- Nedene göre --\n";
    foreach ($db->all("SELECT $reason r, COUNT(*) n, SUM(f.amount) a, SUM(IF(f.type='SALE', f.amount, 0)) sale, MIN(f.tx_date) mn, MAX(f.tx_date) mx $base GROUP BY r ORDER BY r", $p) as $r)
        printf("  %-6s %-95s tutar %14s TL | satış %14s TL | %s → %s\n", $r['n'], $labels[$r['r']] ?? $r['r'], $tl($r['a']), $tl($r['sale']), substr((string)$r['mn'], 0, 10), substr((string)$r['mx'], 0, 10));

    echo "\n-- Neden × tür --\n";
    foreach ($db->all("SELECT $reason r, f.type, COUNT(*) n, SUM(f.amount) a $base GROUP BY r, f.type ORDER BY r, n DESC", $p) as $r)
        printf("  %-45s %-16s %7s  %14s TL\n", $r['r'], $r['type'], $r['n'], $tl($r['a']));

    echo "\n-- Aya göre (hareket tarihi) --\n";
    foreach ($db->all("SELECT DATE_FORMAT(f.tx_date, '%Y-%m') m, COUNT(*) n, SUM($reason IN ('1_siparis_no_yok')) nonum,
            SUM($reason IN ('2a_siparisler_baslamadan_once','2b_ilk_45_gun_eski_siparis_gecikmeli_hakedis')) old,
            SUM($reason = '3_siparis_sistemde_yok_incelenmeli') missing, SUM($reason = '4_siparis_var_baglanmamis') unlinked
            $base GROUP BY m ORDER BY m", [...array_fill(0, 3, $first), ...array_fill(0, 3, $first), ...array_fill(0, 3, $first), ...array_fill(0, 3, $first), $sid, $sid]) as $r)
        printf("  %s  toplam %6s | sipariş no yok %6s | eski sipariş %6s | sistemde yok %6s | var ama bağlı değil %6s\n", $r['m'], $r['n'], $r['nonum'], $r['old'], $r['missing'], $r['unlinked']);

    if ($samples) {
        foreach (['3_siparis_sistemde_yok_incelenmeli', '4_siparis_var_baglanmamis'] as $k) {
            $nums = array_column($db->all("SELECT DISTINCT f.order_number $base AND $reason=? ORDER BY f.tx_date DESC LIMIT 10", [$sid, $sid, $first, $first, $first, $k]), 'order_number');
            echo "\n-- Örnek sipariş no ($k): " . ($nums ? implode(', ', $nums) : 'yok') . "\n";
        }
    }
}
echo "\nNot: “eski sipariş” grupları Trendyol sipariş API'sinin ~30 gün geriye gitmesinden kaynaklanır; bunlar Trendyol sipariş Excel'i ile geçmiş sipariş aktarımı yapılınca bağlanabilir.\n";
echo "Bitti (salt-okunur; hiçbir veri değiştirilmedi).\n";
