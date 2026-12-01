<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\Db\Database;
use Profit360\Core\Money;
use Profit360\Modules\ProfitEngine\ProfitEngine;

/**
 * Rapor tanımları kaydı. Her tanım:
 *   key, name, group, description, feature (reports_basic | reports_advanced),
 *   columns: [{key,label,type: money|pct|int|text|date, sum?: bool}]  (sum: toplam satırına girer; money/int için varsayılan true)
 *   derive:  [kolon => ['pct'|'div', pay, payda]]  satır ve toplamda yeniden hesaplanan oranlar (pct → baz puan, div → kuruş)
 *   chart:   {type, x, y:[...]}
 *   granularity: dönemli raporlarda varsayılan (day|week|month) ya da null
 *   notes:   tanıma özgü sabit notlar
 *   query:   fn(Filters $f, array $opt): array  — satırlar tam sayı kuruş / baz puan / adet olarak; $opt: limit, granularity, compare(Filters), stores
 */
final class ReportRegistry
{
    public const BASIC = ['sales_daily', 'sales_weekly', 'sales_monthly', 'order_profit', 'product_profit', 'loss_products', 'marketplace_performance'];

    private static ?array $defs = null;

    public static function all(): array { return self::$defs ??= self::build(); }
    public static function get(string $key): ?array { return self::all()[$key] ?? null; }

    private static function c(string $key, string $label, string $type = 'money', ?bool $sum = null): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'sum' => $sum ?? in_array($type, ['money', 'int'], true)];
    }

    /** Satış/kâr kolonları (Metrics satırından). */
    private static function salesCols(): array
    {
        return [
            self::c('orders', 'Sipariş', 'int'), self::c('units_sold', 'Satılan adet', 'int'),
            self::c('gross_sales', 'Brüt ciro'), self::c('sales_incl_vat', 'Satış tutarı (KDV dahil)'), self::c('net_sales', 'Net satış (KDV hariç)'),
            self::c('complete_net_sales', 'Kâra dahil net satış'),
            self::c('product_cost', 'Ürün maliyeti'), self::c('commission', 'Komisyon'), self::c('shipping', 'Kargo'), self::c('ad_cost', 'Reklam'),
            self::c('return_cost', 'İade maliyeti'), self::c('other_costs', 'Diğer giderler'),
            self::c('contribution_profit', 'Katkı kârı'), self::c('margin_pct', 'Katkı marjı %', 'pct'),
        ];
    }

    private static function salesRow(array $r): array
    {
        $x = [];
        foreach (['orders', 'incomplete_orders', 'units_sold', 'units_returned', 'gross_sales', 'sales_incl_vat', 'net_sales', 'complete_net_sales', 'product_cost', 'commission',
            'shipping', 'ad_cost', 'return_cost', 'contribution_profit'] as $k) $x[$k] = $r[$k];
        $x['other_costs'] = $r['service_fee'] + $r['packaging'] + $r['other_direct'];
        $x['units_total'] = $r['units_sold'] + $r['units_returned'];
        $x['complete_orders'] = $r['orders'] - $r['incomplete_orders'];
        return $x;
    }

    private const MARGIN = ['margin_pct' => ['pct', 'contribution_profit', 'complete_net_sales']];

    private static function periodReport(string $key, string $name, string $g, string $desc): array
    {
        return [
            'key' => $key, 'name' => $name, 'group' => 'Satış', 'description' => $desc, 'granularity' => $g, 'fixed_granularity' => true,
            'columns' => [self::c('period', $g === 'day' ? 'Tarih' : ($g === 'week' ? 'Hafta (pazartesi)' : 'Ay'), 'date'), ...self::salesCols()],
            'derive' => self::MARGIN, 'chart' => ['type' => 'line', 'x' => 'period', 'y' => ['net_sales', 'contribution_profit']],
            'query' => function (Filters $f, array $o) use ($g) {
                $rows = [];
                foreach (Metrics::sales($f, $g) as $k => $r) $rows[] = ['period' => $k] + self::salesRow($r);
                return $rows;
            },
        ];
    }

    /** Ürün bazlı satırlar (order_line_profit ⨝ products). */
    private static function productRows(Filters $f, array $o): array
    {
        $rows = [];
        foreach (Metrics::sales($f, 'product', ['q' => true]) as $k => $r) {
            $rows[] = ['product_id' => (int)$k ?: null, 'sku' => $r['sku'] ?? null, 'name' => (int)$k ? ($r['name'] ?? '') : 'Eşleşmemiş ürünler',
                'brand' => $r['brand'] ?? null, 'category' => $r['category'] ?? null, 'missing_cost_lines' => $r['missing_cost_lines'] ?? 0] + self::salesRow($r);
        }
        return $rows;
    }

    private static function productCols(): array
    {
        return [self::c('sku', 'SKU', 'text'), self::c('name', 'Ürün', 'text'), self::c('brand', 'Marka', 'text'), self::c('category', 'Kategori', 'text'),
            self::c('orders', 'Sipariş', 'int'), self::c('units_sold', 'Satılan adet', 'int'), self::c('units_returned', 'İade adet', 'int'),
            self::c('net_sales', 'Net satış (KDV hariç)'), self::c('complete_net_sales', 'Kâra dahil net satış'), self::c('product_cost', 'Ürün maliyeti'),
            self::c('commission', 'Komisyon'), self::c('shipping', 'Kargo'), self::c('ad_cost', 'Reklam'), self::c('return_cost', 'İade maliyeti'),
            self::c('other_costs', 'Diğer giderler'), self::c('contribution_profit', 'Katkı kârı'), self::c('margin_pct', 'Katkı marjı %', 'pct')];
    }

    /** Gruplu performans raporu (pazaryeri / mağaza / kategori / marka). */
    private static function groupReport(string $key, string $name, string $by, string $labelCol, string $desc): array
    {
        $cols = [self::c('label', $labelCol, 'text')];
        if ($by === 'store') $cols[] = self::c('marketplace_label', 'Pazaryeri', 'text');
        array_push($cols, self::c('orders', 'Sipariş', 'int'), self::c('units_sold', 'Satılan adet', 'int'), self::c('net_sales', 'Net satış (KDV hariç)'),
            self::c('complete_net_sales', 'Kâra dahil net satış'), self::c('product_cost', 'Ürün maliyeti'), self::c('commission', 'Komisyon'),
            self::c('commission_rate_pct', 'Efektif komisyon %', 'pct'), self::c('shipping', 'Kargo'), self::c('ad_cost', 'Reklam'), self::c('return_cost', 'İade maliyeti'),
            self::c('other_costs', 'Diğer giderler'), self::c('contribution_profit', 'Katkı kârı'), self::c('margin_pct', 'Katkı marjı %', 'pct'),
            self::c('return_rate_pct', 'İade oranı %', 'pct'));
        return [
            'key' => $key, 'name' => $name, 'group' => 'Performans', 'description' => $desc,
            'columns' => $cols,
            'derive' => self::MARGIN + ['commission_rate_pct' => ['pct', 'commission', 'complete_net_sales'], 'return_rate_pct' => ['pct', 'units_returned', 'units_total']],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => ['net_sales', 'contribution_profit']],
            'query' => function (Filters $f, array $o) use ($by) {
                $rows = [];
                foreach (Metrics::sales($f, $by) as $k => $r) {
                    $label = match ($by) {
                        'marketplace' => DataQuality::marketplaceLabel($k),
                        'store' => $o['stores'][(int)$k]['name'] ?? ('Mağaza #' . $k),
                        'category' => $k === '' ? 'Kategorisiz' : $k,
                        'brand' => $k === '' ? 'Markasız' : $k,
                    };
                    $row = ['key' => $k, 'label' => $label];
                    if ($by === 'store') $row['marketplace_label'] = DataQuality::marketplaceLabel($o['stores'][(int)$k]['marketplace'] ?? null);
                    $rows[] = $row + self::salesRow($r);
                }
                usort($rows, fn($a, $b) => $b['net_sales'] <=> $a['net_sales']);
                return $rows;
            },
        ];
    }

    /** Dönem anahtarlarını birleştirir (farklı kaynaklar). */
    private static function periodKeys(array ...$maps): array
    {
        $keys = [];
        foreach ($maps as $m) foreach (array_keys($m ?? []) as $k) $keys[(string)$k] = true;
        $keys = array_keys($keys); sort($keys);
        return $keys;
    }

    private static function build(): array
    {
        $d = [];
        $d['sales_daily'] = self::periodReport('sales_daily', 'Günlük satış ve kâr', 'day', 'Gün bazında ciro, giderler ve katkı kârı.');
        $d['sales_weekly'] = self::periodReport('sales_weekly', 'Haftalık satış ve kâr', 'week', 'Hafta bazında (pazartesi başlangıçlı) ciro, giderler ve katkı kârı.');
        $d['sales_monthly'] = self::periodReport('sales_monthly', 'Aylık satış ve kâr', 'month', 'Ay bazında ciro, giderler ve katkı kârı.');

        $d['order_profit'] = [
            'key' => 'order_profit', 'name' => 'Sipariş kârlılığı', 'group' => 'Kârlılık', 'description' => 'Her siparişin güncel kâr hesabı ve durumu (Tahmini / Kesinleşmiş / Mutabakatı tamamlanmış / Eksik verili).',
            'columns' => [self::c('order_number', 'Sipariş no', 'text'), self::c('order_date', 'Tarih', 'date'), self::c('marketplace_label', 'Pazaryeri', 'text'),
                self::c('store_name', 'Mağaza', 'text'), self::c('status_label', 'Kâr durumu', 'text'),
                self::c('sales_incl_vat', 'Satış tutarı (KDV dahil)'), self::c('net_sales', 'Net satış (KDV hariç)'), self::c('product_cost', 'Ürün maliyeti'),
                self::c('commission', 'Komisyon'), self::c('shipping', 'Kargo'), self::c('ad_cost', 'Reklam'), self::c('return_cost', 'İade maliyeti'),
                self::c('other_costs', 'Diğer giderler'), self::c('contribution_profit', 'Katkı kârı'), self::c('margin_pct', 'Katkı marjı %', 'pct')],
            'derive' => self::MARGIN,
            'chart' => ['type' => 'bar', 'x' => 'order_number', 'y' => ['contribution_profit']],
            'notes' => ['Eksik verili siparişlerde maliyet ve kâr alanları boş bırakılır (0 kabul edilmez); satış tutarları toplamda yer alır.',
                'Ürün filtresinde siparişin tamamı (tüm kalemleri) gösterilir.'],
            'query' => function (Filters $f, array $o) {
                $p = [$f->from, $f->to];
                $sql = "SELECT op.order_id, o.order_number, op.order_date, op.store_id, o.marketplace, op.status, op.sales_incl_vat, op.net_sales, op.product_cost, op.commission,
                        op.shipping, op.ad_cost, op.return_cost, op.service_fee + op.packaging + op.other_direct other_costs, op.contribution_profit
                    FROM order_profit op JOIN orders o ON o.id=op.order_id
                    WHERE op.is_current=1 AND op.order_date >= ? AND op.order_date < DATE_ADD(?, INTERVAL 1 DAY)" . $f->storeSql('op.store_id', $p);
                if ($f->productLevel()) {
                    $pp = [];
                    $sql .= " AND op.order_id IN (SELECT olp.order_id FROM order_line_profit olp LEFT JOIN products p ON p.id=olp.product_id
                        WHERE olp.order_date >= ? AND olp.order_date < DATE_ADD(?, INTERVAL 1 DAY)" . $f->productSql('p', 'olp.product_id', $pp) . ")";
                    array_push($p, $f->from, $f->to, ...$pp);
                }
                if ($f->q !== null) { $sql .= " AND o.order_number LIKE ?"; $p[] = '%' . addcslashes($f->q, '%_\\') . '%'; }
                $sql .= " ORDER BY op.order_date DESC, op.order_id DESC LIMIT " . (int)$o['limit'];
                $rows = [];
                foreach (Database::tenant()->all($sql, $p) as $r) {
                    $inc = $r['status'] === ProfitEngine::INCOMPLETE;
                    $row = ['order_id' => (int)$r['order_id'], 'order_number' => $r['order_number'], 'order_date' => substr((string)$r['order_date'], 0, 10),
                        'marketplace_label' => DataQuality::marketplaceLabel($r['marketplace']), 'store_name' => $o['stores'][(int)$r['store_id']]['name'] ?? null,
                        'profit_status' => $r['status'], 'status_label' => ProfitEngine::STATUS_LABELS[$r['status']] ?? $r['status'],
                        'sales_incl_vat' => (int)$r['sales_incl_vat'], 'net_sales' => (int)$r['net_sales'], 'complete_net_sales' => $inc ? null : (int)$r['net_sales']];
                    foreach (['product_cost', 'commission', 'shipping', 'ad_cost', 'return_cost', 'other_costs', 'contribution_profit'] as $k)
                        $row[$k] = $inc || $r[$k] === null ? null : (int)$r[$k];
                    $rows[] = $row;
                }
                return $rows;
            },
        ];

        $d['product_profit'] = [
            'key' => 'product_profit', 'name' => 'Ürün kârlılığı', 'group' => 'Kârlılık', 'description' => 'Ürün bazında satış, gider ve katkı kârı (sipariş tarihindeki maliyet sürümüyle).',
            'columns' => self::productCols(), 'derive' => self::MARGIN,
            'chart' => ['type' => 'bar', 'x' => 'name', 'y' => ['contribution_profit']],
            'notes' => ['Bir sipariş birden fazla ürün içerebildiği için sipariş sayılarının toplamı benzersiz sipariş sayısından büyük olabilir.'],
            'query' => function (Filters $f, array $o) {
                $rows = self::productRows($f, $o);
                usort($rows, fn($a, $b) => $b['contribution_profit'] <=> $a['contribution_profit']);
                return $rows;
            },
        ];

        $d['loss_products'] = [
            'key' => 'loss_products', 'name' => 'Zarar eden ürünler', 'group' => 'Kârlılık', 'description' => 'Seçilen dönemde katkı kârı negatif olan ürünler (en çok zarar edenden başlayarak).',
            'columns' => self::productCols(), 'derive' => self::MARGIN,
            'chart' => ['type' => 'bar', 'x' => 'name', 'y' => ['contribution_profit']],
            'notes' => ['Eksik verili siparişler zarar hesabına dahil edilmez.'],
            'query' => function (Filters $f, array $o) {
                $rows = array_values(array_filter(self::productRows($f, $o), fn($r) => $r['contribution_profit'] < 0));
                usort($rows, fn($a, $b) => $a['contribution_profit'] <=> $b['contribution_profit']);
                return $rows;
            },
        ];

        $d['marketplace_performance'] = self::groupReport('marketplace_performance', 'Pazaryeri performansı', 'marketplace', 'Pazaryeri', 'Pazaryerlerinin satış, komisyon ve kârlılık karşılaştırması.');
        $d['store_comparison'] = self::groupReport('store_comparison', 'Mağaza karşılaştırması', 'store', 'Mağaza', 'Mağazaların satış ve kârlılık karşılaştırması.');
        $d['category_performance'] = self::groupReport('category_performance', 'Kategori performansı', 'category', 'Kategori', 'Ürün kategorilerine göre satış ve kârlılık.');
        $d['brand_performance'] = self::groupReport('brand_performance', 'Marka performansı', 'brand', 'Marka', 'Markalara göre satış ve kârlılık.');

        $d['commissions'] = [
            'key' => 'commissions', 'name' => 'Komisyon analizi', 'group' => 'Giderler', 'description' => 'Mağaza bazında ödenen komisyon ve efektif komisyon oranı (KDV hariç).',
            'columns' => [self::c('store_name', 'Mağaza', 'text'), self::c('marketplace_label', 'Pazaryeri', 'text'), self::c('orders', 'Sipariş', 'int'),
                self::c('complete_net_sales', 'Kâra dahil net satış'), self::c('commission', 'Komisyon (KDV hariç)'), self::c('commission_rate_pct', 'Efektif komisyon %', 'pct')],
            'derive' => ['commission_rate_pct' => ['pct', 'commission', 'complete_net_sales']],
            'chart' => ['type' => 'bar', 'x' => 'store_name', 'y' => ['commission']],
            'notes' => ['Komisyon ve oran yalnız eksik verisiz siparişlerden hesaplanır.'],
            'query' => function (Filters $f, array $o) {
                $rows = [];
                foreach (Metrics::sales($f, 'store') as $k => $r) $rows[] = ['store_id' => (int)$k, 'store_name' => $o['stores'][(int)$k]['name'] ?? ('Mağaza #' . $k),
                    'marketplace_label' => DataQuality::marketplaceLabel($o['stores'][(int)$k]['marketplace'] ?? null), 'orders' => $r['orders'],
                    'complete_net_sales' => $r['complete_net_sales'], 'commission' => $r['commission']];
                return $rows;
            },
        ];

        $d['shipping_costs'] = [
            'key' => 'shipping_costs', 'name' => 'Kargo giderleri', 'group' => 'Giderler', 'description' => 'Dönem bazında kargo gideri, sipariş başı kargo ve satışa oranı.', 'granularity' => 'month',
            'columns' => [self::c('period', 'Dönem', 'date'), self::c('complete_orders', 'Sipariş (kâra dahil)', 'int'), self::c('shipping', 'Kargo (KDV hariç)'),
                self::c('shipping_per_order', 'Sipariş başı kargo', 'money', false), self::c('complete_net_sales', 'Kâra dahil net satış'), self::c('shipping_share_pct', 'Kargo / satış %', 'pct')],
            'derive' => ['shipping_per_order' => ['div', 'shipping', 'complete_orders'], 'shipping_share_pct' => ['pct', 'shipping', 'complete_net_sales']],
            'chart' => ['type' => 'line', 'x' => 'period', 'y' => ['shipping']],
            'query' => function (Filters $f, array $o) {
                $rows = [];
                foreach (Metrics::sales($f, $o['granularity']) as $k => $r) $rows[] = ['period' => $k, 'complete_orders' => $r['orders'] - $r['incomplete_orders'],
                    'shipping' => $r['shipping'], 'complete_net_sales' => $r['complete_net_sales']];
                return $rows;
            },
        ];

        $d['returns'] = [
            'key' => 'returns', 'name' => 'İadeler', 'group' => 'Giderler', 'description' => 'Ürün bazında iade adedi, iade oranı ve iade maliyeti.',
            'columns' => [self::c('sku', 'SKU', 'text'), self::c('name', 'Ürün', 'text'), self::c('units_sold', 'Satılan adet', 'int'), self::c('units_returned', 'İade adet', 'int'),
                self::c('return_rate_pct', 'İade oranı %', 'pct'), self::c('return_cost', 'İade maliyeti (KDV hariç)'), self::c('net_sales', 'Net satış (KDV hariç)')],
            'derive' => ['return_rate_pct' => ['pct', 'units_returned', 'units_total']],
            'chart' => ['type' => 'bar', 'x' => 'name', 'y' => ['units_returned']],
            'notes' => ['İade maliyeti: iade kargosu, iade işlem maliyeti ve yeniden satılamayan ürünün maliyeti.'],
            'query' => function (Filters $f, array $o) {
                $rows = array_values(array_filter(self::productRows($f, $o), fn($r) => $r['units_returned'] > 0));
                usort($rows, fn($a, $b) => $b['units_returned'] <=> $a['units_returned']);
                return $rows;
            },
        ];

        $d['return_loss'] = [
            'key' => 'return_loss', 'name' => 'İade zarar analizi', 'group' => 'Giderler',
            'description' => 'Ürün bazında iadenin size gerçek maliyeti: iade kargosu ve işlem, yeniden satılamayan ürün ve iade edilen siparişin boşa giden gönderi kargosu.',
            'columns' => [self::c('sku', 'SKU', 'text'), self::c('name', 'Ürün', 'text'), self::c('units_sold', 'Satılan adet', 'int'), self::c('units_returned', 'İade adet', 'int'),
                self::c('return_rate_pct', 'İade oranı %', 'pct'), self::c('return_shipping', 'İade kargosu ve işlem (KDV hariç)'), self::c('writeoff', 'Satılamayan ürün kaybı'),
                self::c('lost_outbound_shipping', 'Boşa giden gönderi kargosu'), self::c('total_loss', 'Toplam iade zararı'), self::c('loss_per_return', 'İade başı zarar', 'money', false)],
            'derive' => ['return_rate_pct' => ['pct', 'units_returned', 'units_total'], 'loss_per_return' => ['div', 'total_loss', 'units_returned']],
            'chart' => ['type' => 'bar', 'x' => 'name', 'y' => ['return_shipping', 'writeoff', 'lost_outbound_shipping']],
            'notes' => ['İade kargosu ve işlem: kargo faturasındaki gerçek iade kargosu (yoksa kural tahmini) ve iade işlem maliyeti.',
                'Satılamayan ürün kaybı: yeniden satılamaz işaretli iadelerde ürün maliyeti.',
                'Boşa giden gönderi kargosu: iade edilen adetlerin, siparişin ilk gönderisinde ödenen kargodan payı (ayrıca katkı kârında "Kargo" içinde yer alır; burada iadenin gerçek etkisini görmek için gösterilir).',
                'Maliyeti eksik (Eksik verili) siparişler dahil değildir.'],
            'query' => function (Filters $f, array $o) {
                $db = Database::tenant();
                $p = [$f->from, $f->to];
                $rows = $db->all("SELECT olp.product_id, p.sku, COALESCE(p.name, 'Eşleşmemiş ürünler') name, SUM(olp.kept_qty) sold, SUM(olp.returned_qty) ret, SUM(olp.return_cost) rc,
                        SUM(ROUND(olp.shipping * olp.returned_qty / NULLIF(olp.qty - olp.cancelled_qty, 0))) lost, GROUP_CONCAT(DISTINCT IF(olp.returned_qty > 0, olp.order_id, NULL)) oids
                    FROM order_line_profit olp LEFT JOIN products p ON p.id=olp.product_id
                    WHERE olp.order_date >= ? AND olp.order_date < DATE_ADD(?, INTERVAL 1 DAY) AND olp.status <> 'INCOMPLETE'" . $f->storeSql('olp.store_id', $p) . $f->productSql('p', 'olp.product_id', $p, true) . "
                    GROUP BY olp.product_id, p.sku, p.name HAVING ret > 0", $p);
                // satılamayan ürün payı hesap izinden (motorun yazdığı "yeniden satılamaz" kalemleri, satır bazında)
                $oids = []; foreach ($rows as $r) foreach (explode(',', (string)$r['oids']) as $x) if ($x !== '') $oids[(int)$x] = true;
                $wo = [];
                foreach (array_chunk(array_keys($oids), 500) as $ch) {
                    $lp = [];
                    foreach ($db->all("SELECT order_line_id, product_id FROM order_line_profit WHERE order_id IN (" . implode(',', $ch) . ")") as $l) $lp[(int)$l['order_line_id']] = (int)$l['product_id'];
                    foreach ($db->all("SELECT trace FROM order_profit WHERE is_current=1 AND order_id IN (" . implode(',', $ch) . ")") as $t)
                        foreach (json_decode((string)$t['trace'], true) ?: [] as $e)
                            if (($e['component'] ?? '') === 'return_cost' && ($e['basis'] ?? '') === 'rule' && isset($e['line_id']) && str_contains((string)($e['note'] ?? ''), 'satılamaz'))
                                $wo[$lp[(int)$e['line_id']] ?? 0] = ($wo[$lp[(int)$e['line_id']] ?? 0] ?? 0) + (int)$e['amount'];
                }
                $out = [];
                foreach ($rows as $r) {
                    $pid = (int)$r['product_id']; $w = min((int)$r['rc'], $wo[$pid] ?? 0);
                    $out[] = ['product_id' => $pid ?: null, 'sku' => $r['sku'], 'name' => $r['name'], 'units_sold' => (int)$r['sold'], 'units_returned' => (int)$r['ret'],
                        'units_total' => (int)$r['sold'] + (int)$r['ret'], 'return_shipping' => (int)$r['rc'] - $w, 'writeoff' => $w, 'lost_outbound_shipping' => (int)$r['lost'],
                        'total_loss' => (int)$r['rc'] + (int)$r['lost']];
                }
                usort($out, fn($a, $b) => $b['total_loss'] <=> $a['total_loss']);
                return $out;
            },
        ];

        $d['ad_spend'] = [
            'key' => 'ad_spend', 'name' => 'Reklam giderleri', 'group' => 'Giderler', 'description' => 'Girilen reklam harcaması, siparişlere dağıtılan ve dağıtılamayan reklam, satışa oranı.', 'granularity' => 'month',
            'columns' => [self::c('period', 'Dönem', 'date'), self::c('ad_spends_total', 'Girilen reklam harcaması'), self::c('order_ad_cost', 'Siparişlere yansıyan reklam'),
                self::c('unallocated_ad_cost', 'Dağıtılamayan reklam'), self::c('total_ad_cost', 'Toplam reklam gideri'), self::c('complete_net_sales', 'Kâra dahil net satış'),
                self::c('acos_pct', 'Reklam / satış %', 'pct'), self::c('sales_incl_vat', 'Ciro (KDV dahil)'), self::c('contribution_profit', 'Katkı kârı'),
                self::c('ad_profit_index_pct', 'Reklam / kâr %', 'pct'), self::c('ad_revenue_index_pct', 'Reklam / ciro %', 'pct')],
            'derive' => ['acos_pct' => ['pct', 'total_ad_cost', 'complete_net_sales'], 'ad_profit_index_pct' => ['pct', 'total_ad_cost', 'contribution_profit'],
                'ad_revenue_index_pct' => ['pct', 'total_ad_cost', 'sales_incl_vat']],
            'chart' => ['type' => 'bar', 'x' => 'period', 'y' => ['order_ad_cost', 'unallocated_ad_cost']],
            'notes' => ['Siparişlere yansıyan reklam, pazaryeri reklam kesintilerini de içerir. Dağıtılamayan reklam (mağazasız harcama ya da o gün satış olmayan günler) faaliyet kârından düşülür.',
                'Reklam / kâr: toplam reklam gideri ÷ katkı kârı (reklam düşülmüş). %100\'ü aşarsa reklama kârdan fazla harcanıyor demektir. Reklam / ciro: toplam reklam gideri ÷ KDV dahil satış.'],
            'query' => function (Filters $f, array $o) {
                $g = $o['granularity'];
                $s = Metrics::sales($f, $g); $a = Metrics::adSpends($f, $g); $u = Metrics::unallocatedAds($f, $g);
                $rows = [];
                foreach (self::periodKeys($s, $a ?? [], $u ?? []) as $k) {
                    $oc = $s[$k]['ad_cost'] ?? 0; $un = $u === null ? null : ($u[$k] ?? 0);
                    $rows[] = ['period' => $k, 'ad_spends_total' => $a === null ? null : ($a[$k] ?? 0), 'order_ad_cost' => $oc, 'unallocated_ad_cost' => $un,
                        'total_ad_cost' => $oc + ($un ?? 0), 'complete_net_sales' => $s[$k]['complete_net_sales'] ?? 0,
                        'sales_incl_vat' => $s[$k]['sales_incl_vat'] ?? 0, 'contribution_profit' => $s[$k]['contribution_profit'] ?? 0];
                }
                return $rows;
            },
        ];

        $d['operating_expenses'] = [
            'key' => 'operating_expenses', 'name' => 'Genel giderler', 'group' => 'Giderler', 'description' => 'Gider kategorilerine göre işletme giderleri (KDV hariç, gider tarihine göre).',
            'columns' => [self::c('category', 'Kategori', 'text'), self::c('kind_label', 'Tür', 'text'), self::c('count', 'Kayıt', 'int'), self::c('amount', 'Tutar (KDV hariç)'),
                self::c('vat_amount', 'KDV'), self::c('amount_incl_vat', 'Tutar (KDV dahil)')],
            'chart' => ['type' => 'pie', 'x' => 'category', 'y' => ['amount']],
            'notes' => ['Ürün filtreleri genel giderlere uygulanmaz. Mağaza filtresinde yalnız o mağazaya bağlı giderler gösterilir.'],
            'query' => function (Filters $f, array $o) {
                $p = [$f->from, $f->to];
                $rows = Database::tenant()->all("SELECT c.name category, c.kind, COUNT(*) cnt, SUM(e.amount) amount, SUM(ROUND(e.amount * e.vat_bp / 10000)) vat
                    FROM expenses e LEFT JOIN expense_categories c ON c.id=e.category_id
                    WHERE e.expense_date BETWEEN ? AND ? AND e.deleted_at IS NULL" . $f->storeSql('e.store_id', $p) . " GROUP BY e.category_id, c.name, c.kind ORDER BY amount DESC", $p);
                return array_map(fn($r) => ['category' => $r['category'] ?? 'Kategorisiz', 'kind_label' => ['operating' => 'Faaliyet', 'financial' => 'Finansman', 'other' => 'Diğer'][$r['kind']] ?? 'Diğer',
                    'count' => (int)$r['cnt'], 'amount' => (int)$r['amount'], 'vat_amount' => (int)$r['vat'], 'amount_incl_vat' => (int)$r['amount'] + (int)$r['vat']], $rows);
            },
        ];

        $d['cost_changes'] = [
            'key' => 'cost_changes', 'name' => 'Maliyet değişimleri', 'group' => 'Maliyet', 'description' => 'Dönemde girilen maliyet sürümleri, önceki maliyete göre değişim ve geçmişe dönük düzeltmeler.',
            'columns' => [self::c('created_at', 'Kayıt tarihi', 'date'), self::c('sku', 'SKU', 'text'), self::c('name', 'Ürün', 'text'), self::c('valid_from', 'Geçerlilik', 'date'),
                self::c('previous_cost', 'Önceki birim maliyet', 'money', false), self::c('new_cost', 'Yeni birim maliyet', 'money', false),
                self::c('change', 'Değişim', 'money', false), self::c('change_pct', 'Değişim %', 'pct'), self::c('source', 'Kaynak', 'text'),
                self::c('correction_label', 'Geçmişe dönük düzeltme', 'text'), self::c('reason', 'Gerekçe', 'text')],
            'chart' => ['type' => 'bar', 'x' => 'name', 'y' => ['change']],
            'notes' => ['Birim maliyetler KDV hariçtir; birim tutarlar toplanmaz.'],
            'query' => function (Filters $f, array $o) {
                // önceki sürüm: LAG penceresi (tek geçiş); yalnız dönemde maliyet kaydı olan ürünler
                $sql = "SELECT x.id, x.created_at, x.valid_from, x.total, x.source, x.is_correction, x.reason, x.prev_total, p.sku, p.name
                    FROM (SELECT cv.*, LAG(cv.total) OVER (PARTITION BY cv.product_id ORDER BY cv.valid_from, cv.id) prev_total FROM cost_versions cv
                          WHERE cv.product_id IN (SELECT DISTINCT c3.product_id FROM cost_versions c3 WHERE c3.created_at >= ? AND c3.created_at < DATE_ADD(?, INTERVAL 1 DAY))) x
                    JOIN products p ON p.id=x.product_id
                    WHERE x.created_at >= ? AND x.created_at < DATE_ADD(?, INTERVAL 1 DAY)";
                $p = [$f->from, $f->to, $f->from, $f->to];
                $sql .= $f->productSql('p', 'x.product_id', $p, true) . " ORDER BY x.created_at DESC, x.id DESC LIMIT " . (int)$o['limit'];
                $src = ['manual' => 'Manuel', 'import' => 'Excel aktarımı', 'bulk' => 'Toplu', 'percent' => 'Yüzdesel', 'kobifix' => 'KOBIFIX360'];
                return array_map(function ($r) use ($src) {
                    $prev = $r['prev_total'] === null ? null : (int)$r['prev_total']; $new = (int)$r['total'];
                    return ['cost_version_id' => (int)$r['id'], 'created_at' => substr((string)$r['created_at'], 0, 10), 'sku' => $r['sku'], 'name' => $r['name'],
                        'valid_from' => substr((string)$r['valid_from'], 0, 10), 'previous_cost' => $prev, 'new_cost' => $new, 'change' => $prev === null ? null : $new - $prev,
                        'change_pct' => $prev === null ? null : Money::ratioBp($new - $prev, $prev), 'source' => $src[$r['source']] ?? $r['source'],
                        'correction_label' => (int)$r['is_correction'] ? 'Evet' : 'Hayır', 'reason' => $r['reason']];
                }, Database::tenant()->all($sql, $p));
            },
        ];

        $d['payouts'] = [
            'key' => 'payouts', 'name' => 'Hakediş ödemeleri', 'group' => 'Finans', 'description' => 'Dönemde gerçekleşen pazaryeri ödemeleri ve bağlı hareketlerden beklenen tutarla farkı (nakit; kâr değildir).',
            'columns' => [self::c('payment_date', 'Ödeme tarihi', 'date'), self::c('store_name', 'Mağaza', 'text'), self::c('marketplace_label', 'Pazaryeri', 'text'),
                self::c('payment_ref', 'Ödeme no', 'text'), self::c('amount', 'Gerçekleşen ödeme'), self::c('expected_amount', 'Beklenen (hareketlerden)'),
                self::c('difference', 'Fark'), self::c('status_label', 'Durum', 'text')],
            'chart' => ['type' => 'bar', 'x' => 'payment_date', 'y' => ['amount', 'expected_amount']],
            'notes' => ['Ödemeler nakit hareketidir; kâr ya da tahsilat ile karıştırılmamalıdır. Fark "Açıklanamayan fark — inceleme gerekli" olarak işaretlenir; hata olduğu anlamına gelmez.'],
            'query' => function (Filters $f, array $o) {
                $p = [$f->from, $f->to];
                $rows = Database::tenant()->all("SELECT po.* FROM payouts po WHERE po.payment_date BETWEEN ? AND ?" . $f->storeSql('po.store_id', $p)
                    . " ORDER BY po.payment_date DESC, po.id DESC LIMIT " . (int)$o['limit'], $p);
                return array_map(fn($r) => ['payout_id' => (int)$r['id'], 'payment_date' => $r['payment_date'], 'store_name' => $o['stores'][(int)$r['store_id']]['name'] ?? null,
                    'marketplace_label' => DataQuality::marketplaceLabel($o['stores'][(int)$r['store_id']]['marketplace'] ?? null), 'payment_ref' => $r['payment_ref'],
                    'amount' => (int)$r['amount'], 'expected_amount' => $r['expected_amount'] === null ? null : (int)$r['expected_amount'],
                    'difference' => $r['difference'] === null ? null : (int)$r['difference'], 'status' => $r['status'],
                    'status_label' => \Profit360\Modules\Settlements\SettlementService::STATUS_LABELS[$r['status']] ?? $r['status']], $rows);
            },
        ];

        $d['income_expense'] = [
            'key' => 'income_expense', 'name' => 'Gelir - gider', 'group' => 'Finans', 'description' => 'Dönem bazında net satış geliri, tüm gider kalemleri ve faaliyet kârı (KDV hariç, tahakkuk esaslı).', 'granularity' => 'month',
            'columns' => [self::c('period', 'Dönem', 'date'), self::c('income', 'Gelir (kâra dahil net satış)'), self::c('product_cost', 'Ürün maliyeti'),
                self::c('marketplace_fees', 'Pazaryeri giderleri'), self::c('ad_cost', 'Reklam (siparişlere yansıyan)'), self::c('return_cost', 'İade maliyeti'),
                self::c('packaging', 'Ambalaj'), self::c('operating_expenses', 'Genel giderler'), self::c('unallocated_ad_cost', 'Dağıtılamayan reklam'),
                self::c('total_expense', 'Toplam gider'), self::c('operating_profit', 'Faaliyet kârı')],
            'chart' => ['type' => 'bar', 'x' => 'period', 'y' => ['income', 'total_expense', 'operating_profit']],
            'notes' => ['Pazaryeri giderleri: komisyon, kargo, hizmet bedeli ve diğer doğrudan kesintiler. Tahsilat ve nakit akışı bu rapora dahil değildir.'],
            'query' => function (Filters $f, array $o) {
                $g = $o['granularity'];
                $s = Metrics::sales($f, $g); $e = Metrics::operatingExpenses($f, $g); $u = Metrics::unallocatedAds($f, $g);
                $rows = [];
                foreach (self::periodKeys($s, $e ?? [], $u ?? []) as $k) {
                    $r = $s[$k] ?? array_fill_keys(Metrics::SUM_KEYS, 0);
                    $fees = $r['commission'] + $r['shipping'] + $r['service_fee'] + $r['other_direct'];
                    $opex = $e === null ? null : ($e[$k] ?? 0); $un = $u === null ? null : ($u[$k] ?? 0);
                    $direct = $r['product_cost'] + $fees + $r['ad_cost'] + $r['return_cost'] + $r['packaging'];
                    $rows[] = ['period' => $k, 'income' => $r['complete_net_sales'], 'product_cost' => $r['product_cost'], 'marketplace_fees' => $fees, 'ad_cost' => $r['ad_cost'],
                        'return_cost' => $r['return_cost'], 'packaging' => $r['packaging'], 'operating_expenses' => $opex, 'unallocated_ad_cost' => $un,
                        'total_expense' => $opex === null ? null : $direct + $opex + $un, 'operating_profit' => $opex === null ? null : $r['contribution_profit'] - $opex - $un];
                }
                return $rows;
            },
        ];

        $d['period_comparison'] = [
            'key' => 'period_comparison', 'name' => 'Dönem karşılaştırması', 'group' => 'Finans',
            'description' => 'İki tarih aralığının karşılaştırması (date_from/date_to ile compare_from/compare_to; karşılaştırma verilmezse önceki eşit dönem).',
            'columns' => [self::c('metric', 'Gösterge', 'text'), self::c('current', 'Seçilen dönem', 'money', false), self::c('previous', 'Karşılaştırma dönemi', 'money', false),
                self::c('change', 'Değişim', 'money', false), self::c('change_pct', 'Değişim %', 'pct')],
            'chart' => ['type' => 'bar', 'x' => 'metric', 'y' => ['current', 'previous']],
            'query' => function (Filters $f, array $o) {
                $cur = Metrics::kpis($f, false); $prev = Metrics::kpis($o['compare'], false);
                $labels = ['gross_sales' => 'Brüt ciro', 'sales_incl_vat' => 'Satış tutarı (KDV dahil)', 'net_sales' => 'Net satış (KDV hariç)', 'complete_net_sales' => 'Kâra dahil net satış',
                    'product_cost' => 'Ürün maliyeti', 'commission' => 'Komisyon', 'shipping' => 'Kargo', 'ad_cost' => 'Reklam (siparişlere yansıyan)', 'return_cost' => 'İade maliyeti',
                    'contribution_profit' => 'Katkı kârı', 'operating_expenses' => 'Genel giderler', 'unallocated_ad_cost' => 'Dağıtılamayan reklam', 'operating_profit' => 'Faaliyet kârı',
                    'received_payouts' => 'Gerçekleşen ödemeler (nakit)'];
                $rows = [];
                foreach ($labels as $k => $l) {
                    $c = $cur[$k]; $pv = $prev[$k];
                    $ch = $c === null || $pv === null ? null : $c - $pv;
                    $rows[] = ['key' => $k, 'metric' => $l, 'current' => $c, 'previous' => $pv, 'change' => $ch, 'change_pct' => $ch === null ? null : Money::ratioBp($ch, abs($pv))];
                }
                return $rows;
            },
        ];

        $d['operating_profit'] = [
            'key' => 'operating_profit', 'name' => 'Faaliyet kârı', 'group' => 'Finans', 'description' => 'Katkı kârından genel giderler ve dağıtılamayan reklam düşülerek faaliyet kârı.', 'granularity' => 'month',
            'columns' => [self::c('period', 'Dönem', 'date'), self::c('complete_net_sales', 'Kâra dahil net satış'), self::c('contribution_profit', 'Katkı kârı'),
                self::c('margin_pct', 'Katkı marjı %', 'pct'), self::c('operating_expenses', 'Genel giderler'), self::c('unallocated_ad_cost', 'Dağıtılamayan reklam'),
                self::c('operating_profit', 'Faaliyet kârı'), self::c('operating_margin_pct', 'Faaliyet marjı %', 'pct')],
            'derive' => self::MARGIN + ['operating_margin_pct' => ['pct', 'operating_profit', 'complete_net_sales']],
            'chart' => ['type' => 'bar', 'x' => 'period', 'y' => ['contribution_profit', 'operating_profit']],
            'query' => function (Filters $f, array $o) {
                $g = $o['granularity'];
                $s = Metrics::sales($f, $g); $e = Metrics::operatingExpenses($f, $g); $u = Metrics::unallocatedAds($f, $g);
                $rows = [];
                foreach (self::periodKeys($s, $e ?? [], $u ?? []) as $k) {
                    $cp = $s[$k]['contribution_profit'] ?? 0; $opex = $e === null ? null : ($e[$k] ?? 0); $un = $u === null ? null : ($u[$k] ?? 0);
                    $rows[] = ['period' => $k, 'complete_net_sales' => $s[$k]['complete_net_sales'] ?? 0, 'contribution_profit' => $cp, 'operating_expenses' => $opex,
                        'unallocated_ad_cost' => $un, 'operating_profit' => $opex === null ? null : $cp - $opex - $un];
                }
                return $rows;
            },
        ];

        // docs/API.md sırası
        $order = ['sales_daily', 'sales_weekly', 'sales_monthly', 'order_profit', 'product_profit', 'marketplace_performance', 'store_comparison', 'category_performance',
            'brand_performance', 'loss_products', 'commissions', 'shipping_costs', 'returns', 'return_loss', 'ad_spend', 'operating_expenses', 'cost_changes', 'payouts', 'income_expense',
            'period_comparison', 'operating_profit'];
        $d = array_replace(array_flip($order), $d);
        foreach ($d as $k => &$def) {
            $def['feature'] = in_array($k, self::BASIC, true) ? 'reports_basic' : 'reports_advanced';
            $def += ['granularity' => null, 'fixed_granularity' => false, 'derive' => [], 'notes' => []];
        }
        unset($def);
        return $d;
    }
}
