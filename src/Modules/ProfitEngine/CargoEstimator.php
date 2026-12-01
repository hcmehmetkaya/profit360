<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

use Profit360\Core\Db\Db;
use Profit360\Core\Money;

/**
 * Gerçek kargo faturası kalemlerinden öğrenilen kargo tutarı (Profit360 tahmini ve desi kontrolü ortak kullanır).
 * Trendyol'da KDV hariç paket tutarı 350 TL altındaki gönderiler barem fiyatıyla, üstü desi tarifesiyle faturalanır;
 * aynı aralıkta barem uygulanan ve uygulanmayan gönderiler karışık geldiği için ORTALAMA değil EN SIK tutar kullanılır.
 */
final class CargoEstimator
{
    /** Paketin KDV hariç tutarı (satıcı indirimi düşülmüş, iptal edilen adet hariç) — SQL ifadesi, `l` = order_lines. */
    public const PKG_EX_VAT_SQL = "ROUND(SUM((l.unit_price * (l.qty - l.cancelled_qty) - l.seller_discount * (l.qty - l.cancelled_qty) / l.qty) * 10000 / (10000 + l.vat_bp)))";
    public const MIN_SAMPLES = 5;

    /** @var array<string, ?array{0:int,1:int,2:int}> */
    private array $cache = [];

    public function __construct(private Db $db) {}

    /** @param array<int, array{qty:int|string, cancelled_qty:int|string, unit_price:int|string, seller_discount:int|string, vat_bp:int|string}> $lines */
    public static function packageExVat(array $lines): int
    {
        $sum = 0;
        foreach ($lines as $l) {
            $q = (int)$l['qty'] - (int)$l['cancelled_qty'];
            if ($q <= 0) continue;
            $net = (int)$l['unit_price'] * $q - Money::mulDiv((int)$l['seller_discount'], $q, (int)$l['qty']);
            $sum += Money::exVat($net, (int)$l['vat_bp']);
        }
        return $sum;
    }

    /** @return array{0:int,1:int} barem aralığının [alt, üst) KDV hariç sınırları */
    public static function range(int $band): array
    {
        $L = TrendyolCargoTariff::BAREM_LIMITS;
        return $band > 0 ? [$band === 1 ? 0 : $L[0], $L[$band - 1]] : [$L[1], PHP_INT_MAX];
    }

    public static function bandLabel(int $band): string
    {
        return $band > 0 ? ($band === 1 ? '0–199,99' : '200–349,99') . ' TL barem aralığı' : '350 TL üstü';
    }

    /**
     * Tarihten önceki 90 günde aynı mağaza + kargo firması + barem aralığı (+ desi) gönderilerinin gerçek faturasında en sık KDV dahil tutar.
     * @return ?array{0:int,1:int,2:int} [tutar, o tutardaki gönderi, toplam örnek] — örnek < MIN_SAMPLES ise null
     */
    public function mode(int $storeId, ?string $provider, string $date, int $band, ?int $desi): ?array
    {
        $key = "$storeId|$provider|" . substr($date, 0, 10) . "|$band|$desi";
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];
        [$lo, $hi] = self::range($band);
        $rows = $this->db->all("SELECT -t.amount a, COUNT(*) c FROM fin_transactions t
            JOIN (SELECT o.id, " . self::PKG_EX_VAT_SQL . " ex FROM orders o JOIN order_lines l ON l.order_id=o.id AND l.qty > l.cancelled_qty
                  WHERE o.store_id=? AND o.cargo_provider <=> ? AND o.order_date >= DATE_SUB(?, INTERVAL 90 DAY) AND o.order_date <= ?
                  GROUP BY o.id HAVING ex >= ? AND ex < ?) b ON b.id=t.order_id
            WHERE t.source='trendyol.cargo_item' AND t.type='SHIPPING'" . ($desi ? ' AND t.cargo_desi=?' : '') . "
            GROUP BY t.amount ORDER BY c DESC, a DESC",
            array_merge([$storeId, $provider, $date, $date, $lo, $hi], $desi ? [$desi] : []));
        $n = array_sum(array_map(fn($r) => (int)$r['c'], $rows));
        return $this->cache[$key] = $n >= self::MIN_SAMPLES ? [(int)$rows[0]['a'], (int)$rows[0]['c'], $n] : null;
    }

    /**
     * Belirli desi için beklenen KDV dahil kargo: önce gerçek fatura (aynı aralık + desi), sonra Trendyol tarifesi.
     * @return ?array{amount:int, basis:string, note:string}
     */
    public function expected(int $storeId, ?string $provider, string $date, int $band, ?int $desi, bool $trendyol = true): ?array
    {
        if ($desi && ($c = $this->mode($storeId, $provider, $date, $band, $desi)))
            return ['amount' => $c[0], 'basis' => 'learned', 'note' => self::bandLabel($band) . ", $desi desi — son 90 gün {$c[2]} gerçek gönderide en sık tutar ({$c[1]} gönderi)"];
        if ($trendyol && ($p = TrendyolCargoTariff::price(TrendyolCargoTariff::carrier($provider), $date, $band, $desi)))
            return ['amount' => Money::incVat($p[0], 2000), 'basis' => 'tariff', 'note' => "{$p[1]}, KDV dahil"];
        return null;
    }
}
