<?php
declare(strict_types=1);

namespace Profit360\Modules\Settlements;

use Profit360\Core\Db\Database;
use Profit360\Core\Money;
use Profit360\Modules\ProfitEngine\CargoEstimator;
use Profit360\Modules\ProfitEngine\TrendyolCargoTariff;
use Profit360\Modules\Reports\Filters;

/**
 * Desi kontrolü: Trendyol kargo faturasında faturalanan desi, siparişteki (Trendyol sipariş verisi `cargoDeci`) desiden büyük olan gönderiler.
 * Fazla ödeme = faturalanan tutar − siparişteki desi için beklenen tutar (aynı kargo firması + barem aralığı + desi gönderilerinin
 * son 90 gün gerçek faturasında en sık tutar; yoksa Trendyol tarifesi). Barem aralığındaki gönderide desi farkı tutarı değiştirmeyebilir.
 * Sonuç bir İTİRAZ ADAYI listesidir; kesin hata değildir — itirazdan önce ürünün gerçek ölçüsü kontrol edilmelidir.
 */
final class DesiCheckService
{
    public const MAX_ROWS = 1000;

    public static function run(Filters $f): array
    {
        $db = Database::tenant();
        $p = [$f->from . ' 00:00:00', $f->to . ' 23:59:59'];
        $store = $f->storeSql('o.store_id', $p);
        $base = "FROM fin_transactions t JOIN orders o ON o.id=t.order_id
            WHERE t.source='trendyol.cargo_item' AND t.type='SHIPPING' AND t.cargo_desi IS NOT NULL AND o.cargo_desi IS NOT NULL
              AND o.order_date BETWEEN ? AND ?$store";
        $tot = $db->one("SELECT COUNT(*) n, SUM(t.cargo_desi > o.cargo_desi) higher, SUM(t.cargo_desi < o.cargo_desi) lower $base", $p);

        $rows = $db->all("SELECT t.id tx_id, t.external_id, -t.amount billed, t.cargo_desi billed_desi, t.tx_date, o.id order_id, o.order_number, o.order_date, o.store_id,
                o.cargo_provider, o.cargo_desi order_desi
            $base AND t.cargo_desi > o.cargo_desi ORDER BY o.order_date DESC LIMIT " . self::MAX_ROWS, $p);
        $ids = array_map(fn($r) => (int)$r['order_id'], $rows);
        $lines = [];
        if ($ids) foreach ($db->all("SELECT l.order_id, l.product_id, l.qty, l.cancelled_qty, l.unit_price, l.seller_discount, l.vat_bp, COALESCE(p.name, l.name) name, COALESCE(p.sku, l.sku) sku
                FROM order_lines l LEFT JOIN products p ON p.id=l.product_id WHERE l.order_id IN (" . implode(',', array_unique($ids)) . ")") as $l) $lines[(int)$l['order_id']][] = $l;

        $est = new CargoEstimator($db);
        $out = []; $excess = 0; $noRef = 0; $byProduct = [];
        foreach ($rows as $r) {
            $ol = $lines[(int)$r['order_id']] ?? [];
            $band = TrendyolCargoTariff::baremBand(CargoEstimator::packageExVat($ol));
            $week = date('Y-m-d', strtotime(substr((string)$r['order_date'], 0, 10) . ' monday this week'));   // önbellek için haftaya yuvarla
            $exp = $est->expected((int)$r['store_id'], $r['cargo_provider'], $week, $band, (int)$r['order_desi']);
            $diff = $exp ? max(0, (int)$r['billed'] - $exp['amount']) : null;
            if ($diff !== null) $excess += $diff; else $noRef++;
            $live = array_values(array_filter($ol, fn($l) => (int)$l['qty'] > (int)$l['cancelled_qty']));
            $names = array_map(fn($l) => ((int)$l['qty'] - (int)$l['cancelled_qty']) . ' × ' . $l['name'], $live);
            $out[] = ['tx_id' => (int)$r['tx_id'], 'order_id' => (int)$r['order_id'], 'order_number' => $r['order_number'], 'order_date' => substr((string)$r['order_date'], 0, 10),
                'invoice' => explode(':', (string)$r['external_id'])[0], 'products' => implode(', ', $names), 'cargo_provider' => $r['cargo_provider'],
                'band_label' => CargoEstimator::bandLabel($band), 'order_desi' => (int)$r['order_desi'], 'billed_desi' => (int)$r['billed_desi'],
                'billed' => Money::toDecimal((int)$r['billed']), 'expected' => $exp ? Money::toDecimal($exp['amount']) : null,
                'expected_basis' => $exp['basis'] ?? null, 'expected_note' => $exp['note'] ?? null, 'excess' => $diff === null ? null : Money::toDecimal($diff)];
            if (count($live) === 1 && $live[0]['product_id']) {
                $pid = (int)$live[0]['product_id'];
                $b = $byProduct[$pid] ??= ['product_id' => $pid, 'sku' => $live[0]['sku'], 'name' => $live[0]['name'], 'count' => 0, 'excess' => 0, 'desi' => []];
                $b['count']++; $b['excess'] += $diff ?? 0; $b['desi'][(int)$r['order_desi'] . ' → ' . (int)$r['billed_desi']] = ($b['desi'][(int)$r['order_desi'] . ' → ' . (int)$r['billed_desi']] ?? 0) + 1;
                $byProduct[$pid] = $b;
            }
        }
        usort($out, fn($a, $b) => (float)($b['excess'] ?? -1) <=> (float)($a['excess'] ?? -1));
        $products = array_values($byProduct);
        usort($products, fn($a, $b) => $b['excess'] <=> $a['excess'] ?: $b['count'] <=> $a['count']);
        $products = array_map(function ($b) { arsort($b['desi']); return ['product_id' => $b['product_id'], 'sku' => $b['sku'], 'name' => $b['name'], 'count' => $b['count'],
            'excess' => Money::toDecimal($b['excess']), 'most_common' => array_key_first($b['desi'])]; }, $products);

        return [
            'period' => ['from' => $f->from, 'to' => $f->to],
            'summary' => ['checked' => (int)$tot['n'], 'higher' => (int)$tot['higher'], 'lower' => (int)$tot['lower'], 'excess_total' => Money::toDecimal($excess),
                'excess_basis' => 'estimated', 'without_reference' => $noRef, 'truncated' => (int)$tot['higher'] > self::MAX_ROWS],
            'data' => $out, 'products' => $products,
            'notes' => [
                'Siparişteki desi Trendyol sipariş verisinden (cargoDeci), faturalanan desi Trendyol kargo faturası kaleminden gelir.',
                'Fazla ödeme tahminidir: faturalanan tutar − siparişteki desi için beklenen tutar (aynı kargo firması, barem aralığı ve desideki son 90 gün gerçek gönderilerde en sık tutar; yoksa Trendyol tarifesi).',
                'Barem aralığındaki (KDV hariç 350 TL altı) gönderilerde desi farkı tutarı çoğu zaman değiştirmez; fazla ödeme 0 görünebilir.',
                'Siparişteki desi paketin HACİM desisidir (HİKWO verisiyle doğrulandı: çok adetli siparişlerde de paket desisi gelir). Kargo firması hacim desisi ile gerçek ağırlıktan (kg) büyük olanı faturalar; ağır ürünlerde (ör. 5 × 5 kg = 25 kg) yüksek desi doğru olabilir.',
                'Bu liste itiraz ADAYIDIR. İtiraz etmeden önce ürünün gerçek ölçülerini ve pazaryerine bildirilen desiyi kontrol edin.',
            ],
        ];
    }
}
