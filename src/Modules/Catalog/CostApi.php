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

/** Maliyet uçlarının iş mantığı (yazma her zaman CostService::addVersion üzerinden). */
final class CostApi
{
    private static function db(): Db { return Database::tenant(); }

    public static function history(int $productId): array
    {
        ProductService::find($productId);
        $rows = self::db()->all("SELECT * FROM cost_versions WHERE product_id=? ORDER BY valid_from DESC, id DESC", [$productId]);
        $names = CostService::userNames(array_column($rows, 'created_by'));
        return ['data' => array_map(fn($v) => CostService::present($v, $names), $rows)];
    }

    public static function add(int $productId, array $d, int $userId, array $perms): array
    {
        ProductService::find($productId);
        $comp = CostService::parseComponents($d);
        $vf = isset($d['valid_from']) && $d['valid_from'] !== '' ? (string)$d['valid_from'] : null;
        $v = CostService::addVersion($productId, $comp, $vf, isset($d['reason']) ? (string)$d['reason'] : null, 'manual', $userId, $perms);
        $row = self::db()->one("SELECT * FROM cost_versions WHERE id=?", [$v['id']]);
        return ['cost_version' => CostService::present($row, CostService::userNames([$userId])), 'current_cost' => Fmt::m(self::db()->val("SELECT current_cost FROM products WHERE id=?", [$productId])),
            'recalculation' => 'queued'];
    }

    /** {items:[{product_id|sku|barcode, total|components}], valid_from?, reason?} — satır bazında hata raporu */
    public static function bulk(array $d, int $userId, array $perms): array
    {
        $items = $d['items'] ?? null;
        if (!is_array($items) || !$items) throw HttpError::validation(['items' => 'En az bir satır gönderin.']);
        if (count($items) > 5000) throw HttpError::validation(['items' => 'Tek seferde en fazla 5.000 satır gönderilebilir.']);
        $vf = isset($d['valid_from']) && $d['valid_from'] !== '' ? (string)$d['valid_from'] : null;
        $reason = isset($d['reason']) ? (string)$d['reason'] : null;
        $ok = []; $errors = [];
        foreach (array_values($items) as $i => $it) {
            if (!is_array($it)) { $errors[] = ['index' => $i, 'field' => 'item', 'message' => 'Geçersiz satır.']; continue; }
            try {
                $pid = self::resolveProduct($it);
                $comp = CostService::parseComponents($it);
                $v = CostService::addVersion($pid, $comp, isset($it['valid_from']) && $it['valid_from'] !== '' ? (string)$it['valid_from'] : $vf,
                    isset($it['reason']) ? (string)$it['reason'] : $reason, 'bulk', $userId, $perms);
                $ok[] = ['index' => $i, 'product_id' => $pid, 'cost_version_id' => $v['id'], 'total' => Money::toDecimal($v['total']), 'is_correction' => $v['is_correction']];
            } catch (HttpError $e) {
                $errors[] = ['index' => $i, 'field' => $e->fields ? (string)array_key_first($e->fields) : 'item', 'message' => $e->fields ? (string)array_values($e->fields)[0] : $e->getMessage()];
            }
        }
        return ['created' => count($ok), 'items' => $ok, 'errors' => $errors];
    }

    private static function resolveProduct(array $it): int
    {
        if (!empty($it['product_id'])) {
            $id = (string)$it['product_id'];
            if (!ctype_digit($id) || !self::db()->val("SELECT id FROM products WHERE id=?", [(int)$id])) throw HttpError::validation(['product_id' => 'Ürün bulunamadı.']);
            return (int)$id;
        }
        $amb = false;
        $pid = ProductService::match(isset($it['sku']) ? trim((string)$it['sku']) : null, isset($it['barcode']) ? trim((string)$it['barcode']) : null, $amb);
        if ($amb) throw HttpError::validation(['barcode' => 'Bu barkod birden fazla ürüne ait; SKU ile eşleştirin.']);
        if (!$pid) throw HttpError::validation(['sku' => 'Ürün bulunamadı (SKU / barkod).']);
        return $pid;
    }

    /** {product_ids?:[]|filtreler, change_pct, reason, valid_from?} */
    public static function percent(array $d, int $userId, array $perms): array
    {
        $err = [];
        $bp = Input::pct($d, 'change_pct', $err, true, -9999, 100000);
        $reason = Input::str($d, 'reason', $err, 500, true);
        if ($bp === 0) $err['change_pct'] = 'Değişim oranı sıfır olamaz.';
        Input::fail($err);
        $db = self::db();
        if (array_key_exists('product_ids', $d) && $d['product_ids'] !== null) {
            $ids = Input::ids($d['product_ids']);
            if (!$ids) throw HttpError::validation(['product_ids' => 'En az bir ürün seçin.']);
            $ids = array_map('intval', array_column($db->all("SELECT id FROM products WHERE id IN (" . Db::in($ids) . ")", $ids), 'id'));
        } else {
            $filters = is_array($d['filters'] ?? null) ? $d['filters'] : $d;
            $f = Filters::fromQuery($filters);
            $p = []; $w = ProductService::where($f, array_diff_key($filters, ['missing_cost' => 1]), $p);
            $ids = array_map('intval', array_column($db->all("SELECT p.id FROM products p$w", $p), 'id'));
        }
        if (count($ids) > 10000) throw HttpError::validation(['product_ids' => 'Tek seferde en fazla 10.000 ürün güncellenebilir.']);
        $vf = isset($d['valid_from']) && $d['valid_from'] !== '' ? (string)$d['valid_from'] : date('Y-m-d H:i:s');
        $out = []; $skipped = []; $errors = [];
        foreach ($ids as $pid) {
            $cur = CostService::currentVersion($pid);
            if (!$cur) { $skipped[] = ['product_id' => $pid, 'message' => 'Güncel maliyeti olmayan ürün atlandı.']; continue; }
            $new = CostService::applyPercent($cur, $bp);
            try {
                $v = CostService::addVersion($pid, $new, $vf, $reason, 'percent', $userId, $perms);
                $out[] = ['product_id' => $pid, 'old_total' => Money::toDecimal((int)$cur['total']), 'new_total' => Money::toDecimal($v['total']), 'cost_version_id' => $v['id']];
            } catch (HttpError $e) {
                // izin/gerekçe hataları tüm ürünler için aynıdır: ilk hatada dur
                if ($e->status === 403 || $e->status === 402) throw $e;
                $errors[] = ['product_id' => $pid, 'message' => $e->fields ? (string)array_values($e->fields)[0] : $e->getMessage()];
            }
        }
        return ['updated' => count($out), 'change_pct' => Money::bpToDecimal($bp), 'items' => $out, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** Maliyeti eksik ürünler + etkilediği sipariş sayısı / ciro (order_line_profit INCOMPLETE ve product_cost NULL) */
    public static function missing(array $query, int $page, int $per, int $offset): array
    {
        $db = self::db();
        $f = Filters::fromQuery($query);
        $pa = []; $aff = "SELECT product_id, COUNT(DISTINCT order_id) orders, SUM(kept_qty + returned_qty) units, SUM(net_sales) net_sales, SUM(sales_incl_vat) sales_incl_vat,
                MIN(order_date) first_order_date, MAX(order_date) last_order_date
            FROM order_line_profit WHERE status='INCOMPLETE' AND product_cost IS NULL AND product_id IS NOT NULL" . $f->dateSql('order_date', $pa) . $f->storeSql('store_id', $pa) . " GROUP BY product_id";
        $pw = []; $w = ProductService::where($f, [], $pw);
        $w .= " AND (p.current_cost IS NULL OR a.product_id IS NOT NULL)";
        $from = "FROM products p LEFT JOIN ($aff) a ON a.product_id=p.id $w";
        $total = (int)$db->val("SELECT COUNT(*) $from", [...$pa, ...$pw]);
        $rows = $db->all("SELECT p.id, p.sku, p.barcode, p.name, p.brand, p.category, p.current_cost, a.orders, a.units, a.net_sales, a.sales_incl_vat, a.first_order_date, a.last_order_date
            $from ORDER BY COALESCE(a.net_sales, 0) DESC, p.id LIMIT $per OFFSET $offset", [...$pa, ...$pw]);
        $p2 = [];
        $sum = $db->one("SELECT COUNT(DISTINCT order_id) orders, COALESCE(SUM(net_sales),0) net_sales FROM order_line_profit WHERE status='INCOMPLETE' AND product_cost IS NULL AND product_id IS NOT NULL"
            . $f->dateSql('order_date', $p2) . $f->storeSql('store_id', $p2), $p2);
        $p3 = [];
        $unmatched = $db->one("SELECT COUNT(*) lines_count, COUNT(DISTINCT order_id) orders FROM order_line_profit WHERE product_id IS NULL" . $f->dateSql('order_date', $p3) . $f->storeSql('store_id', $p3), $p3);
        return [
            'data' => array_map(fn($r) => [
                'product_id' => (int)$r['id'], 'sku' => $r['sku'], 'barcode' => $r['barcode'], 'name' => $r['name'], 'brand' => $r['brand'], 'category' => $r['category'],
                'has_any_cost' => $r['current_cost'] !== null, 'affected_orders' => (int)($r['orders'] ?? 0), 'affected_units' => (int)($r['units'] ?? 0),
                'affected_net_sales' => Money::toDecimal((int)($r['net_sales'] ?? 0)), 'affected_sales_incl_vat' => Money::toDecimal((int)($r['sales_incl_vat'] ?? 0)),
                'first_order_date' => $r['first_order_date'], 'last_order_date' => $r['last_order_date'],
            ], $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total,
                'affected_orders' => (int)$sum['orders'], 'affected_net_sales' => Money::toDecimal((int)$sum['net_sales']),
                'unmatched_lines' => (int)$unmatched['lines_count'], 'unmatched_orders' => (int)$unmatched['orders'],
                'note' => 'Maliyeti eksik ürün içeren siparişlerin kârı hesaplanamaz (Eksik verili). Maliyet girildiğinde bu siparişler otomatik yeniden hesaplanır.'],
        ];
    }

    /**
     * Maliyeti eksik ürünler için doldurulacak Excel şablonu (V0.8.2). Sütun başlıkları maliyet içe aktarımıyla birebir aynıdır;
     * dosya doldurulup Maliyet Merkezi → İçe aktar ile yüklenir. Sıralama: kâr hesabına giremeyen net satış (en geniş tarih aralığı).
     * İlk maliyet tarih boş bırakılırsa tüm geçmiş siparişlere uygulanır (CostService::INITIAL_VALID_FROM).
     */
    public static function missingTemplate(string $format): \Profit360\Core\Http\Response
    {
        $from = date('Y-m-d', strtotime('-' . (\Profit360\Modules\Reports\Filters::MAX_DAYS - 1) . ' days'));
        $all = self::missing(['date_from' => $from, 'date_to' => date('Y-m-d')], 1, 5000, 0)['data'];
        $db = self::db();
        $recent = [];
        foreach ($db->all("SELECT product_id, SUM(kept_qty) units, SUM(net_sales) ns FROM order_line_profit WHERE product_id IS NOT NULL AND order_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) GROUP BY product_id") as $r)
            $recent[(int)$r['product_id']] = [(int)$r['units'], (int)$r['ns']];
        $price = [];
        foreach ($db->all("SELECT product_id, MAX(list_price) lp FROM product_listings WHERE product_id IS NOT NULL GROUP BY product_id") as $r) $price[(int)$r['product_id']] = $r['lp'] === null ? null : (int)$r['lp'];
        $cols = [
            ['key' => 'sku', 'label' => 'Stok kodu (SKU)', 'type' => 'text'], ['key' => 'barcode', 'label' => 'Barkod', 'type' => 'text'],
            ['key' => 'total', 'label' => 'Birim maliyet (KDV hariç)', 'type' => 'text'], ['key' => 'purchase', 'label' => 'Alış maliyeti', 'type' => 'text'],
            ['key' => 'packaging', 'label' => 'Ambalaj', 'type' => 'text'], ['key' => 'freight', 'label' => 'Nakliye', 'type' => 'text'],
            ['key' => 'valid_from', 'label' => 'Geçerlilik başlangıcı', 'type' => 'text'], ['key' => 'reason', 'label' => 'Gerekçe', 'type' => 'text'],
            ['key' => 'info_name', 'label' => 'BİLGİ: Ürün adı', 'type' => 'text'], ['key' => 'info_price', 'label' => 'BİLGİ: Satış fiyatı (KDV dahil)', 'type' => 'money'],
            ['key' => 'info_units90', 'label' => 'BİLGİ: Son 90 gün satılan adet', 'type' => 'int'], ['key' => 'info_ns90', 'label' => 'BİLGİ: Son 90 gün net satış', 'type' => 'money'],
            ['key' => 'info_blocked', 'label' => 'BİLGİ: Kâra giremeyen net satış', 'type' => 'money'],
        ];
        $rows = array_map(fn($r) => ['sku' => $r['sku'], 'barcode' => $r['barcode'], 'info_name' => $r['name'],
            'info_price' => isset($price[$r['product_id']]) ? Money::toDecimal($price[$r['product_id']]) : null,
            'info_units90' => $recent[$r['product_id']][0] ?? 0, 'info_ns90' => Money::toDecimal($recent[$r['product_id']][1] ?? 0),
            'info_blocked' => $r['affected_net_sales']], $all);
        $name = 'eksik-maliyetler-' . date('Y-m-d');
        if ($format === 'csv') return \Profit360\Core\Http\Response::download(\Profit360\Core\Spreadsheet::csv($cols, $rows), "$name.csv", 'text/csv; charset=utf-8');
        return \Profit360\Core\Http\Response::download(\Profit360\Core\Spreadsheet::xlsx($cols, $rows, 'Eksik maliyetler'), "$name.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    /** Maliyet değişim raporu: her sürüm, bir önceki (geçerlilik sırasına göre) sürümle karşılaştırılır. */
    public static function changes(array $query, int $page, int $per, int $offset): array
    {
        $db = self::db();
        $f = Filters::fromQuery($query);
        $p = [];
        $w = " WHERE 1=1" . $f->dateSql('cv.created_at', $p);
        if ($f->productId) { $w .= " AND cv.product_id=?"; $p[] = $f->productId; }
        if ($f->q) { $w .= " AND (pr.name LIKE ? OR pr.sku LIKE ? OR pr.barcode LIKE ?)"; $l = Input::like($f->q); array_push($p, $l, $l, $l); }
        if ($f->brand) { $w .= " AND pr.brand=?"; $p[] = $f->brand; }
        if ($f->category) { $w .= " AND pr.category=?"; $p[] = $f->category; }
        if (isset($query['is_correction']) && ($b = Input::bool($query['is_correction'])) !== null) { $w .= " AND cv.is_correction=?"; $p[] = $b ? 1 : 0; }
        if (!empty($query['source']) && in_array($query['source'], CostService::SOURCES, true)) { $w .= " AND cv.source=?"; $p[] = $query['source']; }
        $from = "FROM cost_versions cv JOIN products pr ON pr.id=cv.product_id $w";
        $total = (int)$db->val("SELECT COUNT(*) $from", $p);
        $rows = $db->all("SELECT cv.*, pr.sku, pr.name product_name,
                (SELECT x.total FROM cost_versions x WHERE x.product_id=cv.product_id AND (x.valid_from < cv.valid_from OR (x.valid_from = cv.valid_from AND x.id < cv.id)) ORDER BY x.valid_from DESC, x.id DESC LIMIT 1) previous_total
            $from ORDER BY cv.created_at DESC, cv.id DESC LIMIT $per OFFSET $offset", $p);
        $names = CostService::userNames(array_column($rows, 'created_by'));
        return ['data' => array_map(function ($r) use ($names) {
            $prev = $r['previous_total'] === null ? null : (int)$r['previous_total'];
            return CostService::present($r, $names) + ['product_id' => (int)$r['product_id'], 'sku' => $r['sku'], 'product_name' => $r['product_name'],
                'previous_total' => Fmt::m($prev), 'change' => $prev === null ? null : Money::toDecimal((int)$r['total'] - $prev),
                'change_pct' => $prev === null || $prev === 0 ? null : Money::bpToDecimal(Money::ratioBp((int)$r['total'] - $prev, $prev))];
        }, $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total]];
    }
}
