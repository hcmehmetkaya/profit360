<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Catalog\Support\Filters;
use Profit360\Modules\Catalog\Support\Fmt;
use Profit360\Modules\Catalog\Support\Input;

/** Ürün kataloğu: listeleme (dönem kârlılığı order_line_profit'ten OKUNUR — burada kâr hesaplanmaz), detay, oluşturma, güncelleme. */
final class ProductService
{
    private const SORT = [
        'name' => 'p.name', 'sku' => 'p.sku', 'current_cost' => 'p.current_cost', 'net_sales' => 'COALESCE(pp.net_sales, 0)',
        'profit' => 'pp_profit', 'units_sold' => 'COALESCE(pp.units_sold, 0)', 'created_at' => 'p.created_at',
    ];

    private static function db(): Db { return Database::tenant(); }

    /** Ortak filtrelere göre ürün WHERE parçası (products p) */
    public static function where(Filters $f, array $query, array &$p): string
    {
        $w = ' WHERE 1=1';
        if ($f->q) { $w .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)"; $l = Input::like($f->q); array_push($p, $l, $l, $l); }
        if ($f->brand) { $w .= " AND p.brand = ?"; $p[] = $f->brand; }
        if ($f->category) { $w .= " AND p.category = ?"; $p[] = $f->category; }
        if ($f->productId) { $w .= " AND p.id = ?"; $p[] = $f->productId; }
        if (!empty($query['missing_cost']) && Input::bool($query['missing_cost'])) $w .= " AND p.current_cost IS NULL";
        if (isset($query['is_manufactured']) && ($b = Input::bool($query['is_manufactured'])) !== null) { $w .= " AND p.is_manufactured = ?"; $p[] = $b ? 1 : 0; }
        if (isset($query['active']) && ($b = Input::bool($query['active'])) !== null) { $w .= " AND p.active = ?"; $p[] = $b ? 1 : 0; }
        if ($f->storeIds !== null) {
            if (!$f->storeIds) return $w . ' AND 1=0';
            $in = Db::in($f->storeIds);
            $w .= " AND (EXISTS (SELECT 1 FROM product_listings pl WHERE pl.product_id=p.id AND pl.store_id IN ($in)) OR EXISTS (SELECT 1 FROM order_line_profit x WHERE x.product_id=p.id AND x.store_id IN ($in)))";
            $p = [...$p, ...$f->storeIds, ...$f->storeIds];
        }
        return $w;
    }

    /** Dönem metrikleri alt sorgusu (ürün bazında) */
    private static function periodJoin(Filters $f, array &$p): string
    {
        $sql = "LEFT JOIN (SELECT product_id, SUM(kept_qty) units_sold, SUM(net_sales) net_sales,
                    SUM(IF(status<>'INCOMPLETE', net_sales, 0)) complete_net_sales, SUM(IF(status<>'INCOMPLETE', contribution_profit, 0)) profit,
                    SUM(status<>'INCOMPLETE') complete_lines, SUM(status='INCOMPLETE') incomplete_lines, COUNT(DISTINCT order_id) orders
                FROM order_line_profit WHERE product_id IS NOT NULL";
        $sql .= $f->dateSql('order_date', $p) . $f->storeSql('store_id', $p);
        return $sql . " GROUP BY product_id) pp ON pp.product_id = p.id";
    }

    public static function list(array $query, int $page, int $per, int $offset): array
    {
        $db = self::db();
        $f = Filters::fromQuery($query, 30);
        $pw = []; $where = self::where($f, $query, $pw);
        $total = (int)$db->val("SELECT COUNT(*) FROM products p$where", $pw);
        $pj = []; $join = self::periodJoin($f, $pj);
        $order = Input::sort($query, self::SORT, 'name', 'asc');
        $nullsLast = str_starts_with($order, 'pp_profit') || str_starts_with($order, 'p.current_cost') ? '(' . explode(' ', $order)[0] . ' IS NULL), ' : '';
        $rows = $db->all("SELECT p.*, pp.units_sold, pp.net_sales, pp.complete_net_sales, pp.profit, pp.complete_lines, pp.incomplete_lines, pp.orders,
                IF(pp.product_id IS NULL, 0, IF(pp.complete_lines > 0, pp.profit, NULL)) pp_profit,
                (SELECT MAX(cv.created_at) FROM cost_versions cv WHERE cv.product_id=p.id) cost_updated_at
            FROM products p $join $where ORDER BY $nullsLast$order, p.id LIMIT $per OFFSET $offset", [...$pj, ...$pw]);
        $listings = self::listingsFor(array_map(fn($r) => (int)$r['id'], $rows));
        return [
            'data' => array_map(fn($r) => self::present($r, $listings[(int)$r['id']] ?? []) + ['period' => self::periodOut($r)], $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'period' => $f->period()],
        ];
    }

    public static function periodOut(array $r): array
    {
        $units = (int)($r['units_sold'] ?? 0);
        $hasLines = $r['complete_lines'] !== null || $r['incomplete_lines'] !== null;
        $complete = (int)($r['complete_lines'] ?? 0);
        $incomplete = (int)($r['incomplete_lines'] ?? 0);
        $sold = $units > 0 || (int)($r['net_sales'] ?? 0) !== 0;
        // Kâr yalnız TÜM satırlar hesaplanmışsa gösterilir: eksik maliyetli satır sessizce dışarıda bırakılıp kısmi kâr gösterilmez.
        $profit = !$sold && !$hasLines ? 0 : ($complete > 0 && $incomplete === 0 ? (int)$r['profit'] : null);
        return [
            'units_sold' => $units,
            'orders' => (int)($r['orders'] ?? 0),
            'net_sales' => Money::toDecimal((int)($r['net_sales'] ?? 0)),
            'contribution_profit' => Fmt::m($profit),
            'margin_pct' => $profit === null ? null : Fmt::margin($profit, (int)($r['complete_net_sales'] ?? 0)),
            'incomplete_lines' => (int)($r['incomplete_lines'] ?? 0),
        ];
    }

    public static function present(array $p, array $listings): array
    {
        return [
            'id' => (int)$p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'], 'name' => $p['name'], 'brand' => $p['brand'], 'category' => $p['category'],
            'vat_pct' => Money::bpToDecimal((int)$p['vat_bp']), 'desi' => $p['desi'] === null ? null : Money::toDecimal((int)$p['desi']),
            'is_manufactured' => (bool)$p['is_manufactured'], 'active' => (bool)$p['active'], 'image_url' => $p['image_url'],
            'kobifix_product_id' => $p['kobifix_product_id'],
            'current_cost' => Fmt::m($p['current_cost']), 'cost_updated_at' => $p['cost_updated_at'] ?? null,
            'listings' => $listings,
        ];
    }

    /** @return array<int, array> product_id → listeler */
    public static function listingsFor(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (self::db()->all("SELECT pl.*, s.marketplace, s.name store_name FROM product_listings pl LEFT JOIN stores s ON s.id=pl.store_id WHERE pl.product_id IN (" . Db::in($ids) . ") ORDER BY pl.store_id, pl.id", $ids) as $l)
            $out[(int)$l['product_id']][] = ['id' => (int)$l['id'], 'store_id' => (int)$l['store_id'], 'store_name' => $l['store_name'], 'marketplace' => $l['marketplace'],
                'external_id' => $l['external_id'], 'sku' => $l['sku'], 'barcode' => $l['barcode'], 'title' => $l['title'],
                'list_price' => Fmt::m($l['list_price']), 'commission_pct' => Fmt::pct($l['commission_bp'])];
        return $out;
    }

    public static function find(int $id): array
    {
        return self::db()->one("SELECT p.*, (SELECT MAX(cv.created_at) FROM cost_versions cv WHERE cv.product_id=p.id) cost_updated_at FROM products p WHERE p.id=?", [$id]) ?? throw HttpError::notFound('Ürün');
    }

    public static function detail(int $id): array
    {
        $p = self::find($id); $db = self::db();
        $versions = $db->all("SELECT * FROM cost_versions WHERE product_id=? ORDER BY valid_from DESC, id DESC", [$id]);
        $names = CostService::userNames(array_column($versions, 'created_by'));
        $f = Filters::fromQuery([], 30); $pj = [];
        $period = $db->one("SELECT pp.* FROM products p " . self::periodJoin($f, $pj) . " WHERE p.id=?", [...$pj, $id]) ?? [];
        return ['product' => self::present($p, self::listingsFor([$id])[$id] ?? []) + [
            'cost_versions' => array_map(fn($v) => CostService::present($v, $names), $versions),
            'last_30_days' => self::periodOut($period + ['units_sold' => null, 'complete_lines' => null, 'incomplete_lines' => null]) + ['from' => $f->from, 'to' => $f->to],
            'created_at' => $p['created_at'], 'updated_at' => $p['updated_at'],
        ]];
    }

    /** Doğrulama: oluşturma ($partial=false) ya da kısmi güncelleme */
    public static function validate(array $d, bool $partial, ?int $selfId = null): array
    {
        $err = []; $set = [];
        $has = fn($k) => array_key_exists($k, $d);
        if (!$partial || $has('sku')) { $v = Input::str($d, 'sku', $err, 120, !$partial); if (!isset($err['sku'])) $set['sku'] = $v; }
        if (!$partial || $has('name')) { $v = Input::str($d, 'name', $err, 400, true); if (!isset($err['name'])) $set['name'] = $v; }
        foreach (['barcode' => 120, 'brand' => 160, 'category' => 200, 'image_url' => 500] as $k => $len) if ($has($k)) { $v = Input::str($d, $k, $err, $len); if (!isset($err[$k])) $set[$k] = $v; }
        if ($has('vat_pct')) { $v = Input::pct($d, 'vat_pct', $err, false, 0, 10000); if (!isset($err['vat_pct'])) $set['vat_bp'] = $v ?? 2000; }
        if ($has('desi')) { $v = Input::money($d, 'desi', $err); if (!isset($err['desi'])) $set['desi'] = $v; }
        foreach (['is_manufactured', 'active'] as $k) if ($has($k)) { $b = Input::bool($d[$k]); if ($b === null) $err[$k] = 'Evet/hayır değeri girin.'; else $set[$k] = $b ? 1 : 0; }
        if (isset($set['image_url']) && $set['image_url'] !== null && !preg_match('#^https?://#i', $set['image_url'])) $err['image_url'] = 'Görsel adresi http(s):// ile başlamalı.';
        if (isset($set['sku']) && $set['sku'] !== null && self::db()->val("SELECT id FROM products WHERE sku=? AND id<>?", [$set['sku'], $selfId ?? 0])) $err['sku'] = 'Bu stok koduyla (SKU) kayıtlı bir ürün var.';
        if ($partial && array_key_exists('sku', $set) && $set['sku'] === null) $err['sku'] = 'Stok kodu (SKU) boş bırakılamaz.';
        Input::fail($err);
        return $set;
    }

    public static function create(array $d): int
    {
        $set = self::validate($d, false);
        $now = date('Y-m-d H:i:s');
        return self::db()->insert('products', $set + ['vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
    }

    public static function update(int $id, array $d, ?int $userId): void
    {
        $before = self::find($id);
        $set = self::validate($d, true, $id);
        if (!$set) return;
        $db = self::db();
        $db->tx(function (Db $db) use ($id, $set, $before, $userId) {
            $db->update('products', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
            $db->insert('change_log', ['entity' => 'product', 'entity_id' => (string)$id, 'action' => 'update',
                'before_data' => array_intersect_key($before, $set), 'after_data' => $set, 'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
    }

    /** SKU, sonra barkod ile eşleştirme (barkod birden fazla ürüne aitse belirsiz → null + $ambiguous) */
    public static function match(?string $sku, ?string $barcode, bool &$ambiguous = false): ?int
    {
        $db = self::db(); $ambiguous = false;
        if ($sku !== null && $sku !== '') { $id = $db->val("SELECT id FROM products WHERE sku=?", [$sku]); if ($id) return (int)$id; }
        if ($barcode !== null && $barcode !== '') {
            $ids = array_column($db->all("SELECT id FROM products WHERE barcode=? LIMIT 2", [$barcode]), 'id');
            if (count($ids) === 1) return (int)$ids[0];
            if (count($ids) > 1) $ambiguous = true;
        }
        return null;
    }
}
