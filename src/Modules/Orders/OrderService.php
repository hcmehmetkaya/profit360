<?php
declare(strict_types=1);

namespace Profit360\Modules\Orders;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Alerts\AlertSettings;
use Profit360\Modules\Catalog\Support\Filters;
use Profit360\Modules\Catalog\Support\Fmt;
use Profit360\Modules\Catalog\Support\Input;
use Profit360\Modules\ProfitEngine\ProfitEngine;
use Profit360\Modules\ProfitEngine\ProfitService;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Sipariş listesi / detayı. Kâr burada HESAPLANMAZ: order_profit (ProfitService çıktısı) okunur.
 * Eksik verili (INCOMPLETE) ya da henüz hesaplanmamış siparişler kâr toplamlarına katılmaz, ayrıca sayılır.
 */
final class OrderService
{
    public const STATUS_LABELS = [
        'CREATED' => 'Oluşturuldu', 'PROCESSING' => 'Hazırlanıyor', 'SHIPPED' => 'Kargoda', 'DELIVERED' => 'Teslim edildi', 'CANCELLED' => 'İptal edildi',
        'RETURNED' => 'İade edildi', 'PARTIALLY_RETURNED' => 'Kısmi iade', 'UNDELIVERED' => 'Teslim edilemedi',
    ];

    public const COMPONENT_LABELS = [
        'product_cost' => 'Ürün maliyeti', 'commission' => 'Komisyon', 'shipping' => 'Kargo', 'service_fee' => 'Hizmet bedeli', 'packaging' => 'Ambalaj',
        'return_cost' => 'İade maliyeti', 'ad_cost' => 'Reklam', 'other_direct' => 'Diğer kesinti / alacak', 'withholding' => 'Stopaj (mahsup edilebilir, gider değil)',
        'seller_discount' => 'Satıcı indirimi', 'marketplace_discount' => 'Pazaryeri indirimi (satıcı gelirini azaltmaz)',
    ];

    public const FLAG_LABELS = [
        'unclassified_deduction' => 'Sınıflandırılamayan kesinti — inceleme gerekli', 'revenue_mismatch' => 'Hakediş satış tutarı sipariş tutarıyla uyuşmuyor',
        'payout_mismatch' => 'Ödenen tutar beklenen hakedişten farklı',
        'settlement_revenue_pending' => 'Bazı indirim / kupon hakedişleri henüz gelmedi (gelir sipariş verisinden)',
        'unclassified_credit_excluded' => 'Sınıflandırılamayan alacak kâra katılmadı — inceleme gerekli',
    ];

    private const SORT = [
        'order_date' => 'o.order_date', 'order_number' => 'o.order_number', 'net_sales' => 'op.net_sales', 'sales_incl_vat' => 'op.sales_incl_vat',
        'contribution_profit' => 'op.contribution_profit', 'profit' => 'op.contribution_profit', 'margin_pct' => 'op.contribution_margin_bp', 'status' => 'o.status',
    ];

    private const COMPLETE = "op.id IS NOT NULL AND op.status <> 'INCOMPLETE'";

    private static function db(): Db { return Database::tenant(); }

    /** @return array{0:string,1:array,2:Filters} [FROM+WHERE, params] */
    public static function query(array $q): array
    {
        $f = Filters::fromQuery($q);
        $p = [];
        $sql = " FROM orders o LEFT JOIN stores s ON s.id=o.store_id LEFT JOIN order_profit op ON op.order_id=o.id AND op.is_current=1 WHERE 1=1";
        $sql .= $f->dateSql('o.order_date', $p) . $f->storeSql('o.store_id', $p);
        if ($f->productId) { $sql .= " AND EXISTS (SELECT 1 FROM order_lines l WHERE l.order_id=o.id AND l.product_id=?)"; $p[] = $f->productId; }
        if ($f->category || $f->brand) {
            $sql .= " AND EXISTS (SELECT 1 FROM order_lines l JOIN products pr ON pr.id=l.product_id WHERE l.order_id=o.id";
            if ($f->category) { $sql .= " AND pr.category=?"; $p[] = $f->category; }
            if ($f->brand) { $sql .= " AND pr.brand=?"; $p[] = $f->brand; }
            $sql .= ")";
        }
        if ($f->q) {
            $l = Input::like($f->q);
            $sql .= " AND (o.order_number LIKE ? OR EXISTS (SELECT 1 FROM order_lines l WHERE l.order_id=o.id AND (l.sku LIKE ? OR l.barcode LIKE ? OR l.name LIKE ?)))";
            array_push($p, $l, $l, $l, $l);
        }
        $st = array_values(array_intersect(array_map('strtoupper', Input::strings($q['status'] ?? null)), array_keys(self::STATUS_LABELS)));
        if (isset($q['status']) && $q['status'] !== '' && !$st) throw HttpError::validation(['status' => 'Geçersiz sipariş durumu.']);
        if ($st) { $sql .= " AND o.status IN (" . Db::in($st) . ")"; $p = [...$p, ...$st]; }
        $ps = array_values(array_intersect(array_map('strtoupper', Input::strings($q['profit_status'] ?? null)), array_keys(ProfitEngine::STATUS_LABELS)));
        if (isset($q['profit_status']) && $q['profit_status'] !== '' && !$ps) throw HttpError::validation(['profit_status' => 'Geçersiz kârlılık durumu.']);
        if ($ps) { $sql .= " AND op.status IN (" . Db::in($ps) . ")"; $p = [...$p, ...$ps]; }
        if (isset($q['profitability']) && $q['profitability'] !== '') {
            $th = AlertSettings::lowMarginThresholdBp();
            $sql .= match ((string)$q['profitability']) {
                'loss' => " AND " . self::COMPLETE . " AND op.contribution_profit < 0",
                'low' => " AND " . self::COMPLETE . " AND op.contribution_profit >= 0 AND op.contribution_margin_bp IS NOT NULL AND op.contribution_margin_bp < $th",
                'healthy' => " AND " . self::COMPLETE . " AND op.contribution_profit >= 0 AND (op.contribution_margin_bp IS NULL OR op.contribution_margin_bp >= $th)",
                'missing' => " AND (op.id IS NULL OR op.status = 'INCOMPLETE' OR op.contribution_profit IS NULL)",
                default => throw HttpError::validation(['profitability' => 'Geçersiz değer. loss, low, healthy ya da missing olmalı.']),
            };
        }
        if (!empty($q['flag']) && is_string($q['flag']) && isset(self::FLAG_LABELS[$q['flag']])) { $sql .= " AND JSON_CONTAINS(op.flags, ?)"; $p[] = json_encode($q['flag']); }
        return [$sql, $p, $f];
    }

    public static function list(array $q, int $page, int $per, int $offset): array
    {
        $db = self::db();
        [$from, $p, $f] = self::query($q);
        $order = Input::sort($q, self::SORT, 'order_date', 'desc');
        $nulls = str_starts_with($order, 'op.') ? '(' . explode(' ', $order)[0] . ' IS NULL), ' : '';
        $rows = $db->all("SELECT o.*, s.name store_name, " . self::profitCols() . " $from ORDER BY $nulls$order, o.id DESC LIMIT $per OFFSET $offset", $p);
        $t = $db->one("SELECT COUNT(*) n, SUM(" . self::COMPLETE . ") complete_n, SUM(op.status='INCOMPLETE') incomplete_n, SUM(op.id IS NULL) uncalculated_n,
                SUM(IF(" . self::COMPLETE . ", op.sales_incl_vat, 0)) sales_incl_vat, SUM(IF(" . self::COMPLETE . ", op.net_sales, 0)) net_sales,
                SUM(IF(" . self::COMPLETE . ", op.product_cost, 0)) product_cost, SUM(IF(" . self::COMPLETE . ", op.commission, 0)) commission,
                SUM(IF(" . self::COMPLETE . ", op.shipping, 0)) shipping, SUM(IF(" . self::COMPLETE . ", op.ad_cost, 0)) ad_cost,
                SUM(IF(" . self::COMPLETE . ", op.service_fee + op.packaging + op.return_cost + op.other_direct, 0)) other_costs,
                SUM(IF(" . self::COMPLETE . ", op.contribution_profit, 0)) contribution_profit,
                SUM(IF(" . self::COMPLETE . " AND op.contribution_profit < 0, 1, 0)) loss_n $from", $p);
        $complete = (int)$t['complete_n'];
        $totals = ['orders' => (int)$t['n'], 'complete_orders' => $complete, 'incomplete_orders' => (int)$t['incomplete_n'], 'uncalculated_orders' => (int)$t['uncalculated_n'], 'loss_orders' => (int)$t['loss_n']];
        foreach (['sales_incl_vat', 'net_sales', 'product_cost', 'commission', 'shipping', 'ad_cost', 'other_costs', 'contribution_profit'] as $k) $totals[$k] = Money::toDecimal((int)$t[$k]);
        $totals['margin_pct'] = $complete > 0 ? Fmt::margin((int)$t['contribution_profit'], (int)$t['net_sales']) : null;
        if ($complete === 0) $totals['contribution_profit'] = null;
        $items = self::itemsFor(array_map(fn($r) => (int)$r['id'], $rows));
        return [
            'data' => array_map(fn($r) => self::row($r, $items[(int)$r['id']] ?? []), $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$t['n'], 'totals' => $totals,
                'low_margin_threshold_pct' => Money::bpToDecimal(AlertSettings::lowMarginThresholdBp()),
                'note' => $totals['incomplete_orders'] + $totals['uncalculated_orders'] > 0 ? 'Eksik verili siparişler toplamlara dahil edilmedi.' : null],
        ];
    }

    private static function profitCols(): string
    {
        return "op.id profit_id, op.status profit_status, op.sales_incl_vat, op.net_sales, op.product_cost, op.commission, op.shipping, op.service_fee, op.packaging,
            op.return_cost, op.ad_cost, op.other_direct, op.contribution_profit, op.contribution_margin_bp, op.flags, op.missing";
    }

    /** @return array<int, array> sipariş → kalem özetleri */
    public static function itemsFor(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (self::db()->all("SELECT order_id, name, sku, barcode, qty, product_id FROM order_lines WHERE order_id IN (" . Db::in($ids) . ") ORDER BY id", $ids) as $l)
            $out[(int)$l['order_id']][] = ['name' => $l['name'], 'sku' => $l['sku'], 'barcode' => $l['barcode'], 'qty' => (int)$l['qty'], 'product_id' => $l['product_id'] === null ? null : (int)$l['product_id']];
        return $out;
    }

    public static function row(array $r, array $items): array
    {
        $calc = $r['profit_id'] !== null;
        $m = fn(string $k) => $calc ? Fmt::m($r[$k]) : null;
        $incomplete = $r['profit_status'] === ProfitEngine::INCOMPLETE;
        return [
            'id' => (int)$r['id'], 'order_number' => $r['order_number'], 'order_date' => $r['order_date'], 'marketplace' => $r['marketplace'],
            'store_id' => (int)$r['store_id'], 'store_name' => $r['store_name'], 'status' => $r['status'], 'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
            'items' => $items, 'item_count' => array_sum(array_column($items, 'qty')),
            'sales_incl_vat' => $m('sales_incl_vat'), 'net_sales' => $m('net_sales'), 'product_cost' => $m('product_cost'), 'commission' => $m('commission'),
            'shipping' => $m('shipping'), 'ad_cost' => $m('ad_cost'),
            'other_costs' => $calc ? Money::toDecimal((int)$r['service_fee'] + (int)$r['packaging'] + (int)$r['return_cost'] + (int)$r['other_direct']) : null,
            'contribution_profit' => $calc && !$incomplete ? Fmt::m($r['contribution_profit']) : null,
            'margin_pct' => $calc && !$incomplete ? Fmt::pct($r['contribution_margin_bp']) : null,
            'profit_status' => $r['profit_status'], 'profit_status_label' => $calc ? ProfitEngine::STATUS_LABELS[$r['profit_status']] ?? $r['profit_status'] : 'Hesaplanmadı',
            'profitability' => self::bucket($r),
            'flags' => $calc ? (json_decode((string)$r['flags'], true) ?: []) : [],
        ];
    }

    /** Renk kovası (frontend ile aynı kural): loss | low | healthy | missing */
    public static function bucket(array $r): string
    {
        if ($r['profit_id'] === null || $r['profit_status'] === ProfitEngine::INCOMPLETE || $r['contribution_profit'] === null) return 'missing';
        if ((int)$r['contribution_profit'] < 0) return 'loss';
        if ($r['contribution_margin_bp'] !== null && (int)$r['contribution_margin_bp'] < AlertSettings::lowMarginThresholdBp()) return 'low';
        return 'healthy';
    }

    public static function find(int $id): array
    {
        return self::db()->one("SELECT o.*, s.name store_name FROM orders o LEFT JOIN stores s ON s.id=o.store_id WHERE o.id=?", [$id]) ?? throw HttpError::notFound('Sipariş');
    }

    public static function detail(int $id): array
    {
        $o = self::find($id); $db = self::db();
        $ex = (new ProfitService($db))->explain($id);
        $lineRes = [];
        foreach ($ex['line_results'] ?? [] as $lr) $lineRes[(string)$lr['id']] = $lr;
        $lines = array_map(function ($l) use ($lineRes) {
            $r = $lineRes[(string)$l['id']] ?? null;
            return [
                'id' => (int)$l['id'], 'external_line_id' => $l['external_line_id'], 'product_id' => $l['product_id'] === null ? null : (int)$l['product_id'],
                'sku' => $l['sku'], 'barcode' => $l['barcode'], 'name' => $l['name'], 'qty' => (int)$l['qty'], 'unit_price' => Fmt::m($l['unit_price']),
                'seller_discount' => Fmt::m($l['seller_discount']), 'marketplace_discount' => Fmt::m($l['marketplace_discount']), 'vat_pct' => Fmt::pct($l['vat_bp']),
                'commission_pct' => Fmt::pct($l['commission_bp']), 'cancelled_qty' => (int)$l['cancelled_qty'], 'returned_qty' => (int)$l['returned_qty'],
                'return_resellable' => $l['return_resellable'] === null ? null : (bool)$l['return_resellable'], 'raw_status' => $l['raw_status'],
                'profit' => $r === null ? null : [
                    'kept_qty' => (int)$r['kept_qty'], 'gross_sales' => Fmt::m($r['gross_sales']), 'sales_incl_vat' => Fmt::m($r['sales_incl_vat']), 'output_vat' => Fmt::m($r['output_vat']),
                    'net_sales' => Fmt::m($r['net_sales']), 'unit_cost' => Fmt::m($r['unit_cost']), 'cost_version_id' => $r['cost_version_id'],
                    'product_cost' => $r['incomplete'] ? null : Fmt::m($r['product_cost']), 'commission' => Fmt::m($r['commission']), 'shipping' => Fmt::m($r['shipping']),
                    'service_fee' => Fmt::m($r['service_fee']), 'packaging' => Fmt::m($r['packaging']), 'return_cost' => Fmt::m($r['return_cost']),
                    'ad_cost' => Fmt::m($r['ad_cost']), 'other_direct' => Fmt::m($r['other_direct']), 'total_cost' => Fmt::m($r['total_cost']),
                    'contribution_profit' => Fmt::m($r['contribution_profit']), 'margin_pct' => Fmt::pct($r['contribution_margin_bp']), 'incomplete' => (bool)$r['incomplete'],
                ],
            ];
        }, $db->all("SELECT * FROM order_lines WHERE order_id=? ORDER BY id", [$id]));

        $profit = null;
        if ($ex) {
            $incomplete = $ex['status'] === ProfitEngine::INCOMPLETE;
            $totals = [];
            foreach (['gross_sales', 'seller_discount', 'marketplace_discount', 'sales_incl_vat', 'output_vat', 'net_sales', 'product_cost', 'commission', 'shipping', 'service_fee',
                'packaging', 'return_cost', 'ad_cost', 'other_direct', 'total_cost', 'contribution_profit', 'withholding', 'expected_payout', 'paid_amount'] as $k) $totals[$k] = Fmt::m($ex[$k]);
            $totals['margin_pct'] = Fmt::pct($ex['contribution_margin_bp']);
            if ($incomplete) { $totals['contribution_profit'] = null; $totals['margin_pct'] = null; $totals['total_cost'] = null; $totals['product_cost'] = null; }
            $totals['other_costs'] = Money::toDecimal((int)$ex['service_fee'] + (int)$ex['packaging'] + (int)$ex['return_cost'] + (int)$ex['other_direct']);
            // Pazaryeri ekranıyla karşılaştırma (KDV DAHİL): Trendyol "Net Tutar" = satış − komisyon; "Net Sipariş Tutarı" = beklenen hakediş.
            // Komisyon: siparişe bağlı gerçek komisyon hareketleri varsa onların toplamı, yoksa motorun KDV hariç komisyonu + %20.
            $comm = $db->one("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN vat_included=1 THEN amount ELSE amount + ROUND(amount * vat_bp / 10000) END),0) s
                FROM fin_transactions WHERE order_id=? AND type='COMMISSION'", [$id]);
            $commIncl = (int)$comm['n'] > 0 ? -(int)$comm['s'] : Money::incVat((int)$ex['commission'], 2000);
            $afterComm = (int)$ex['sales_incl_vat'] - $commIncl;
            $totals['marketplace_view'] = [
                'sales_incl_vat' => Money::toDecimal((int)$ex['sales_incl_vat']), 'commission_incl_vat' => Money::toDecimal($commIncl),
                'commission_basis' => (int)$comm['n'] > 0 ? 'actual' : 'estimated', 'after_commission' => Money::toDecimal($afterComm),
                'other_deductions_incl_vat' => Money::toDecimal($afterComm - (int)$ex['expected_payout']), 'expected_payout' => Money::toDecimal((int)$ex['expected_payout']),
            ];
            $totals += ['units_sold' => (int)$ex['units_sold'], 'units_returned' => (int)$ex['units_returned'], 'units_cancelled' => (int)$ex['units_cancelled']];
            $profit = [
                'totals' => $totals, 'status' => $ex['status'], 'status_label' => $ex['status_label'], 'profitability' => self::bucket(['profit_id' => $ex['id'], 'profit_status' => $ex['status'],
                    'contribution_profit' => $ex['contribution_profit'], 'contribution_margin_bp' => $ex['contribution_margin_bp']]),
                'missing' => $ex['missing'], 'missing_labels' => array_map([self::class, 'missingLabel'], $ex['missing']),
                'flags' => $ex['flags'], 'flag_labels' => array_map(fn($f) => self::FLAG_LABELS[$f] ?? $f, $ex['flags']),
                'trace' => array_map(fn($t) => [
                    'component' => $t['component'], 'component_label' => self::COMPONENT_LABELS[$t['component']] ?? $t['component'], 'amount' => Money::toDecimal((int)$t['amount']),
                    'basis' => $t['basis'], 'basis_label' => ['actual' => 'Gerçek', 'estimated' => 'Tahmini', 'rule' => 'Kural', 'allocated' => 'Dağıtılmış'][$t['basis']] ?? $t['basis'],
                    'refs' => $t['refs'], 'note' => $t['note'], 'line_id' => $t['line_id'] === null ? null : (int)$t['line_id'],
                ], $ex['trace']),
                'engine_version' => $ex['engine_version'], 'calc_version' => (int)$ex['calc_version'], 'computed_at' => $ex['computed_at'], 'reason' => $ex['reason'],
                'history' => array_map(fn($h) => ['calc_version' => (int)$h['calc_version'], 'status' => $h['status'], 'status_label' => ProfitEngine::STATUS_LABELS[$h['status']] ?? $h['status'],
                    'contribution_profit' => $h['status'] === ProfitEngine::INCOMPLETE ? null : Fmt::m($h['contribution_profit']), 'engine_version' => $h['engine_version'], 'reason' => $h['reason'], 'computed_at' => $h['computed_at']], $ex['history']),
            ];
        }
        $tx = array_map(fn($t) => [
            'id' => (int)$t['id'], 'type' => $t['type'], 'type_label' => TxType::LABELS[$t['type']] ?? $t['type'], 'raw_type' => $t['raw_type'], 'amount' => Money::toDecimal((int)$t['amount']),
            'vat_included' => (bool)$t['vat_included'], 'barcode' => $t['barcode'], 'tx_date' => $t['tx_date'], 'due_date' => $t['due_date'], 'payment_date' => $t['payment_date'],
            'is_paid' => (bool)$t['is_paid'], 'description' => $t['description'], 'needs_review' => (bool)$t['needs_review'],
        ], $db->all("SELECT * FROM fin_transactions WHERE order_id=? ORDER BY tx_date, id", [$id]));

        return [
            'order' => [
                'id' => (int)$o['id'], 'order_number' => $o['order_number'], 'order_date' => $o['order_date'], 'marketplace' => $o['marketplace'], 'store_id' => (int)$o['store_id'],
                'store_name' => $o['store_name'], 'status' => $o['status'], 'status_label' => self::STATUS_LABELS[$o['status']] ?? $o['status'], 'raw_status' => $o['raw_status'],
                'package_count' => (int)$o['package_count'], 'cargo_provider' => $o['cargo_provider'], 'customer_city' => $o['customer_city'], 'delivered_at' => $o['delivered_at'],
                'source' => $o['source'], 'currency' => $o['currency'],
            ],
            'lines' => $lines, 'profit' => $profit, 'transactions' => $tx,
        ];
    }

    public static function missingLabel(string $m): string
    {
        [$k, $v] = array_pad(explode(':', $m, 2), 2, '');
        return match ($k) {
            'cost' => "Ürün maliyeti eksik: $v",
            'product' => "Ürün eşleşmesi yok: $v",
            'commission_rule' => "Komisyon oranı bilinmiyor: $v",
            'shipping_rule' => 'Kargo tahmini tanımlı değil (mağaza kârlılık kuralları)',
            'service_fee_rule' => 'Hizmet bedeli tahmini tanımlı değil (mağaza kârlılık kuralları)',
            'return_shipping_rule' => 'İade kargo tahmini tanımlı değil (mağaza kârlılık kuralları)',
            default => $m,
        };
    }

    public static function recalculate(int $id, string $reason = 'manual'): array
    {
        self::find($id);
        return (new ProfitService(self::db()))->recalculateOrders([$id], $reason);
    }

    /** Manuel iade düzeltmesi: change_log + yeniden hesap */
    public static function correctLine(int $orderId, int $lineId, array $d, ?int $userId): void
    {
        $db = self::db();
        self::find($orderId);
        $l = $db->one("SELECT * FROM order_lines WHERE id=? AND order_id=?", [$lineId, $orderId]) ?? throw HttpError::notFound('Sipariş kalemi');
        $set = []; $err = [];
        if (array_key_exists('returned_qty', $d)) {
            $v = $d['returned_qty'];
            $max = (int)$l['qty'] - (int)$l['cancelled_qty'];
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) $err['returned_qty'] = 'Tam sayı girin.';
            elseif ((int)$v < 0 || (int)$v > $max) $err['returned_qty'] = "İade adedi 0 ile $max arasında olmalı.";
            else $set['returned_qty'] = (int)$v;
        }
        if (array_key_exists('return_resellable', $d)) {
            if ($d['return_resellable'] === null) $set['return_resellable'] = null;
            elseif (($b = Input::bool($d['return_resellable'])) === null) $err['return_resellable'] = 'Evet/hayır değeri girin.';
            else $set['return_resellable'] = $b ? 1 : 0;
        }
        if (!$set && !$err) $err['returned_qty'] = 'Değiştirilecek bir alan gönderin.';
        Input::fail($err);
        $reason = isset($d['reason']) ? mb_substr(trim((string)$d['reason']), 0, 500) : null;
        $db->tx(function (Db $db) use ($lineId, $orderId, $set, $l, $userId, $reason) {
            $db->update('order_lines', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$lineId]);
            $before = ['returned_qty' => (int)$l['returned_qty'], 'return_resellable' => $l['return_resellable'] === null ? null : (int)$l['return_resellable']];
            $db->insert('change_log', ['entity' => 'order_line', 'entity_id' => (string)$lineId, 'action' => 'manual_return_correction',
                'before_data' => array_intersect_key($before, $set), 'after_data' => $set + ['order_id' => $orderId], 'reason' => $reason ?: null, 'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
        self::recalculate($orderId, 'correction');
    }

    /** Dışa aktarma satırları (filtreli, sayfa sayfa) */
    public static function exportRows(array $q): \Generator
    {
        $db = self::db();
        [$from, $p] = self::query($q);
        $order = Input::sort($q, self::SORT, 'order_date', 'desc');
        for ($off = 0; $off < \Profit360\Core\Spreadsheet::MAX_ROWS; $off += 1000) {
            $rows = $db->all("SELECT o.*, s.name store_name, " . self::profitCols() . " $from ORDER BY $order, o.id DESC LIMIT 1000 OFFSET $off", $p);
            if (!$rows) break;
            $items = self::itemsFor(array_map(fn($r) => (int)$r['id'], $rows));
            foreach ($rows as $r) {
                $x = self::row($r, $items[(int)$r['id']] ?? []);
                $x['items_text'] = implode(', ', array_map(fn($i) => ($i['sku'] ?: $i['barcode'] ?: $i['name']) . ' × ' . $i['qty'], $x['items']));
                $x['flags_text'] = implode(', ', array_map(fn($f) => self::FLAG_LABELS[$f] ?? $f, $x['flags']));
                yield $x;
            }
            if (count($rows) < 1000) break;
        }
    }

    public const EXPORT_COLUMNS = [
        ['key' => 'order_number', 'label' => 'Sipariş no', 'type' => 'text'], ['key' => 'order_date', 'label' => 'Sipariş tarihi', 'type' => 'date'],
        ['key' => 'marketplace', 'label' => 'Pazaryeri', 'type' => 'text'], ['key' => 'store_name', 'label' => 'Mağaza', 'type' => 'text'],
        ['key' => 'status_label', 'label' => 'Durum', 'type' => 'text'], ['key' => 'items_text', 'label' => 'Ürünler', 'type' => 'text'],
        ['key' => 'item_count', 'label' => 'Adet', 'type' => 'int'], ['key' => 'sales_incl_vat', 'label' => 'Satış (KDV dahil)', 'type' => 'money'],
        ['key' => 'net_sales', 'label' => 'Net satış (KDV hariç)', 'type' => 'money'], ['key' => 'product_cost', 'label' => 'Ürün maliyeti', 'type' => 'money'],
        ['key' => 'commission', 'label' => 'Komisyon', 'type' => 'money'], ['key' => 'shipping', 'label' => 'Kargo', 'type' => 'money'],
        ['key' => 'ad_cost', 'label' => 'Reklam', 'type' => 'money'], ['key' => 'other_costs', 'label' => 'Diğer giderler', 'type' => 'money'],
        ['key' => 'contribution_profit', 'label' => 'Katkı kârı', 'type' => 'money'], ['key' => 'margin_pct', 'label' => 'Marj (%)', 'type' => 'pct'],
        ['key' => 'profit_status_label', 'label' => 'Kâr durumu', 'type' => 'text'], ['key' => 'flags_text', 'label' => 'Uyarılar', 'type' => 'text'],
    ];
}
