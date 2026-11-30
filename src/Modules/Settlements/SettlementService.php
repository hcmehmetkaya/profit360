<?php
declare(strict_types=1);

namespace Profit360\Modules\Settlements;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\ProfitEngine\TxType;
use Profit360\Modules\Reports\DataQuality;
use Profit360\Modules\Reports\Filters;
use Profit360\Modules\Reports\Metrics;

/**
 * Hakediş ve mutabakat. Hakediş (tahsilat) ve ödeme (nakit) kâr DEĞİLDİR; burada yalnız beklenen / gerçekleşen tutarlar izlenir.
 * Dil kuralı: fark asla "hatalı kesinti" olarak adlandırılmaz → "Açıklanamayan fark — inceleme gerekli"; doğrulanamayan tutarlar "Tahmini".
 * Yazma kapsamı: fin_transactions inceleme alanları (needs_review, review_note, reviewed_by, reviewed_at) ve payouts eşleştirme alanları.
 */
final class SettlementService
{
    public const TOLERANCE = 100;   // kuruş
    public const STATUS_LABELS = ['matched' => 'Eşleşti', 'difference' => 'Açıklanamayan fark — inceleme gerekli', 'unmatched' => 'Eşleşmedi (bağlı hareket bulunamadı)'];
    public const RESOLUTIONS = ['explained' => 'Açıklandı', 'dispute_opened' => 'İtiraz açıldı', 'ignored' => 'Yok sayıldı'];
    public const UNEXPLAINED_LABEL = 'Açıklanamayan kesinti — inceleme gerekli';
    public const UNCLASSIFIED_LABEL = 'Sınıflandırılamayan hareket — inceleme gerekli';

    private static function db(): Db { return Database::tenant(); }

    /**
     * Ödeme eşleştirme: her ödeme için beklenen = aynı mağaza + payment_ref'e sahip PAYMENT dışı hareketlerin toplamı.
     * |fark| ≤ 100 kuruş → matched; aksi → difference; bağlı hareket yoksa → unmatched. Tek UPDATE (N+1 yok).
     * Ayrıca incelenmemiş "diğer kesinti" hareketleri inceleme kuyruğuna işaretlenir.
     */
    public static function matchPayouts(): array
    {
        $db = self::db();
        $db->q("UPDATE payouts p
            LEFT JOIN (SELECT t.store_id, t.payment_ref, SUM(t.amount) s FROM fin_transactions t
                       WHERE t.type NOT IN ('PAYMENT','INFO') AND t.payment_ref IS NOT NULL GROUP BY t.store_id, t.payment_ref) e ON e.store_id=p.store_id AND e.payment_ref=p.payment_ref
            SET p.expected_amount = e.s,
                p.difference = IF(e.s IS NULL, NULL, p.amount - e.s),
                p.status = CASE WHEN e.s IS NULL THEN 'unmatched' WHEN ABS(p.amount - e.s) <= ? THEN 'matched' ELSE 'difference' END,
                p.updated_at = NOW()", [self::TOLERANCE]);
        $flagged = self::flagUnexplained();
        $stats = ['matched' => 0, 'difference' => 0, 'unmatched' => 0];
        foreach ($db->all("SELECT status, COUNT(*) n FROM payouts GROUP BY status") as $r) $stats[$r['status']] = (int)$r['n'];
        return $stats + ['flagged_for_review' => $flagged];
    }

    /** İncelenmemiş sınıflandırılamayan kesintileri kuyruğa işaretler (needs_review=1). */
    public static function flagUnexplained(): int
    {
        return self::db()->q("UPDATE fin_transactions SET needs_review=1 WHERE type=? AND reviewed_at IS NULL AND needs_review=0", [TxType::OTHER_DEDUCTION])->rowCount();
    }

    public static function summary(Filters $f): array
    {
        $db = self::db(); $today = date('Y-m-d');
        $p = [$today, $today];
        $byStoreOpen = $db->all("SELECT t.store_id, COALESCE(SUM(IF(t.due_date >= ?, t.amount, 0)),0) expected, COALESCE(SUM(IF(t.due_date < ?, t.amount, 0)),0) overdue
            FROM fin_transactions t WHERE t.is_paid=0 AND t.type NOT IN ('PAYMENT','INFO') AND t.due_date IS NOT NULL" . $f->storeSql('t.store_id', $p) . " GROUP BY t.store_id", $p);
        $p = [$f->from, $f->to];
        $byStorePay = $db->all("SELECT po.store_id, COALESCE(SUM(po.amount),0) received, COALESCE(SUM(IF(po.status='difference', po.difference, 0)),0) diff,
                SUM(po.status='difference') diff_n, SUM(po.status='unmatched') unmatched_n
            FROM payouts po WHERE po.payment_date BETWEEN ? AND ?" . $f->storeSql('po.store_id', $p) . " GROUP BY po.store_id", $p);
        $p = [$f->from, $f->to];
        $byStoreTxPay = $db->all("SELECT t.store_id, COALESCE(SUM(t.amount),0) received FROM fin_transactions t
            WHERE t.type='PAYMENT' AND t.tx_date >= ? AND t.tx_date < DATE_ADD(?, INTERVAL 1 DAY)" . $f->storeSql('t.store_id', $p) . "
              AND NOT EXISTS (SELECT 1 FROM payouts x WHERE x.store_id=t.store_id AND x.payment_ref=t.payment_ref) GROUP BY t.store_id", $p);
        $p = [$today];
        $upcoming = $db->all("SELECT t.due_date d, COALESCE(SUM(t.amount),0) a, COUNT(*) n FROM fin_transactions t
            WHERE t.due_date >= ? AND t.is_paid=0 AND t.type NOT IN ('PAYMENT','INFO')" . $f->storeSql('t.store_id', $p) . " GROUP BY t.due_date ORDER BY t.due_date LIMIT 60", $p);
        $p = [];
        $reviewCount = (int)$db->val("SELECT COUNT(*) FROM fin_transactions t WHERE t.needs_review=1" . $f->storeSql('t.store_id', $p), $p);

        $stores = DataQuality::stores(); $s = [];
        $row = function (int $id) use (&$s, $stores) { return $s[$id] ?? ['store_id' => $id, 'store_name' => $stores[$id]['name'] ?? ('Mağaza #' . $id), 'marketplace' => $stores[$id]['marketplace'] ?? null,
            'expected' => 0, 'overdue' => 0, 'received' => 0, 'difference' => 0, 'difference_payouts' => 0, 'unmatched_payouts' => 0]; };
        foreach ($byStoreOpen as $r) { $id = (int)$r['store_id']; $s[$id] = $row($id); $s[$id]['expected'] += (int)$r['expected']; $s[$id]['overdue'] += (int)$r['overdue']; }
        foreach ($byStorePay as $r) { $id = (int)$r['store_id']; $s[$id] = $row($id); $s[$id]['received'] += (int)$r['received']; $s[$id]['difference'] += (int)$r['diff'];
            $s[$id]['difference_payouts'] += (int)$r['diff_n']; $s[$id]['unmatched_payouts'] += (int)$r['unmatched_n']; }
        foreach ($byStoreTxPay as $r) { $id = (int)$r['store_id']; $s[$id] = $row($id); $s[$id]['received'] += (int)$r['received']; }
        ksort($s);
        $tot = ['expected' => 0, 'overdue' => 0, 'received' => 0, 'difference' => 0];
        foreach ($s as $x) foreach ($tot as $k => $_) $tot[$k] += $x[$k];
        $estimated = Metrics::estimatedPendingPayouts($f);
        $m = fn(int $v) => Money::toDecimal($v);
        return [
            'period' => ['from' => $f->from, 'to' => $f->to], 'as_of' => $today,
            'expected_total' => $m($tot['expected']), 'expected_basis' => 'confirmed',
            'expected_estimated_total' => $m($estimated), 'expected_estimated_basis' => 'estimated',
            'received_total' => $m($tot['received']), 'overdue_total' => $m($tot['overdue']), 'difference_total' => $m($tot['difference']),
            'review_count' => $reviewCount,
            'upcoming' => array_map(fn($r) => ['date' => $r['d'], 'amount' => $m((int)$r['a']), 'count' => (int)$r['n'], 'basis' => 'confirmed'], $upcoming),
            'by_store' => array_values(array_map(fn($x) => ['store_id' => $x['store_id'], 'store_name' => $x['store_name'], 'marketplace' => $x['marketplace'],
                'marketplace_label' => DataQuality::marketplaceLabel($x['marketplace']), 'expected' => $m($x['expected']), 'overdue' => $m($x['overdue']),
                'received' => $m($x['received']), 'difference' => $m($x['difference']), 'difference_payouts' => $x['difference_payouts'], 'unmatched_payouts' => $x['unmatched_payouts']], $s)),
            'labels' => [
                'expected_total' => 'Bekleyen hakediş (pazaryeri hareketlerinden, vadesi gelmemiş)',
                'expected_estimated_total' => 'Tahmini bekleyen hakediş (henüz hakediş hareketi gelmemiş siparişler — Tahmini)',
                'received_total' => 'Gerçekleşen ödemeler (dönemde)',
                'overdue_total' => 'Vadesi geçmiş, ödemesi görünmeyen hakediş',
                'difference_total' => 'Açıklanamayan fark — inceleme gerekli',
            ],
            'notes' => ['Hakediş ve ödemeler nakit/tahsilat bilgisidir; kâr değildir.',
                'Tahmini tutarlar kural tabanlıdır; pazaryeri hakediş hareketleri geldikçe kesinleşir.'],
        ];
    }

    private static function txRow(array $t, array $stores): array
    {
        $reason = null;
        if ((int)$t['needs_review'] === 1 || ($t['type'] === TxType::OTHER_DEDUCTION && $t['reviewed_at'] === null))
            $reason = $t['type'] === TxType::OTHER_DEDUCTION || (int)$t['amount'] < 0 ? self::UNEXPLAINED_LABEL : self::UNCLASSIFIED_LABEL;
        return [
            'id' => (int)$t['id'], 'store_id' => (int)$t['store_id'], 'store_name' => $stores[(int)$t['store_id']]['name'] ?? null,
            'marketplace' => $stores[(int)$t['store_id']]['marketplace'] ?? null,
            'type' => $t['type'], 'type_label' => TxType::LABELS[$t['type']] ?? $t['type'], 'raw_type' => $t['raw_type'],
            'amount' => Money::toDecimal((int)$t['amount']), 'amount_basis' => 'confirmed', 'vat_included' => (bool)$t['vat_included'],
            'tx_date' => $t['tx_date'], 'due_date' => $t['due_date'], 'payment_date' => $t['payment_date'], 'payment_ref' => $t['payment_ref'], 'is_paid' => (bool)$t['is_paid'],
            'order_number' => $t['order_number'], 'order_id' => $t['order_id'] === null ? null : (int)$t['order_id'], 'barcode' => $t['barcode'], 'description' => $t['description'],
            'needs_review' => (bool)$t['needs_review'], 'review_reason' => $reason, 'review_note' => $t['review_note'], 'reviewed_at' => $t['reviewed_at'],
            'review_resolution' => $t['last_resolution'] ?? null, 'review_resolution_label' => isset($t['last_resolution']) ? (self::RESOLUTIONS[$t['last_resolution']] ?? null) : null,
        ];
    }

    private const TX_SELECT = "SELECT t.*, lr.resolution last_resolution FROM fin_transactions t
        LEFT JOIN (SELECT r.tx_id, r.resolution FROM settlement_reviews r JOIN (SELECT tx_id, MAX(id) m FROM settlement_reviews GROUP BY tx_id) x ON x.m=r.id) lr ON lr.tx_id=t.id";

    /** Finans hareketleri listesi. Filtreler: type, is_paid, needs_review, due_from/due_to, date_from/date_to (tx_date, yalnız verilirse), store_id, marketplace, q. */
    public static function transactions(array $in, int $page, int $per): array
    {
        [$where, $p] = self::txWhere($in);
        $sort = ['tx_date' => 't.tx_date', 'due_date' => 't.due_date', 'amount' => 't.amount', 'id' => 't.id'][$in['sort'] ?? 'tx_date'] ?? 't.tx_date';
        $dir = strtolower((string)($in['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $db = self::db();
        $agg = $db->one("SELECT COUNT(*) n, COALESCE(SUM(t.amount),0) s FROM fin_transactions t WHERE $where", $p);
        $rows = $db->all(self::TX_SELECT . " WHERE $where ORDER BY $sort $dir, t.id $dir LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        $stores = DataQuality::stores();
        return ['data' => array_map(fn($t) => self::txRow($t, $stores), $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$agg['n'], 'totals' => ['amount' => Money::toDecimal((int)$agg['s'])]]];
    }

    private static function txWhere(array $in): array
    {
        $w = ['1=1']; $p = []; $err = [];
        if (($v = (string)($in['type'] ?? '')) !== '') {
            $types = array_filter(array_map('trim', explode(',', strtoupper($v))));
            foreach ($types as $t) if (!TxType::valid($t)) $err['type'] = 'Geçersiz hareket türü.';
            if ($types) { $w[] = 't.type IN (' . Db::in($types) . ')'; array_push($p, ...$types); }
        }
        foreach (['is_paid', 'needs_review'] as $k) if (isset($in[$k]) && $in[$k] !== '') { $w[] = "t.$k=?"; $p[] = in_array((string)$in[$k], ['1', 'true'], true) ? 1 : 0; }
        foreach (['due_from' => 't.due_date >= ?', 'due_to' => 't.due_date <= ?'] as $k => $sql) if (($in[$k] ?? '') !== '') {
            if (!Filters::date($in[$k])) $err[$k] = 'Geçerli bir tarih girin (YYYY-AA-GG).'; else { $w[] = $sql; $p[] = $in[$k]; }
        }
        foreach (['date_from' => 't.tx_date >= ?', 'date_to' => 't.tx_date < DATE_ADD(?, INTERVAL 1 DAY)'] as $k => $sql) if (($in[$k] ?? '') !== '') {
            if (!Filters::date($in[$k])) $err[$k] = 'Geçerli bir tarih girin (YYYY-AA-GG).'; else { $w[] = $sql; $p[] = $in[$k]; }
        }
        if ($err) throw HttpError::validation($err);
        $f = Filters::fromInput(array_intersect_key($in, array_flip(['store_id', 'marketplace'])));
        $sql = implode(' AND ', $w) . $f->storeSql('t.store_id', $p);
        if (($q = trim((string)($in['q'] ?? ''))) !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $sql .= ' AND (t.order_number LIKE ? OR t.description LIKE ? OR t.payment_ref LIKE ?)'; array_push($p, $like, $like, $like);
        }
        return [$sql, $p];
    }

    /** Ödemeler + beklenen/gerçekleşen fark. Filtreler: status, date_from/date_to (payment_date, yalnız verilirse), store_id, marketplace. */
    public static function payouts(array $in, int $page, int $per): array
    {
        $w = ['1=1']; $p = [];
        if (($st = (string)($in['status'] ?? '')) !== '') {
            if (!isset(self::STATUS_LABELS[$st])) throw HttpError::validation(['status' => 'Geçerli değerler: matched, difference, unmatched.']);
            $w[] = 'po.status=?'; $p[] = $st;
        }
        foreach (['date_from' => 'po.payment_date >= ?', 'date_to' => 'po.payment_date <= ?'] as $k => $sql) if (($in[$k] ?? '') !== '') {
            if (!Filters::date($in[$k])) throw HttpError::validation([$k => 'Geçerli bir tarih girin (YYYY-AA-GG).']);
            $w[] = $sql; $p[] = $in[$k];
        }
        $f = Filters::fromInput(array_intersect_key($in, array_flip(['store_id', 'marketplace'])));
        $where = implode(' AND ', $w) . $f->storeSql('po.store_id', $p);
        $db = self::db();
        $agg = $db->one("SELECT COUNT(*) n, COALESCE(SUM(po.amount),0) a, COALESCE(SUM(po.expected_amount),0) e, COALESCE(SUM(po.difference),0) d FROM payouts po WHERE $where", $p);
        $rows = $db->all("SELECT po.*, (SELECT COUNT(*) FROM fin_transactions t WHERE t.payment_ref=po.payment_ref AND t.store_id=po.store_id AND t.type NOT IN ('PAYMENT','INFO')) linked
            FROM payouts po WHERE $where ORDER BY po.payment_date DESC, po.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        $stores = DataQuality::stores();
        return [
            'data' => array_map(fn($r) => self::payoutRow($r, $stores), $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$agg['n'],
                'totals' => ['amount' => Money::toDecimal((int)$agg['a']), 'expected_amount' => Money::toDecimal((int)$agg['e']), 'difference' => Money::toDecimal((int)$agg['d'])]],
        ];
    }

    private static function payoutRow(array $r, array $stores): array
    {
        return ['id' => (int)$r['id'], 'store_id' => (int)$r['store_id'], 'store_name' => $stores[(int)$r['store_id']]['name'] ?? null,
            'payment_ref' => $r['payment_ref'], 'payment_date' => $r['payment_date'],
            'amount' => Money::toDecimal((int)$r['amount']), 'amount_basis' => 'confirmed',
            'expected_amount' => $r['expected_amount'] === null ? null : Money::toDecimal((int)$r['expected_amount']),
            'difference' => $r['difference'] === null ? null : Money::toDecimal((int)$r['difference']),
            // beklenen tutar bağlı hareketlerden türetilir; eksik hareket olabileceği için fark doğrulanmış değildir
            'difference_basis' => $r['difference'] === null ? null : 'estimated',
            'status' => $r['status'], 'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
            'linked_transactions' => isset($r['linked']) ? (int)$r['linked'] : null, 'note' => $r['note']];
    }

    /** İnceleme kuyruğu: needs_review=1 hareketler + açıklanamayan farklı ödemeler. */
    public static function reviewQueue(array $in, int $page, int $per): array
    {
        self::flagUnexplained();
        $db = self::db(); $p = [];
        $f = Filters::fromInput(array_intersect_key($in, array_flip(['store_id', 'marketplace'])));
        $where = 't.needs_review=1' . $f->storeSql('t.store_id', $p);
        $agg = $db->one("SELECT COUNT(*) n, COALESCE(SUM(t.amount),0) s FROM fin_transactions t WHERE $where", $p);
        $rows = $db->all(self::TX_SELECT . " WHERE $where ORDER BY t.reviewed_at IS NOT NULL, t.tx_date DESC, t.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        $pp = [];
        $payouts = $db->all("SELECT po.* FROM payouts po WHERE po.status='difference'" . $f->storeSql('po.store_id', $pp) . " ORDER BY po.payment_date DESC LIMIT 100", $pp);
        $stores = DataQuality::stores();
        return [
            'data' => array_map(fn($t) => self::txRow($t, $stores), $rows),
            'payouts' => array_map(fn($r) => self::payoutRow($r, $stores), $payouts),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$agg['n'], 'totals' => ['amount' => Money::toDecimal((int)$agg['s'])]],
            'notes' => ['Listelenen tutarlar pazaryerinin bildirdiği hareketlerdir; kesintinin nedeni doğrulanana kadar "Açıklanamayan kesinti — inceleme gerekli" olarak gösterilir.',
                'Ödeme farkları bağlı hareketlerden türetilen beklenen tutara göredir (Tahmini).'],
        ];
    }

    public static function review(int $txId, array $in, ?int $userId): array
    {
        $res = (string)($in['resolution'] ?? '');
        $note = trim((string)($in['note'] ?? ''));
        $err = [];
        if (!isset(self::RESOLUTIONS[$res])) $err['resolution'] = 'Geçerli değerler: explained, dispute_opened, ignored.';
        if ($res !== 'ignored' && mb_strlen($note) < 3) $err['note'] = 'Lütfen kısa bir açıklama girin.';
        if (mb_strlen($note) > 500) $err['note'] = 'Açıklama en fazla 500 karakter olabilir.';
        if ($err) throw HttpError::validation($err);
        $db = self::db();
        $tx = $db->one("SELECT id FROM fin_transactions WHERE id=?", [$txId]) ?? throw HttpError::notFound('Hareket');
        $db->tx(function (Db $db) use ($tx, $res, $note, $userId) {
            // itiraz açılan hareket kuyrukta kalır (sonuç izlenir); açıklanan / yok sayılan kuyruktan çıkar
            $db->update('fin_transactions', ['needs_review' => $res === 'dispute_opened' ? 1 : 0, 'review_note' => $note === '' ? null : $note,
                'reviewed_by' => $userId, 'reviewed_at' => date('Y-m-d H:i:s')], 'id=?', [$tx['id']]);
            $db->insert('settlement_reviews', ['tx_id' => $tx['id'], 'resolution' => $res, 'note' => $note === '' ? null : $note, 'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
        Audit::log('settlement.reviewed', 'fin_transaction:' . $txId, ['resolution' => $res]);
        $row = $db->one(self::TX_SELECT . " WHERE t.id=?", [$txId]);
        return ['transaction' => self::txRow($row, DataQuality::stores()),
            'history' => array_map(fn($h) => ['resolution' => $h['resolution'], 'resolution_label' => self::RESOLUTIONS[$h['resolution']] ?? $h['resolution'], 'note' => $h['note'],
                'user_id' => $h['user_id'] === null ? null : (int)$h['user_id'], 'created_at' => $h['created_at']],
                $db->all("SELECT * FROM settlement_reviews WHERE tx_id=? ORDER BY id DESC LIMIT 20", [$txId]))];
    }
}
