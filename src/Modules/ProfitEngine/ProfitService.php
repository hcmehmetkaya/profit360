<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Money;
use Profit360\Core\Tenant;

/**
 * Profit Engine'in veritabanı tarafı. Kâr YALNIZ buradan hesaplanır ve yazılır (frontend ve raporlar hesap yapmaz, okur).
 *  - Girdi: sipariş + kalemler + sipariş tarihindeki maliyet sürümü + eşleşmiş finans hareketleri + dağıtılmış reklam + kurallar
 *  - Çıktı: order_profit (sürümlü, input_hash ile mükerrer yazım yok), order_line_profit, daily_summary
 */
final class ProfitService
{
    private ProfitEngine $engine;
    private array $adCache = [];
    private array $rulesCache = [];

    public function __construct(private ?Db $db = null) { $this->engine = new ProfitEngine(); }
    private function db(): Db { return $this->db ??= Database::tenant(); }

    /** Firma + mağaza kuralları (mağaza firmayı ezer). */
    public function rulesFor(int $storeId): array
    {
        if (isset($this->rulesCache[$storeId])) return $this->rulesCache[$storeId];
        $tenant = (array)(Tenant::setting('profit_rules', []) ?? []);
        $store = json_decode((string)$this->db()->val("SELECT rules FROM stores WHERE id=?", [$storeId]), true) ?: [];
        $r = array_replace(ProfitEngine::DEFAULT_RULES, array_intersect_key($tenant, ProfitEngine::DEFAULT_RULES), array_intersect_key($store, ProfitEngine::DEFAULT_RULES));
        $r['today'] = date('Y-m-d');
        return $this->rulesCache[$storeId] = $r;
    }

    /**
     * Bir tarihte geçerli maliyet sürümünü seçen TEK kural (sipariş hesabı, güncel maliyet ve geçmiş ekranı aynı kuralı kullanır):
     *  - Aday: valid_from ≤ tarih olan sürümler; en geç başlayan kazanır (sonraki maliyet güncellemeleri geçmişi DEĞİŞTİRMEZ).
     *  - Tarihli düzeltme (is_correction=1, valid_from = X) yalnız X'ten sonraki ilk sürüme kadar olan dönemi düzeltir.
     *  - "Tüm geçmiş" düzeltmesi (is_correction=1, valid_from = ALL_HISTORY) — "önceki maliyet hatalıydı": kendisinden ÖNCE
     *    girilmiş TÜM sürümleri geçersiz kılar; düzeltmeden SONRA girilen sürümler geçerli kalır.
     * Parametreler: [productId, tarih]. Kolonlar: v.*
     */
    public const ALL_HISTORY = '2000-01-01 00:00:00';
    public const EFFECTIVE_COST_SQL = "SELECT v.* FROM cost_versions v WHERE v.product_id=? AND v.valid_from <= ?
        AND NOT EXISTS (SELECT 1 FROM cost_versions c WHERE c.product_id=v.product_id AND c.is_correction=1 AND c.id > v.id AND c.valid_from = '2000-01-01 00:00:00')
        ORDER BY v.valid_from DESC, v.id DESC LIMIT 1";

    /** Sipariş tarihinde geçerli maliyet sürümü. */
    public function costAt(int $productId, string $date): ?array
    {
        return $this->db()->one(self::EFFECTIVE_COST_SQL, [$productId, $date]);
    }

    /** Hesap girdisini oluşturur (izlenebilirlik: aynı girdi her zaman aynı sonucu verir). */
    public function buildInput(array $order): array
    {
        $db = $this->db();
        $lines = $db->all("SELECT * FROM order_lines WHERE order_id=? ORDER BY id", [$order['id']]);
        $costs = []; $in = [];
        foreach ($lines as $l) {
            $id = (string)$l['id'];
            $in[] = ['id' => $id, 'sku' => (string)$l['sku'], 'barcode' => (string)$l['barcode'], 'product_id' => $l['product_id'] ? (int)$l['product_id'] : null,
                'qty' => (int)$l['qty'], 'unit_price' => (int)$l['unit_price'], 'seller_discount' => (int)$l['seller_discount'], 'marketplace_discount' => (int)$l['marketplace_discount'],
                'vat_bp' => (int)$l['vat_bp'], 'cancelled_qty' => (int)$l['cancelled_qty'], 'returned_qty' => (int)$l['returned_qty'],
                'return_resellable' => $l['return_resellable'] === null ? null : (bool)$l['return_resellable'],
                'commission_bp' => $l['commission_bp'] !== null ? (int)$l['commission_bp'] : $this->listingCommission((int)$order['store_id'], $l)];
            if ($l['product_id']) {
                $c = $this->costAt((int)$l['product_id'], (string)$order['order_date']);
                $costs[$id] = ['unit_cost' => $c ? (int)$c['total'] : null, 'cost_version_id' => $c ? (int)$c['id'] : null];
            }
        }
        $txs = array_map(fn($t) => ['id' => (int)$t['id'], 'type' => $t['type'], 'amount' => (int)$t['amount'], 'vat_included' => (bool)$t['vat_included'], 'vat_bp' => (int)$t['vat_bp'],
            'barcode' => (string)$t['barcode'], 'payment_date' => $t['payment_date'], 'paid' => (bool)$t['is_paid'], 'description' => (string)$t['description'],
            'needs_review' => (bool)$t['needs_review'] && $t['reviewed_at'] === null],
            $db->all("SELECT * FROM fin_transactions WHERE order_id=? ORDER BY id", [$order['id']]));
        return [
            'order' => ['id' => (int)$order['id'], 'order_number' => $order['order_number'], 'order_date' => $order['order_date'], 'status' => $order['status'], 'package_count' => (int)$order['package_count']],
            'lines' => $in, 'costs' => $costs, 'transactions' => $txs,
            'ads' => $this->adsForOrder($order, $lines),
            'rules' => in_array('SHIPPING', array_column($txs, 'type'), true) ? $this->rulesFor((int)$order['store_id'])   // gerçek kargo var → tahmin gereksiz
                : $this->learnedShipping($order, $lines, $this->rulesFor((int)$order['store_id'])),
        ];
    }

    /** @var array<string, ?array{0:int,1:int}> anahtar → [ortalama KDV dahil kargo, örnek sayısı] */
    private array $shipCache = [];

    /** Paketin KDV hariç tutarı (satıcı indirimi düşülmüş, iptal edilen adet hariç) — Trendyol barem aralığı bununla belirlenir. */
    private const PKG_EX_VAT_SQL = "ROUND(SUM((l.unit_price * (l.qty - l.cancelled_qty) - l.seller_discount * (l.qty - l.cancelled_qty) / l.qty) * 10000 / (10000 + l.vat_bp)))";

    /**
     * Kargo faturası henüz kesilmemiş siparişin kargo tahmini (fatura gelince motor gerçek tutarı kullanır):
     *  1) Aynı kargo firması + aynı barem aralığı (KDV hariç paket tutarı; 350 TL üstü tek aralık) + aynı desi gönderilerin
     *     son 90 gün gerçek kargo faturasında EN SIK görülen tutarı (≥5 örnek); yoksa yalnız aynı barem aralığı.
     *     Ortalama değil: HİKWO verisinde 200–349,99 TL / 5 desi PTT'de 150 gönderinin çoğu 90,49 (barem), bir kısmı 132,73 (tam tarife).
     *  2) Aynı ürünün aynı adetle tek kalem gönderildiği siparişlerin gerçek kargo ortalaması (≥3)
     *  3) Trendyol tarifesi (barem tablosu / desi tarifesi) + %20 KDV
     *  4) Mağaza kuralı
     */
    private function learnedShipping(array $order, array $lines, array $rules): array
    {
        $sid = (int)$order['store_id']; $date = (string)$order['order_date'];
        $desi = isset($order['cargo_desi']) && $order['cargo_desi'] !== null ? (int)$order['cargo_desi'] : null;
        $provider = $order['cargo_provider'] ?? null;
        $live = array_values(array_filter($lines, fn($l) => (int)$l['qty'] > (int)$l['cancelled_qty']));
        if (!$live) return $rules;
        $pkgEx = 0;
        foreach ($live as $l) {
            $q = (int)$l['qty'] - (int)$l['cancelled_qty'];
            $net = (int)$l['unit_price'] * $q - Money::mulDiv((int)$l['seller_discount'], $q, (int)$l['qty']);
            $pkgEx += Money::exVat($net, (int)$l['vat_bp']);
        }
        $band = TrendyolCargoTariff::baremBand($pkgEx);
        $set = function (int $incl, string $note) use (&$rules) { $rules['shipping_estimate'] = $incl; $rules['shipping_estimate_note'] = $note; return $rules; };

        // 1) gerçek fatura kalemleri — en sık görülen tutar (aynı aralıkta barem uygulanan ve uygulanmayan gönderiler karışık gelir; ortalama yanıltır)
        $range = $band > 0 ? [$band === 1 ? 0 : TrendyolCargoTariff::BAREM_LIMITS[0], TrendyolCargoTariff::BAREM_LIMITS[$band - 1]] : [TrendyolCargoTariff::BAREM_LIMITS[1], PHP_INT_MAX];
        $bandTxt = $band > 0 ? ($band === 1 ? '0–199,99' : '200–349,99') . ' TL barem aralığı' : '350 TL üstü';
        $tries = [];
        if ($desi) $tries[] = [$desi, "$bandTxt, $desi desi"];          // aynı aralık + aynı desi
        if ($band > 0) $tries[] = [null, $bandTxt];                      // yalnız aynı barem aralığı
        foreach ($tries as [$d, $label]) {
            if ($c = $this->modeShipping($sid, $provider, $date, $range, $d)) return $set($c[0],
                "Tahmini kargo: $label — son 90 gün {$c[2]} gerçek gönderide en sık görülen tutar ({$c[1]} gönderi)");
        }

        // 2) aynı ürün + adet
        $pids = array_values(array_unique(array_map(fn($l) => (int)$l['product_id'], $live)));
        if (count($pids) === 1 && $pids[0]) {
            $pid = $pids[0]; $qty = array_sum(array_map(fn($l) => (int)$l['qty'] - (int)$l['cancelled_qty'], $live));
            $key = "p|$sid|$pid|$qty";
            if (!array_key_exists($key, $this->shipCache)) {
                $r = $this->db()->one("SELECT COUNT(*) n, ROUND(AVG(-t.amount)) a FROM fin_transactions t
                    JOIN (SELECT o.id FROM orders o JOIN order_lines l ON l.order_id=o.id
                          WHERE o.store_id=? AND o.order_date >= DATE_SUB(?, INTERVAL 90 DAY) AND o.order_date <= ?
                          GROUP BY o.id HAVING COUNT(*)=1 AND MAX(l.product_id)=? AND SUM(l.qty - l.cancelled_qty)=?) so ON so.id=t.order_id
                    WHERE t.source='trendyol.cargo_item' AND t.type='SHIPPING'", [$sid, $date, $date, $pid, $qty]);
                $this->shipCache[$key] = $r && (int)$r['n'] >= 3 ? [(int)$r['a'], (int)$r['n']] : null;
            }
            if ($c = $this->shipCache[$key]) return $set($c[0], "Tahmini kargo: bu ürünün ($qty adet) son 90 gündeki {$c[1]} gerçek kargo faturası kaleminin ortalaması");
        }

        // 3) Trendyol tarifesi
        if (($order['marketplace'] ?? '') === 'trendyol' && ($p = TrendyolCargoTariff::price(TrendyolCargoTariff::carrier($provider), $date, $band, $desi)))
            return $set(Money::incVat($p[0], 2000), "Tahmini kargo: {$p[1]}, KDV dahil");

        return $rules;
    }

    /**
     * Son 90 gün gerçek kargo faturası kalemlerinde en sık görülen KDV dahil tutar (eşitlikte yüksek olan — ihtiyatlı).
     * @return ?array{0:int,1:int,2:int} [tutar, o tutarla gönderi sayısı, toplam örnek] — toplam ≥5 değilse null
     */
    private function modeShipping(int $sid, ?string $provider, string $date, array $range, ?int $desi): ?array
    {
        $key = "m|$sid|$provider|" . substr($date, 0, 10) . "|{$range[0]}|$desi";
        if (array_key_exists($key, $this->shipCache)) return $this->shipCache[$key];
        $rows = $this->db()->all("SELECT -t.amount a, COUNT(*) c FROM fin_transactions t
            JOIN (SELECT o.id, " . self::PKG_EX_VAT_SQL . " ex FROM orders o JOIN order_lines l ON l.order_id=o.id AND l.qty > l.cancelled_qty
                  WHERE o.store_id=? AND o.cargo_provider <=> ? AND o.order_date >= DATE_SUB(?, INTERVAL 90 DAY) AND o.order_date <= ?
                  GROUP BY o.id HAVING ex >= ? AND ex < ?) b ON b.id=t.order_id
            WHERE t.source='trendyol.cargo_item' AND t.type='SHIPPING'" . ($desi ? ' AND t.cargo_desi=?' : '') . "
            GROUP BY t.amount ORDER BY c DESC, a DESC",
            array_merge([$sid, $provider, $date, $date, $range[0], $range[1]], $desi ? [$desi] : []));
        $n = array_sum(array_map(fn($r) => (int)$r['c'], $rows));
        return $this->shipCache[$key] = $n >= 5 ? [(int)$rows[0]['a'], (int)$rows[0]['c'], $n] : null;
    }

    private function listingCommission(int $storeId, array $line): ?int
    {
        if (!$line['barcode'] && !$line['sku']) return null;
        $v = $this->db()->val("SELECT commission_bp FROM product_listings WHERE store_id=? AND ((barcode IS NOT NULL AND barcode=?) OR (sku IS NOT NULL AND sku=?)) AND commission_bp IS NOT NULL LIMIT 1",
            [$storeId, (string)$line['barcode'], (string)$line['sku']]);
        return $v === null ? null : (int)$v;
    }

    /**
     * Reklam dağıtımı: (mağaza, gün) reklam harcaması o gün o mağazadaki siparişlerin satış payına göre;
     * ürün bazlı harcama o ürünün o günkü kalemlerine dağıtılır. Mağazaya bağlanmamış reklam sipariş kârına değil faaliyet kârına yansır.
     */
    private function adsForOrder(array $order, array $lines): array
    {
        $day = substr((string)$order['order_date'], 0, 10); $sid = (int)$order['store_id'];
        $key = "$sid|$day";
        if (!isset($this->adCache[$key])) $this->adCache[$key] = $this->allocateAdsForDay($sid, $day);
        $out = [];
        foreach ($lines as $l) if (isset($this->adCache[$key][(int)$l['id']])) $out[(string)$l['id']] = $this->adCache[$key][(int)$l['id']];
        return $out;
    }

    private function allocateAdsForDay(int $storeId, string $day): array
    {
        $db = $this->db();
        $spends = $db->all("SELECT product_id, SUM(amount) a FROM ad_spends WHERE store_id=? AND spend_date=? GROUP BY product_id", [$storeId, $day]);
        if (!$spends) return [];
        $lines = $db->all("SELECT l.id, l.product_id, l.qty, l.cancelled_qty, l.returned_qty, l.unit_price, l.seller_discount FROM order_lines l JOIN orders o ON o.id=l.order_id
            WHERE o.store_id=? AND o.order_date >= ? AND o.order_date < DATE_ADD(?, INTERVAL 1 DAY)", [$storeId, $day, $day]);
        $w = function (array $ls) { $o = []; foreach ($ls as $l) { $kept = (int)$l['qty'] - (int)$l['cancelled_qty'] - (int)$l['returned_qty']; $o[(int)$l['id']] = max(0, Money::mulDiv((int)$l['unit_price'] * (int)$l['qty'] - (int)$l['seller_discount'], $kept, max(1, (int)$l['qty']))); } return $o; };
        $alloc = [];
        foreach ($spends as $s) {
            $target = $s['product_id'] === null ? $lines : array_filter($lines, fn($l) => (int)$l['product_id'] === (int)$s['product_id']);
            $weights = $w($target);
            if (!$weights || array_sum($weights) === 0) continue;             // o gün satış yok: reklam faaliyet giderine kalır (raporda görünür)
            foreach (Money::allocate((int)$s['a'], $weights) as $lid => $a) $alloc[$lid] = ($alloc[$lid] ?? 0) + $a;
        }
        return $alloc;
    }

    /** @return array{calculated:int, unchanged:int, days:array} */
    public function recalculateOrders(array $orderIds, string $reason = 'sync'): array
    {
        $db = $this->db(); $calc = 0; $same = 0; $days = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $orderIds))), 200) as $chunk) {
            foreach ($db->all("SELECT * FROM orders WHERE id IN (" . Db::in($chunk) . ")", $chunk) as $o) {
                $input = $this->buildInput($o);
                $hashIn = $input; $hashIn['rules']['today'] = null;               // gün değişimi tek başına yeni sürüm üretmesin
                $hash = hash('sha256', ProfitEngine::VERSION . json_encode($hashIn));
                $cur = $db->one("SELECT id, input_hash, calc_version, status FROM order_profit WHERE order_id=? AND is_current=1", [$o['id']]);
                $r = $this->engine->calculate($input);
                if ($cur && $cur['input_hash'] === $hash && $cur['status'] === $r['status']) { $same++; continue; }
                $db->tx(function (Db $db) use ($o, $r, $hash, $cur, $reason) {
                    if ($cur) $db->q("UPDATE order_profit SET is_current=0 WHERE order_id=? AND is_current=1", [$o['id']]);
                    $t = $r['totals'];
                    $db->insert('order_profit', [
                        'order_id' => $o['id'], 'calc_version' => ($cur['calc_version'] ?? 0) + 1, 'is_current' => 1, 'engine_version' => $r['engine_version'], 'input_hash' => $hash,
                        'status' => $r['status'], 'order_date' => $o['order_date'], 'store_id' => $o['store_id'],
                        'gross_sales' => $t['gross_sales'], 'seller_discount' => $t['seller_discount'], 'marketplace_discount' => $t['marketplace_discount'],
                        'sales_incl_vat' => $t['sales_incl_vat'], 'output_vat' => $t['output_vat'], 'net_sales' => $t['net_sales'],
                        'product_cost' => $t['product_cost'], 'commission' => $t['commission'], 'shipping' => $t['shipping'], 'service_fee' => $t['service_fee'],
                        'packaging' => $t['packaging'], 'return_cost' => $t['return_cost'], 'ad_cost' => $t['ad_cost'], 'other_direct' => $t['other_direct'],
                        'total_cost' => $t['total_cost'], 'contribution_profit' => $t['contribution_profit'], 'contribution_margin_bp' => $t['contribution_margin_bp'],
                        'withholding' => $t['withholding'], 'expected_payout' => $t['expected_payout'], 'paid_amount' => $t['paid_amount'],
                        'units_sold' => $t['units_sold'], 'units_returned' => $t['units_returned'], 'units_cancelled' => $t['units_cancelled'],
                        'missing' => $r['missing'], 'flags' => $r['flags'], 'trace' => $r['trace'], 'line_results' => $r['lines'],
                        'reason' => mb_substr($reason, 0, 60), 'computed_at' => date('Y-m-d H:i:s'),
                    ]);
                    $db->q("DELETE FROM order_line_profit WHERE order_id=?", [$o['id']]);
                    $pids = [];
                    foreach ($db->all("SELECT id, product_id FROM order_lines WHERE order_id=?", [$o['id']]) as $x) $pids[(string)$x['id']] = $x['product_id'];
                    foreach ($r['lines'] as $l) {
                        $db->insert('order_line_profit', [
                            'order_line_id' => (int)$l['id'], 'order_id' => $o['id'], 'product_id' => $pids[(string)$l['id']] ?? null, 'store_id' => $o['store_id'], 'order_date' => $o['order_date'],
                            'status' => $r['status'], 'qty' => $l['qty'], 'kept_qty' => $l['kept_qty'], 'returned_qty' => $l['returned_qty'], 'cancelled_qty' => $l['cancelled_qty'],
                            'sales_incl_vat' => $l['sales_incl_vat'], 'net_sales' => $l['net_sales'], 'unit_cost' => $l['unit_cost'], 'cost_version_id' => $l['cost_version_id'],
                            'product_cost' => $l['product_cost'], 'commission' => $l['commission'], 'shipping' => $l['shipping'], 'service_fee' => $l['service_fee'],
                            'packaging' => $l['packaging'], 'return_cost' => $l['return_cost'], 'ad_cost' => $l['ad_cost'], 'other_direct' => $l['other_direct'],
                            'total_cost' => $l['total_cost'], 'contribution_profit' => $l['contribution_profit'], 'contribution_margin_bp' => $l['contribution_margin_bp'],
                        ]);
                    }
                });
                $calc++;
                $days[substr((string)$o['order_date'], 0, 10) . '|' . $o['store_id']] = true;
            }
        }
        if ($days) {
            $this->rebuildSummary(array_keys($days));
            Outbox::publish('profit.recalculated.v1', ['orders' => $calc, 'reason' => $reason, 'days' => array_keys($days)]);
        }
        return ['calculated' => $calc, 'unchanged' => $same, 'days' => array_keys($days)];
    }

    /** Tarih aralığı (ve opsiyonel mağaza) için yeniden hesap — kural değişikliği, reklam girişi vb. */
    public function recalculateRange(string $from, string $to, ?int $storeId = null, string $reason = 'rule_change'): array
    {
        $this->adCache = []; $this->rulesCache = [];
        $p = [$from . ' 00:00:00', $to . ' 23:59:59'];
        $sql = "SELECT id FROM orders WHERE order_date BETWEEN ? AND ?";
        if ($storeId) { $sql .= " AND store_id=?"; $p[] = $storeId; }
        return $this->recalculateOrders(array_map('intval', array_column($this->db()->all($sql, $p), 'id')), $reason);
    }

    /** Maliyet değişikliği: yalnız ETKİLENEN siparişler (ürünün, sürümün geçerli olduğu tarihten itibaren). */
    public function recalculateProduct(int $productId, string $fromDate, string $reason = 'cost_change'): array
    {
        $ids = array_column($this->db()->all("SELECT DISTINCT o.id FROM orders o JOIN order_lines l ON l.order_id=o.id WHERE l.product_id=? AND o.order_date >= ?", [$productId, $fromDate]), 'id');
        return $this->recalculateOrders(array_map('intval', $ids), $reason);
    }

    /** @param string[] $dayStores "Y-m-d|storeId" */
    public function rebuildSummary(array $dayStores): void
    {
        $db = $this->db();
        foreach ($dayStores as $ds) {
            [$day, $sid] = explode('|', $ds);
            $db->tx(function (Db $db) use ($day, $sid) {
                $db->q("DELETE FROM daily_summary WHERE day=? AND store_id=?", [$day, $sid]);
                $db->q("INSERT INTO daily_summary(day, store_id, orders, incomplete_orders, loss_orders, units_sold, units_returned, gross_sales, sales_incl_vat, net_sales, complete_net_sales,
                        product_cost, commission, shipping, service_fee, packaging, return_cost, ad_cost, other_direct, contribution_profit, withholding, expected_payout, updated_at)
                    SELECT ?, ?, COUNT(*), SUM(status='INCOMPLETE'), SUM(status<>'INCOMPLETE' AND contribution_profit < 0), COALESCE(SUM(units_sold),0), COALESCE(SUM(units_returned),0),
                        COALESCE(SUM(gross_sales),0), COALESCE(SUM(sales_incl_vat),0), COALESCE(SUM(net_sales),0), COALESCE(SUM(IF(status<>'INCOMPLETE', net_sales, 0)),0),
                        COALESCE(SUM(IF(status<>'INCOMPLETE', product_cost, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', commission, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', shipping, 0)),0),
                        COALESCE(SUM(IF(status<>'INCOMPLETE', service_fee, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', packaging, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', return_cost, 0)),0),
                        COALESCE(SUM(IF(status<>'INCOMPLETE', ad_cost, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', other_direct, 0)),0), COALESCE(SUM(IF(status<>'INCOMPLETE', contribution_profit, 0)),0),
                        COALESCE(SUM(withholding),0), COALESCE(SUM(expected_payout),0), NOW()
                    FROM order_profit WHERE is_current=1 AND store_id=? AND order_date >= ? AND order_date < DATE_ADD(?, INTERVAL 1 DAY) HAVING COUNT(*) > 0",
                    [$day, $sid, $sid, $day, $day]);
            });
        }
    }

    /** Sipariş detayı ekranı için: güncel hesap + iz + ilgili hareketler + hesap geçmişi. */
    public function explain(int $orderId): ?array
    {
        $db = $this->db();
        $cur = $db->one("SELECT * FROM order_profit WHERE order_id=? AND is_current=1", [$orderId]);
        if (!$cur) return null;
        foreach (['missing', 'flags', 'trace', 'line_results'] as $k) $cur[$k] = json_decode((string)$cur[$k], true) ?: [];
        $cur['status_label'] = ProfitEngine::STATUS_LABELS[$cur['status']] ?? $cur['status'];
        $cur['history'] = $db->all("SELECT calc_version, status, contribution_profit, engine_version, reason, computed_at FROM order_profit WHERE order_id=? ORDER BY calc_version DESC LIMIT 20", [$orderId]);
        return $cur;
    }
}
