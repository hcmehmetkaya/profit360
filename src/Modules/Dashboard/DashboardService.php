<?php
declare(strict_types=1);

namespace Profit360\Modules\Dashboard;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Reports\DataQuality;
use Profit360\Modules\Reports\Filters;
use Profit360\Modules\Reports\Metrics;

/** Genel bakış uçları. Hesap yapmaz; Reports\Metrics üzerinden özet tabloları okur. */
final class DashboardService
{
    public const MONEY = ['gross_sales', 'sales_incl_vat', 'net_sales', 'complete_net_sales', 'product_cost', 'commission', 'shipping', 'service_fee', 'packaging', 'return_cost',
        'ad_cost', 'other_direct', 'total_cost', 'contribution_profit', 'operating_expenses', 'unallocated_ad_cost', 'operating_profit', 'pending_payouts',
        'pending_payouts_estimated', 'received_payouts', 'avg_basket', 'profit_per_order'];
    public const PCT = ['margin_pct', 'operating_margin_pct', 'return_rate_pct'];

    public const COST_LABELS = ['product_cost' => 'Ürün maliyeti', 'commission' => 'Komisyon', 'shipping' => 'Kargo', 'service_fee' => 'Hizmet bedeli', 'packaging' => 'Ambalaj',
        'return_cost' => 'İade maliyeti', 'ad_cost' => 'Reklam (siparişlere yansıyan)', 'other_direct' => 'Diğer doğrudan giderler',
        'operating_expenses' => 'Genel giderler', 'unallocated_ad_cost' => 'Dağıtılamayan reklam'];

    private static function fmt(array $k): array
    {
        $o = [];
        foreach ($k as $key => $v) {
            if (in_array($key, self::MONEY, true)) $o[$key] = Money::toDecimal($v);
            elseif (in_array($key, self::PCT, true)) $o[$key] = Money::bpToDecimal($v);
            else $o[$key] = $v;
        }
        return $o;
    }

    public static function summary(Filters $f): array
    {
        $cur = Metrics::kpis($f, true);
        $prevF = $f->previous();
        $prev = Metrics::kpis($prevF, false);
        $change = [];
        foreach ([...self::MONEY, 'orders', 'units_sold'] as $k) {
            if (!array_key_exists($k, $cur) || $cur[$k] === null || $prev[$k] === null) { $change[$k] = null; continue; }
            $change[$k] = Money::bpToDecimal(Money::ratioBp($cur[$k] - $prev[$k], abs($prev[$k])));
        }
        return [
            'period' => ['from' => $f->from, 'to' => $f->to, 'days' => $f->days()],
            'compare_period' => ['from' => $prevF->from, 'to' => $prevF->to],
            'kpis' => self::fmt($cur),
            'compare' => self::fmt($prev),
            'change_pct' => $change,
            'basis' => ['pending_payouts' => 'confirmed', 'pending_payouts_estimated' => 'estimated', 'received_payouts' => 'confirmed'],
            'labels' => [
                'gross_sales' => 'Brüt ciro (liste fiyatı × adet, indirim ve iptal öncesi, KDV dahil)',
                'sales_incl_vat' => 'Satıcı satış tutarı (KDV dahil)', 'net_sales' => 'Net satış (KDV hariç)',
                'contribution_profit' => 'Katkı kârı', 'operating_profit' => 'Faaliyet kârı',
                'pending_payouts' => 'Bekleyen hakediş', 'pending_payouts_estimated' => 'Bekleyen hakediş (Tahmini)', 'received_payouts' => 'Gerçekleşen ödemeler',
            ],
            'data_quality' => DataQuality::build($f),
        ];
    }

    /** Dönem anahtarları (boş günler dahil) — grafikte boşluk olmaması için. */
    public static function periods(string $from, string $to, string $g): array
    {
        $start = match ($g) {
            'day' => $from,
            'week' => date('Y-m-d', strtotime($from . ' -' . ((int)date('N', strtotime($from)) - 1) . ' days')),
            'month' => substr($from, 0, 7) . '-01',
        };
        $step = ['day' => '+1 day', 'week' => '+7 days', 'month' => '+1 month'][$g];
        $out = [];
        for ($d = $start; $d <= $to; $d = date('Y-m-d', strtotime($d . ' ' . $step))) $out[] = $d;
        return $out;
    }

    public static function timeseries(Filters $f, string $metric, string $g): array
    {
        if ($metric !== 'sales_profit') throw HttpError::validation(['metric' => 'Geçerli değer: sales_profit.']);
        if (!Metrics::isPeriod($g)) throw HttpError::validation(['granularity' => 'Geçerli değerler: day, week, month.']);
        if ($g === 'day' && $f->days() > 400) throw HttpError::validation(['granularity' => 'Günlük görünüm en fazla 400 gün için kullanılabilir.']);
        $rows = Metrics::sales($f, $g);
        $data = [];
        foreach (self::periods($f->from, $f->to, $g) as $k) {
            $r = $rows[$k] ?? array_fill_keys(Metrics::SUM_KEYS, 0);
            $costs = array_sum(array_map(fn($c) => (int)$r[$c], Metrics::COST_KEYS));
            $data[] = ['date' => $k, 'gross_sales' => Money::toDecimal($r['gross_sales']), 'net_sales' => Money::toDecimal($r['net_sales']),
                'complete_net_sales' => Money::toDecimal($r['complete_net_sales']), 'contribution_profit' => Money::toDecimal($r['contribution_profit']),
                'costs' => Money::toDecimal($costs), 'orders' => $r['orders'], 'incomplete_orders' => $r['incomplete_orders']];
        }
        return ['granularity' => $g, 'period' => ['from' => $f->from, 'to' => $f->to], 'data' => $data, 'data_quality' => DataQuality::build($f)];
    }

    public static function breakdown(Filters $f, string $by): array
    {
        $dq = DataQuality::build($f);
        if ($by === 'cost_type') {
            $k = Metrics::kpis($f, false);
            $items = [];
            foreach (self::COST_LABELS as $key => $label) if ($k[$key] !== null) $items[$key] = $k[$key];
            $total = array_sum($items);
            $data = [];
            foreach ($items as $key => $amt) $data[] = ['key' => $key, 'label' => self::COST_LABELS[$key], 'amount' => Money::toDecimal($amt),
                'share_pct' => Money::bpToDecimal(Money::ratioBp($amt, $total)), 'net_sales_pct' => Money::bpToDecimal(Money::ratioBp($amt, $k['complete_net_sales']))];
            return ['by' => $by, 'data' => $data, 'total' => Money::toDecimal($total), 'data_quality' => $dq];
        }
        if (!in_array($by, ['marketplace', 'store', 'category', 'brand'], true)) throw HttpError::validation(['by' => 'Geçerli değerler: marketplace, store, category, brand, cost_type.']);
        $stores = $by === 'store' ? DataQuality::stores() : [];
        $data = [];
        foreach (Metrics::sales($f, $by) as $key => $r) {
            $label = match ($by) {
                'marketplace' => DataQuality::marketplaceLabel($key),
                'store' => $stores[(int)$key]['name'] ?? ('Mağaza #' . $key),
                'category' => $key === '' ? 'Kategorisiz' : $key,
                'brand' => $key === '' ? 'Markasız' : $key,
            };
            $data[] = ['key' => $by === 'store' ? (int)$key : $key, 'label' => $label, 'orders' => $r['orders'], 'units_sold' => $r['units_sold'],
                'net_sales' => Money::toDecimal($r['net_sales']), 'complete_net_sales' => Money::toDecimal($r['complete_net_sales']),
                'product_cost' => Money::toDecimal($r['product_cost']), 'commission' => Money::toDecimal($r['commission']), 'shipping' => Money::toDecimal($r['shipping']),
                'ad_cost' => Money::toDecimal($r['ad_cost']), 'return_cost' => Money::toDecimal($r['return_cost']),
                'contribution_profit' => Money::toDecimal($r['contribution_profit']), 'margin_pct' => Money::bpToDecimal(Money::ratioBp($r['contribution_profit'], $r['complete_net_sales'])),
                'incomplete_orders' => $r['incomplete_orders'], '_sort' => $r['net_sales']];
        }
        usort($data, fn($a, $b) => $b['_sort'] <=> $a['_sort']);
        foreach ($data as &$d) unset($d['_sort']);
        unset($d);
        return ['by' => $by, 'data' => $data, 'data_quality' => $dq];
    }

    public static function topProducts(Filters $f, string $type, int $limit): array
    {
        if (!in_array($type, ['profit', 'loss'], true)) throw HttpError::validation(['type' => 'Geçerli değerler: profit, loss.']);
        $limit = max(1, min(50, $limit));
        $rows = Metrics::sales($f, 'product', ['having' => $type, 'order' => $type === 'profit' ? 'profit_desc' : 'profit_asc', 'limit' => $limit]);
        $data = [];
        foreach ($rows as $k => $r) {
            if ((int)$k === 0) continue;   // eşleşmemiş kalemler ürün değildir
            $data[] = ['product_id' => (int)$k, 'sku' => $r['sku'], 'name' => $r['name'], 'brand' => $r['brand'], 'category' => $r['category'],
                'units_sold' => $r['units_sold'], 'orders' => $r['orders'], 'net_sales' => Money::toDecimal($r['net_sales']),
                'contribution_profit' => Money::toDecimal($r['contribution_profit']), 'margin_pct' => Money::bpToDecimal(Money::ratioBp($r['contribution_profit'], $r['complete_net_sales'])),
                'incomplete_orders' => $r['incomplete_orders']];
        }
        return ['type' => $type, 'data' => $data, 'data_quality' => DataQuality::build($f)];
    }

    public static function monthly(Filters $f): array
    {
        $end = date('Y-m-t', strtotime($f->to));
        $start = date('Y-m-01', strtotime(substr($f->to, 0, 7) . '-01 -11 months'));
        $mf = $f->withRange($start, $end);
        $s = Metrics::sales($mf, 'month'); $e = Metrics::operatingExpenses($mf, 'month'); $u = Metrics::unallocatedAds($mf, 'month');
        $data = [];
        foreach (self::periods($start, $end, 'month') as $k) {
            $r = $s[$k] ?? array_fill_keys(Metrics::SUM_KEYS, 0);
            $opex = $e === null ? null : ($e[$k] ?? 0); $un = $u === null ? null : ($u[$k] ?? 0);
            $data[] = ['month' => substr($k, 0, 7), 'orders' => $r['orders'], 'gross_sales' => Money::toDecimal($r['gross_sales']), 'net_sales' => Money::toDecimal($r['net_sales']),
                'complete_net_sales' => Money::toDecimal($r['complete_net_sales']), 'contribution_profit' => Money::toDecimal($r['contribution_profit']),
                'margin_pct' => Money::bpToDecimal(Money::ratioBp($r['contribution_profit'], $r['complete_net_sales'])),
                'operating_expenses' => Money::toDecimal($opex), 'unallocated_ad_cost' => Money::toDecimal($un),
                'operating_profit' => Money::toDecimal($opex === null ? null : $r['contribution_profit'] - $opex - $un), 'incomplete_orders' => $r['incomplete_orders']];
        }
        return ['period' => ['from' => $start, 'to' => $end], 'data' => $data, 'data_quality' => DataQuality::build($mf)];
    }

    /** Hakediş takvimi: vade tarihine göre beklenen (pazaryeri hareketleri) ve gerçekleşen ödemeler. */
    public static function payoutCalendar(Filters $f): array
    {
        $db = Database::tenant();
        $p = [$f->from, $f->to];
        $exp = $db->all("SELECT t.due_date d, COALESCE(SUM(t.amount),0) a, COALESCE(SUM(IF(t.is_paid=0, t.amount, 0)),0) u, COUNT(*) n FROM fin_transactions t
            WHERE t.due_date BETWEEN ? AND ? AND t.type NOT IN ('PAYMENT','INFO')" . $f->storeSql('t.store_id', $p) . " GROUP BY t.due_date", $p);
        $rec = Metrics::receivedPayouts($f, 'day');
        $map = [];
        foreach ($exp as $r) $map[$r['d']] = ['expected' => (int)$r['a'], 'unpaid' => (int)$r['u'], 'count' => (int)$r['n']];
        foreach ($rec as $d => $a) $map[$d] = ($map[$d] ?? ['expected' => 0, 'unpaid' => 0, 'count' => 0]) + ['received' => $a];
        ksort($map);
        $today = date('Y-m-d');
        $data = []; $tot = ['expected' => 0, 'received' => 0];
        foreach ($map as $d => $x) {
            $data[] = ['date' => $d, 'expected' => Money::toDecimal($x['expected']), 'unpaid' => Money::toDecimal($x['unpaid']), 'received' => Money::toDecimal($x['received'] ?? 0),
                'count' => $x['count'], 'overdue' => $d < $today && $x['unpaid'] !== 0, 'expected_basis' => 'confirmed'];
            $tot['expected'] += $x['expected']; $tot['received'] += $x['received'] ?? 0;
        }
        return ['period' => ['from' => $f->from, 'to' => $f->to], 'data' => $data,
            'totals' => ['expected' => Money::toDecimal($tot['expected']), 'received' => Money::toDecimal($tot['received']),
                'estimated_pending' => Money::toDecimal(Metrics::estimatedPendingPayouts($f)), 'estimated_pending_basis' => 'estimated'],
            'notes' => ['Beklenen tutarlar pazaryeri hakediş hareketlerinin vade tarihine göredir. Hareketi henüz gelmemiş siparişler yalnız "Tahmini" toplamda gösterilir.',
                'Hakediş ve ödemeler nakit/tahsilat bilgisidir; kâr değildir.']];
    }

    public static function actions(): array
    {
        $db = Database::tenant();
        $alerts = $db->all("SELECT id, rule, severity, title, body, action_url, created_at, status FROM alerts WHERE status='open'
            ORDER BY FIELD(severity, 'critical', 'warning', 'info'), created_at DESC, id DESC LIMIT 20");
        $counts = ['critical' => 0, 'warning' => 0, 'info' => 0];
        foreach ($db->all("SELECT severity, COUNT(*) n FROM alerts WHERE status='open' GROUP BY severity") as $r) $counts[$r['severity']] = (int)$r['n'];
        return ['onboarding' => self::onboarding(), 'actions' => array_map(fn($a) => ['id' => (int)$a['id']] + $a, $alerts), 'meta' => ['open' => array_sum($counts), 'by_severity' => $counts]];
    }

    /** Kurulum adımları. Onboarding modülü varsa onun servisi kullanılır; yoksa tablolardan okunur. */
    public static function onboarding(): array
    {
        $svc = 'Profit360\\Modules\\Onboarding\\OnboardingService';
        if (class_exists($svc) && method_exists($svc, 'status')) {
            $r = $svc::status();
            if (is_array($r) && isset($r['percent'], $r['steps'])) return $r;
        }
        $db = Database::tenant();
        $c = Tenant::current() ?? [];
        $products = (int)$db->val("SELECT COUNT(*) FROM products WHERE active=1");
        $missing = (int)$db->val("SELECT COUNT(*) FROM products p WHERE p.active=1 AND NOT EXISTS (SELECT 1 FROM cost_versions cv WHERE cv.product_id=p.id)");
        $steps = [
            ['key' => 'company', 'label' => 'Firma bilgilerini tamamlayın', 'done' => trim((string)($c['name'] ?? '')) !== '', 'url' => '/app/settings/company'],
            ['key' => 'store', 'label' => 'Pazaryeri mağazanızı bağlayın', 'done' => (bool)$db->val("SELECT 1 FROM stores WHERE deleted_at IS NULL LIMIT 1"), 'url' => '/app/stores'],
            ['key' => 'import', 'label' => 'Siparişlerinizi aktarın', 'done' => (bool)($db->val("SELECT 1 FROM orders LIMIT 1") ?? $db->val("SELECT 1 FROM imports WHERE status='done' LIMIT 1")), 'url' => '/app/imports'],
            ['key' => 'costs', 'label' => 'Ürün maliyetlerini girin', 'done' => $products > 0 && $missing === 0, 'url' => '/app/products?missing_cost=1'],
            ['key' => 'report', 'label' => 'İlk kârlılık raporunuzu inceleyin', 'done' => Tenant::setting('onboarding_report_viewed') === true, 'url' => '/app/reports'],
        ];
        $done = count(array_filter($steps, fn($s) => $s['done']));
        return ['percent' => intdiv($done * 100, count($steps)), 'steps' => $steps];
    }
}
