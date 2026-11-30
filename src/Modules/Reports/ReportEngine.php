<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\App;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Core\Tenant;

/**
 * Tek rapor motoru: kayıttaki tanımı çalıştırır, türetilmiş oranları hesaplar, toplam satırını üretir (toplam = satırların toplamı),
 * veri kalitesi notlarını ekler ve API biçimine (para string, oran _pct string) çevirir.
 */
final class ReportEngine
{
    public const SCREEN_LIMIT = 5000;
    private const PASSTHROUGH = ['key', 'order_id', 'product_id', 'store_id', 'payout_id', 'cost_version_id', 'profit_status', 'status'];

    public static function catalog(): array
    {
        $out = [];
        foreach (ReportRegistry::all() as $d) {
            $out[] = ['key' => $d['key'], 'name' => $d['name'], 'group' => $d['group'], 'description' => $d['description'], 'feature' => $d['feature'],
                'available' => self::allowed($d), 'granularity' => $d['granularity'], 'granularity_selectable' => $d['granularity'] !== null && !$d['fixed_granularity'],
                'columns' => array_map(fn($c) => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type']], $d['columns']), 'chart' => $d['chart']];
        }
        return $out;
    }

    public static function definition(string $key): array
    {
        return ReportRegistry::get($key) ?? throw HttpError::notFound('Rapor');
    }

    public static function allowed(array $def): bool
    {
        $company = Tenant::current();
        $fc = App::$featureCheck;
        return !$company || !$fc || $fc($company, $def['feature']);
    }

    /** Gelişmiş rapor paket kontrolü → 402 plan_limit. */
    public static function assertAllowed(array $def): void
    {
        if (!self::allowed($def))
            throw HttpError::planLimit('"' . $def['name'] . '" raporu gelişmiş raporlar kapsamındadır ve mevcut paketinizde bulunmuyor. Paketinizi yükselterek kullanabilirsiniz.', ['feature' => $def['feature']]);
    }

    /**
     * Rapor seçenekleri: granularity, compare_from, compare_to, sort, dir. Girdi doğrulanır.
     */
    public static function options(array $def, array $in): array
    {
        $o = [];
        $g = (string)($in['granularity'] ?? '');
        if ($def['granularity'] !== null) {
            if ($g !== '' && !$def['fixed_granularity']) {
                if (!in_array($g, ['day', 'week', 'month'], true)) throw HttpError::validation(['granularity' => 'Geçerli değerler: day, week, month.']);
                $o['granularity'] = $g;
            } else $o['granularity'] = $def['granularity'];
        }
        if ($def['key'] === 'period_comparison') {
            $cf = Filters::date($in['compare_from'] ?? null); $ct = Filters::date($in['compare_to'] ?? null);
            if ((($in['compare_from'] ?? '') !== '' && $cf === null) || (($in['compare_to'] ?? '') !== '' && $ct === null) || ($cf === null) !== ($ct === null))
                throw HttpError::validation(['compare_from' => 'Karşılaştırma dönemi için iki geçerli tarih girin (YYYY-AA-GG).']);
            if ($cf !== null && $cf > $ct) throw HttpError::validation(['compare_from' => 'Karşılaştırma başlangıcı bitişten sonra olamaz.']);
            $o['compare_range'] = $cf !== null ? [$cf, $ct] : null;
        }
        $sort = (string)($in['sort'] ?? '');
        if ($sort !== '' && in_array($sort, array_column($def['columns'], 'key'), true)) { $o['sort'] = $sort; $o['dir'] = strtolower((string)($in['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc'; }
        return $o;
    }

    /**
     * @return array{def:array, filters:Filters, compare:?Filters, rows:array, totals:array, truncated:bool, data_quality:array, notes:array}
     */
    public static function run(string $key, Filters $f, array $opt = []): array
    {
        $def = self::definition($key);
        $limit = (int)($opt['limit'] ?? self::SCREEN_LIMIT);
        $compare = null;
        if ($key === 'period_comparison') $compare = isset($opt['compare_range']) && $opt['compare_range'] ? $f->withRange(...$opt['compare_range']) : $f->previous();
        $qo = ['limit' => $limit + 1, 'granularity' => $opt['granularity'] ?? $def['granularity'], 'compare' => $compare, 'stores' => DataQuality::stores()];
        $rows = ($def['query'])($f, $qo);
        $truncated = count($rows) > $limit;
        if ($truncated) $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$r) $r = self::derive($def, $r);
        unset($r);
        if (!empty($opt['sort'])) {
            $s = $opt['sort']; $m = $opt['dir'] === 'asc' ? 1 : -1;
            usort($rows, fn($a, $b) => ($a[$s] === null) <=> ($b[$s] === null) ?: $m * ($a[$s] <=> $b[$s]));
        }
        $totals = self::totals($def, $rows);
        $dq = DataQuality::build($f);
        $notes = array_merge($dq['notes'], $def['notes']);
        if ($truncated) $notes[] = "İlk $limit satır gösteriliyor; toplamlar gösterilen satırlara aittir. Tamamı için raporu dışa aktarın.";
        if ($compare) $notes[] = 'Karşılaştırma dönemi: ' . $compare->from . ' – ' . $compare->to . '.';
        return ['def' => $def, 'filters' => $f, 'compare' => $compare, 'granularity' => $qo['granularity'], 'rows' => $rows, 'totals' => $totals, 'truncated' => $truncated,
            'data_quality' => $dq, 'notes' => $notes];
    }

    private static function derive(array $def, array $r): array
    {
        foreach ($def['derive'] as $col => [$op, $num, $den]) {
            $n = $r[$num] ?? null; $d = $r[$den] ?? null;
            if ($n === null || $d === null) { $r[$col] = null; continue; }
            $r[$col] = $op === 'pct' ? Money::ratioBp((int)$n, (int)$d) : ((int)$d === 0 ? null : Money::mulDiv((int)$n, 1, (int)$d));
        }
        return $r;
    }

    /** Toplam satırı: toplanabilir kolonlar + oran bileşenleri satırlardan toplanır (tam sayı), oranlar toplamdan yeniden hesaplanır. */
    private static function totals(array $def, array $rows): array
    {
        $keys = [];
        foreach ($def['columns'] as $c) if ($c['sum']) $keys[$c['key']] = true;
        foreach ($def['derive'] as [, $num, $den]) { $keys[$num] = true; $keys[$den] = true; }
        $t = [];
        foreach (array_keys($keys) as $k) {
            $sum = null;
            foreach ($rows as $r) if (isset($r[$k])) $sum = ($sum ?? 0) + (int)$r[$k];
            $t[$k] = $sum ?? ($rows ? null : 0);
        }
        return self::derive($def, $t);
    }

    public static function formatValue(string $type, mixed $v): mixed
    {
        if ($v === null) return null;
        return match ($type) {
            'money' => Money::toDecimal((int)$v),
            'pct' => Money::bpToDecimal((int)$v),
            'int' => (int)$v,
            default => (string)$v,
        };
    }

    /** Satırı API biçimine çevirir (yalnız kolonlar + kimlik alanları). */
    public static function formatRow(array $def, array $r): array
    {
        $o = [];
        foreach (self::PASSTHROUGH as $k) if (array_key_exists($k, $r)) $o[$k] = $r[$k];
        foreach ($def['columns'] as $c) $o[$c['key']] = self::formatValue($c['type'], $r[$c['key']] ?? null);
        return $o;
    }

    public static function formatTotals(array $def, array $t): array
    {
        $o = [];
        $types = array_column($def['columns'], 'type', 'key');
        foreach ($def['columns'] as $c) {
            if ($c['sum'] || isset($def['derive'][$c['key']])) $o[$c['key']] = self::formatValue($c['type'], $t[$c['key']] ?? null);
            else $o[$c['key']] = null;
        }
        // payda/pay olarak kullanılan gizli kolonlar (ör. units_total) yanıtta yer almaz
        return array_intersect_key($o, $types);
    }

    public static function present(array $res): array
    {
        $def = $res['def']; $f = $res['filters'];
        $rows = array_map(fn($r) => self::formatRow($def, $r), $res['rows']);
        $chart = $def['chart'];
        $chartData = array_map(function ($r) use ($chart) {
            $o = [$chart['x'] => $r[$chart['x']] ?? null];
            foreach ($chart['y'] as $y) $o[$y] = $r[$y] ?? null;
            return $o;
        }, array_slice($rows, 0, 500));
        return [
            'report' => ['key' => $def['key'], 'name' => $def['name'], 'group' => $def['group'], 'description' => $def['description'], 'feature' => $def['feature']],
            'period' => ['from' => $f->from, 'to' => $f->to] + ($res['compare'] ? ['compare_from' => $res['compare']->from, 'compare_to' => $res['compare']->to] : []),
            'filters' => $f->toArray(), 'granularity' => $res['granularity'],
            'columns' => array_map(fn($c) => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type']], $def['columns']),
            'rows' => $rows,
            'totals' => self::formatTotals($def, $res['totals']),
            'chart' => $chart, 'chart_data' => $chartData,
            'notes' => $res['notes'],
            'data_quality' => $res['data_quality'],
            'meta' => ['rows' => count($rows), 'truncated' => $res['truncated'], 'limit' => self::SCREEN_LIMIT],
        ];
    }

    /** Kurulum adımı 5: herhangi bir rapor ya da genel bakış özeti görüntülendi. Yalnız ilk seferde yazar. */
    public static function markViewed(): void
    {
        if (Tenant::setting('onboarding_report_viewed') !== true) Tenant::setSetting('onboarding_report_viewed', true);
    }
}
