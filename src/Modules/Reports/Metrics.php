<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use InvalidArgumentException;
use Profit360\Core\Db\Database;
use Profit360\Core\Money;

/**
 * Genel bakış ve raporların ortak hesap katmanı. Hesap YAPMAZ, ProfitService'in yazdığı sonuçları okur ve SQL'de (BIGINT) toplar.
 *
 * Kaynak seçimi:
 *  - ürün seviyesinde filtre/gruplama yoksa daily_summary (mağaza × gün)
 *  - kategori / marka / ürün filtresi ya da gruplaması varsa order_line_profit ⨝ products
 *
 * Anlam (docs/REPORTS.md):
 *  - Satış tutarları (gross_sales, sales_incl_vat, net_sales) TÜM siparişleri içerir.
 *  - Maliyet kalemleri ve katkı kârı yalnız INCOMPLETE OLMAYAN siparişlerden toplanır; marj paydası complete_net_sales'tir.
 *  - Faaliyet kârı = katkı kârı − genel giderler − dağıtılamayan reklam.
 */
final class Metrics
{
    public const COST_KEYS = ['product_cost', 'commission', 'shipping', 'service_fee', 'packaging', 'return_cost', 'ad_cost', 'other_direct'];
    public const SUM_KEYS = ['orders', 'incomplete_orders', 'loss_orders', 'estimated_orders', 'units_sold', 'units_returned', 'gross_sales', 'sales_incl_vat', 'net_sales',
        'complete_net_sales', ...self::COST_KEYS, 'contribution_profit', 'expected_payout'];
    public const GROUPS = ['none', 'day', 'week', 'month', 'store', 'marketplace', 'category', 'brand', 'product'];

    /** Dönem anahtarı SQL ifadesi: day → Y-m-d, week → haftanın pazartesisi, month → ayın 1'i. */
    public static function periodExpr(string $dateCol, string $g): string
    {
        return match ($g) {
            'day' => "DATE($dateCol)",
            'week' => "DATE_SUB(DATE($dateCol), INTERVAL WEEKDAY($dateCol) DAY)",
            'month' => "DATE_FORMAT($dateCol, '%Y-%m-01')",
            default => throw new InvalidArgumentException("Geçersiz dönem: $g"),
        };
    }

    public static function isPeriod(string $g): bool { return in_array($g, ['day', 'week', 'month'], true); }

    /**
     * Satış + kâr toplamları, gruplanmış. Dönüş: [anahtar => satır] (tam sayı kuruş). 'none' → tek satır, anahtar ''.
     * Ürün gruplamasında satıra sku/name/brand/category eklenir.
     * @param array{q?:bool, limit?:int, order?:string, having?:string} $opt (order/having yalnız ürün seviyesinde)
     */
    public static function sales(Filters $f, string $group = 'none', array $opt = []): array
    {
        if (!in_array($group, self::GROUPS, true)) throw new InvalidArgumentException("Geçersiz gruplama: $group");
        $line = $f->productLevel() || in_array($group, ['category', 'brand', 'product'], true) || (!empty($opt['q']) && $f->q !== null);
        $db = Database::tenant();
        $p = [];
        if (!$line) {
            $gx = match ($group) { 'none' => "''", 'store' => 'ds.store_id', 'marketplace' => 's.marketplace', default => self::periodExpr('ds.day', $group) };
            $cols = ["COALESCE(SUM(ds.orders),0) orders", "COALESCE(SUM(ds.incomplete_orders),0) incomplete_orders", "COALESCE(SUM(ds.loss_orders),0) loss_orders",
                "COALESCE(SUM(ds.units_sold),0) units_sold", "COALESCE(SUM(ds.units_returned),0) units_returned"];
            foreach (['gross_sales', 'sales_incl_vat', 'net_sales', 'complete_net_sales', ...self::COST_KEYS, 'contribution_profit', 'expected_payout'] as $k) $cols[] = "COALESCE(SUM(ds.$k),0) $k";
            $p = [$f->from, $f->to];
            $sql = "SELECT $gx k, " . implode(', ', $cols) . " FROM daily_summary ds" . ($group === 'marketplace' ? ' JOIN stores s ON s.id=ds.store_id' : '')
                . " WHERE ds.day BETWEEN ? AND ?" . $f->storeSql('ds.store_id', $p) . ($group !== 'none' ? ' GROUP BY k ORDER BY k' : '');
            $rows = $db->all($sql, $p);
            // tahmini sipariş sayısı özet tabloda yok → order_profit (ix_op_date / ix_op_store)
            $ep = [$f->from, $f->to];
            $egx = match ($group) { 'none' => "''", 'store' => 'op.store_id', 'marketplace' => 's.marketplace', default => self::periodExpr('op.order_date', $group) };
            $est = $db->all("SELECT $egx k, COUNT(*) n FROM order_profit op" . ($group === 'marketplace' ? ' JOIN stores s ON s.id=op.store_id' : '')
                . " WHERE op.is_current=1 AND op.order_date >= ? AND op.order_date < DATE_ADD(?, INTERVAL 1 DAY) AND op.status='ESTIMATED'" . $f->storeSql('op.store_id', $ep)
                . ($group !== 'none' ? ' GROUP BY k' : ''), $ep);
            $estMap = [];
            foreach ($est as $e) $estMap[(string)$e['k']] = (int)$e['n'];
            foreach ($rows as &$r) $r['estimated_orders'] = $estMap[(string)$r['k']] ?? 0;
            unset($r);
        } else {
            $gx = match ($group) {
                'none' => "''", 'store' => 'olp.store_id', 'marketplace' => 's.marketplace', 'category' => "COALESCE(p.category,'')", 'brand' => "COALESCE(p.brand,'')",
                'product' => 'COALESCE(olp.product_id,0)', default => self::periodExpr('olp.order_date', $group),
            };
            $ok = "olp.status<>'INCOMPLETE'";
            $cols = ["COUNT(DISTINCT olp.order_id) orders", "COUNT(DISTINCT IF(olp.status='INCOMPLETE', olp.order_id, NULL)) incomplete_orders",
                "COUNT(DISTINCT IF($ok AND olp.contribution_profit < 0, olp.order_id, NULL)) loss_orders",
                "COUNT(DISTINCT IF(olp.status='ESTIMATED', olp.order_id, NULL)) estimated_orders",
                "COALESCE(SUM(olp.kept_qty),0) units_sold", "COALESCE(SUM(olp.returned_qty),0) units_returned",
                "COALESCE(SUM(ol.unit_price * ol.qty),0) gross_sales", "COALESCE(SUM(olp.sales_incl_vat),0) sales_incl_vat", "COALESCE(SUM(olp.net_sales),0) net_sales",
                "COALESCE(SUM(IF($ok, olp.net_sales, 0)),0) complete_net_sales"];
            foreach ([...self::COST_KEYS, 'contribution_profit'] as $k) $cols[] = "COALESCE(SUM(IF($ok, COALESCE(olp.$k,0), 0)),0) $k";
            $cols[] = 'NULL expected_payout';
            if ($group === 'product') array_push($cols, 'MAX(p.sku) sku', 'MAX(p.barcode) barcode', 'MAX(p.name) name', 'MAX(p.brand) brand', 'MAX(p.category) category',
                'COUNT(DISTINCT IF(olp.product_cost IS NULL AND olp.kept_qty > 0, olp.order_line_id, NULL)) missing_cost_lines');
            $p = [$f->from, $f->to];
            $sql = "SELECT $gx k, " . implode(', ', $cols) . " FROM order_line_profit olp JOIN order_lines ol ON ol.id=olp.order_line_id LEFT JOIN products p ON p.id=olp.product_id"
                . ($group === 'marketplace' ? ' JOIN stores s ON s.id=olp.store_id' : '')
                . " WHERE olp.order_date >= ? AND olp.order_date < DATE_ADD(?, INTERVAL 1 DAY)" . $f->storeSql('olp.store_id', $p) . $f->productSql('p', 'olp.product_id', $p, !empty($opt['q']))
                . ($group !== 'none' ? ' GROUP BY k' : '');
            if ($group === 'product' && isset($opt['having'])) {
                $sql .= ' HAVING ' . (['loss' => 'contribution_profit < 0', 'profit' => 'contribution_profit > 0'][$opt['having']] ?? throw new InvalidArgumentException('having'));
            }
            if ($group !== 'none') $sql .= ' ORDER BY ' . (['profit_desc' => 'contribution_profit DESC, k', 'profit_asc' => 'contribution_profit ASC, k'][$opt['order'] ?? ''] ?? 'k');
            if (isset($opt['limit'])) $sql .= ' LIMIT ' . max(1, (int)$opt['limit']);
            $rows = $db->all($sql, $p);
        }
        $out = [];
        foreach ($rows as $r) {
            foreach (self::SUM_KEYS as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            if (isset($r['missing_cost_lines'])) $r['missing_cost_lines'] = (int)$r['missing_cost_lines'];
            $r['source'] = $line ? 'order_line_profit' : 'daily_summary';
            $out[(string)$r['k']] = $r;
        }
        if ($group === 'none' && !$out) $out[''] = array_fill_keys(self::SUM_KEYS, 0) + ['k' => '', 'source' => $line ? 'order_line_profit' : 'daily_summary'];
        if ($group === 'none' && $line) $out['']['expected_payout'] = null;
        return $out;
    }

    /** Tek satır toplam. */
    public static function totals(Filters $f): array { return self::sales($f, 'none')['']; }

    /**
     * Genel giderler (KDV hariç, expense_date dönemde, silinmemiş). Ürün seviyesinde filtrede null (gider ürüne bağlanamaz).
     * Mağaza/pazaryeri filtresinde yalnız o mağazaya bağlı giderler (firma geneli gider dahil edilmez).
     * @return array<string,int>|null
     */
    public static function operatingExpenses(Filters $f, string $group = 'none'): ?array
    {
        if ($f->productLevel()) return null;
        $gx = match ($group) { 'none' => "''", 'store' => 'COALESCE(e.store_id,0)', 'marketplace' => "COALESCE(s.marketplace,'')", default => self::periodExpr('e.expense_date', $group) };
        $p = [$f->from, $f->to];
        $rows = Database::tenant()->all("SELECT $gx k, COALESCE(SUM(e.amount),0) a FROM expenses e" . ($group === 'marketplace' ? ' LEFT JOIN stores s ON s.id=e.store_id' : '')
            . " WHERE e.expense_date BETWEEN ? AND ? AND e.deleted_at IS NULL" . $f->storeSql('e.store_id', $p) . ($group !== 'none' ? ' GROUP BY k' : ''), $p);
        return self::kv($rows, $group);
    }

    /**
     * Reklam harcamaları (ad_spends) toplamı — girilen tutar. Ürün filtresinde null.
     * @return array<string,int>|null
     */
    public static function adSpends(Filters $f, string $group = 'none'): ?array
    {
        if ($f->productLevel()) return null;
        $gx = match ($group) { 'none' => "''", 'store' => 'COALESCE(a.store_id,0)', 'marketplace' => "COALESCE(s.marketplace,'')", default => self::periodExpr('a.spend_date', $group) };
        $p = [$f->from, $f->to];
        $rows = Database::tenant()->all("SELECT $gx k, COALESCE(SUM(a.amount),0) a FROM ad_spends a" . ($group === 'marketplace' ? ' LEFT JOIN stores s ON s.id=a.store_id' : '')
            . " WHERE a.spend_date BETWEEN ? AND ?" . $f->storeSql('a.store_id', $p) . ($group !== 'none' ? ' GROUP BY k' : ''), $p);
        return self::kv($rows, $group);
    }

    /**
     * Dağıtılamayan reklam: sipariş kârına yansımamış ad_spends. ProfitService::allocateAdsForDay ile aynı kural:
     *  - store_id NULL harcama hiçbir siparişe dağıtılmaz;
     *  - (mağaza, gün[, ürün]) için ağırlığı pozitif (kalan adet > 0 ve satıcı geliri > 0) kalem yoksa dağıtılmaz.
     * INCOMPLETE siparişlere dağıtılmış reklam, o siparişlerle birlikte kâr toplamı dışında kalır (veri kalitesi notunda belirtilir).
     * @return array<string,int>|null
     */
    public static function unallocatedAds(Filters $f, string $group = 'none'): ?array
    {
        if ($f->productLevel()) return null;
        $gx = match ($group) { 'none' => "''", 'store' => 'COALESCE(a.store_id,0)', 'marketplace' => "COALESCE(s.marketplace,'')", default => self::periodExpr('a.spend_date', $group) };
        $p = [$f->from, $f->to];
        $rows = Database::tenant()->all("SELECT $gx k, COALESCE(SUM(a.amount),0) a FROM ad_spends a" . ($group === 'marketplace' ? ' LEFT JOIN stores s ON s.id=a.store_id' : '')
            . " WHERE a.spend_date BETWEEN ? AND ?" . $f->storeSql('a.store_id', $p) . "
              AND (a.store_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM orders o JOIN order_lines l ON l.order_id=o.id
                 WHERE o.store_id=a.store_id AND o.order_date >= a.spend_date AND o.order_date < DATE_ADD(a.spend_date, INTERVAL 1 DAY)
                   AND (a.product_id IS NULL OR l.product_id=a.product_id)
                   AND l.qty - l.cancelled_qty - l.returned_qty > 0 AND l.unit_price * l.qty - l.seller_discount > 0))"
            . ($group !== 'none' ? ' GROUP BY k' : ''), $p);
        return self::kv($rows, $group);
    }

    /** Bekleyen hakediş (kesin): ödenmemiş, vadesi bugün ya da sonrası, PAYMENT dışı hareketler. Anlık görüntü (dönemden bağımsız). */
    public static function pendingPayouts(Filters $f, ?string $today = null): int
    {
        $p = [$today ?? date('Y-m-d')];
        return (int)Database::tenant()->val("SELECT COALESCE(SUM(t.amount),0) FROM fin_transactions t WHERE t.due_date >= ? AND t.is_paid=0 AND t.type NOT IN ('PAYMENT','INFO')" . $f->storeSql('t.store_id', $p), $p);
    }

    /** Tahmini bekleyen hakediş: dönemdeki, hiç finans hareketi eşleşmemiş siparişlerin order_profit.expected_payout toplamı. */
    public static function estimatedPendingPayouts(Filters $f): int
    {
        $p = [$f->from, $f->to];
        return (int)Database::tenant()->val("SELECT COALESCE(SUM(op.expected_payout),0) FROM order_profit op
            WHERE op.is_current=1 AND op.order_date >= ? AND op.order_date < DATE_ADD(?, INTERVAL 1 DAY)" . $f->storeSql('op.store_id', $p) . "
              AND NOT EXISTS (SELECT 1 FROM fin_transactions t WHERE t.order_id=op.order_id)", $p);
    }

    /**
     * Gerçekleşen ödemeler (nakit, kesin): payouts (payment_date dönemde) + payouts tablosunda karşılığı olmayan PAYMENT hareketleri (tx_date dönemde).
     * @return array<string,int> dönem gruplamalı
     */
    public static function receivedPayouts(Filters $f, string $group = 'none'): array
    {
        $db = Database::tenant();
        $g1 = $group === 'none' ? "''" : self::periodExpr('po.payment_date', $group);
        $g2 = $group === 'none' ? "''" : self::periodExpr('t.tx_date', $group);
        $p = [$f->from, $f->to];
        $a = $db->all("SELECT $g1 k, COALESCE(SUM(po.amount),0) a, COUNT(*) n FROM payouts po WHERE po.payment_date BETWEEN ? AND ?" . $f->storeSql('po.store_id', $p) . ($group !== 'none' ? ' GROUP BY k' : ''), $p);
        $p = [$f->from, $f->to];
        $b = $db->all("SELECT $g2 k, COALESCE(SUM(t.amount),0) a, COUNT(*) n FROM fin_transactions t WHERE t.type='PAYMENT' AND t.tx_date >= ? AND t.tx_date < DATE_ADD(?, INTERVAL 1 DAY)"
            . $f->storeSql('t.store_id', $p) . " AND NOT EXISTS (SELECT 1 FROM payouts x WHERE x.store_id=t.store_id AND x.payment_ref=t.payment_ref)" . ($group !== 'none' ? ' GROUP BY k' : ''), $p);
        $out = $group === 'none' ? ['' => 0] : [];
        foreach ([...$a, ...$b] as $r) $out[(string)$r['k']] = ($out[(string)$r['k']] ?? 0) + (int)$r['a'];
        return $out;
    }

    /** Dönemde satılan ama maliyeti eksik ürün sayısı. */
    public static function missingCostProducts(Filters $f): int
    {
        $p = [$f->from, $f->to];
        return (int)Database::tenant()->val("SELECT COUNT(DISTINCT olp.product_id) FROM order_line_profit olp LEFT JOIN products p ON p.id=olp.product_id
            WHERE olp.order_date >= ? AND olp.order_date < DATE_ADD(?, INTERVAL 1 DAY) AND olp.product_id IS NOT NULL AND olp.product_cost IS NULL"
            . $f->storeSql('olp.store_id', $p) . $f->productSql('p', 'olp.product_id', $p), $p);
    }

    /**
     * Ana KPI seti (tam sayı kuruş / baz puan / adet). $snapshot=false → anlık hakediş alanları null (karşılaştırma dönemi için).
     */
    public static function kpis(Filters $f, bool $snapshot = true): array
    {
        $t = self::totals($f);
        $opex = self::operatingExpenses($f);
        $unalloc = self::unallocatedAds($f);
        $completeOrders = $t['orders'] - $t['incomplete_orders'];
        $k = [
            'gross_sales' => $t['gross_sales'], 'sales_incl_vat' => $t['sales_incl_vat'], 'net_sales' => $t['net_sales'], 'complete_net_sales' => $t['complete_net_sales'],
            'orders' => $t['orders'], 'units_sold' => $t['units_sold'], 'units_returned' => $t['units_returned'],
        ];
        foreach (self::COST_KEYS as $c) $k[$c] = $t[$c];
        $k['total_cost'] = array_sum(array_map(fn($c) => $t[$c], self::COST_KEYS));
        $k['contribution_profit'] = $t['contribution_profit'];
        $k['operating_expenses'] = $opex === null ? null : ($opex[''] ?? 0);
        $k['unallocated_ad_cost'] = $unalloc === null ? null : ($unalloc[''] ?? 0);
        $k['operating_profit'] = $k['operating_expenses'] === null ? null : $t['contribution_profit'] - $k['operating_expenses'] - $k['unallocated_ad_cost'];
        $k['margin_pct'] = Money::ratioBp($t['contribution_profit'], $t['complete_net_sales']);
        $k['operating_margin_pct'] = $k['operating_profit'] === null ? null : Money::ratioBp($k['operating_profit'], $t['complete_net_sales']);
        $k['pending_payouts'] = $snapshot ? self::pendingPayouts($f) : null;
        $k['pending_payouts_estimated'] = $snapshot ? self::estimatedPendingPayouts($f) : null;
        $k['received_payouts'] = self::receivedPayouts($f)[''] ?? 0;
        $k['avg_basket'] = $t['orders'] > 0 ? Money::mulDiv($t['sales_incl_vat'], 1, $t['orders']) : null;
        $k['profit_per_order'] = $completeOrders > 0 ? Money::mulDiv($t['contribution_profit'], 1, $completeOrders) : null;
        $k['return_rate_pct'] = Money::ratioBp($t['units_returned'], $t['units_sold'] + $t['units_returned']);
        $k['loss_orders'] = $t['loss_orders'];
        $k['missing_cost_products'] = self::missingCostProducts($f);
        $k['incomplete_orders'] = $t['incomplete_orders'];
        $k['estimated_orders'] = $t['estimated_orders'];
        return $k;
    }

    private static function kv(array $rows, string $group): array
    {
        $out = $group === 'none' ? ['' => 0] : [];
        foreach ($rows as $r) $out[(string)$r['k']] = (int)$r['a'];
        return $out;
    }
}
