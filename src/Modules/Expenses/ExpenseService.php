<?php
declare(strict_types=1);

namespace Profit360\Modules\Expenses;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Catalog\Support\Filters;
use Profit360\Modules\Catalog\Support\Fmt;
use Profit360\Modules\Catalog\Support\Input;

/**
 * Genel (faaliyet) giderleri ve reklam harcamaları. Tutarlar KDV HARİÇ kuruş.
 * - Genel giderler sipariş kârını DEĞİŞTİRMEZ (faaliyet kârı raporlarında kullanılır).
 * - Mağazaya bağlı reklam harcaması o gün o mağazanın siparişlerine dağıtılır → ilgili gün yeniden hesaplanır.
 * - Aylık tekrarlayan gider: ana kayıt (recurring='monthly') + her ay bir alt kayıt (uq_exp_recur ile mükerrersiz).
 */
final class ExpenseService
{
    public const CHANNELS = ['marketplace' => 'Pazaryeri reklamı', 'google' => 'Google', 'meta' => 'Meta (Facebook / Instagram)', 'other' => 'Diğer'];

    private static function db(): Db { return Database::tenant(); }

    public static function categories(): array
    {
        $kinds = ['operating' => 'Faaliyet gideri', 'financial' => 'Finansman gideri', 'other' => 'Diğer'];
        return ['data' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'kind' => $c['kind'], 'kind_label' => $kinds[$c['kind']] ?? $c['kind']],
            self::db()->all("SELECT * FROM expense_categories WHERE active=1 ORDER BY id"))];
    }

    // ------------------------------------------------------------------ genel giderler
    public static function list(array $q, int $page, int $per, int $off): array
    {
        $db = self::db(); $f = Filters::fromQuery($q); $p = [];
        $w = " FROM expenses e LEFT JOIN expense_categories c ON c.id=e.category_id LEFT JOIN stores s ON s.id=e.store_id WHERE e.deleted_at IS NULL" . $f->daySql('e.expense_date', $p);
        if ($f->storeIds !== null) {
            // mağaza filtresi: o mağazaya ait giderler + tüm işletmeye ait (store_id NULL) giderler isteğe bağlı
            $w .= !empty($q['include_company_wide']) ? " AND (e.store_id IS NULL" . ($f->storeIds ? " OR e.store_id IN (" . Db::in($f->storeIds) . ")" : '') . ")" : $f->storeSql('e.store_id', $p);
            if (!empty($q['include_company_wide'])) $p = [...$p, ...$f->storeIds];
        }
        if ($cats = Input::ids($q['category_id'] ?? null)) { $w .= " AND e.category_id IN (" . Db::in($cats) . ")"; $p = [...$p, ...$cats]; }
        if ($f->q) { $w .= " AND e.description LIKE ?"; $p[] = Input::like($f->q); }
        if (!empty($q['recurring'])) $w .= " AND (e.recurring='monthly' OR e.recurring_parent_id IS NOT NULL)";
        $t = $db->one("SELECT COUNT(*) n, COALESCE(SUM(e.amount),0) amount $w", $p);
        $order = Input::sort($q, ['expense_date' => 'e.expense_date', 'amount' => 'e.amount', 'category' => 'c.name', 'created_at' => 'e.created_at'], 'expense_date', 'desc');
        $rows = $db->all("SELECT e.*, c.name category_name, s.name store_name $w ORDER BY $order, e.id DESC LIMIT $per OFFSET $off", $p);
        return ['data' => array_map([self::class, 'present'], $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$t['n'], 'totals' => ['amount' => Money::toDecimal((int)$t['amount'])]]];
    }

    public static function present(array $e): array
    {
        return [
            'id' => (int)$e['id'], 'category_id' => (int)$e['category_id'], 'category_name' => $e['category_name'] ?? null, 'description' => $e['description'],
            'expense_date' => $e['expense_date'], 'amount' => Money::toDecimal((int)$e['amount']), 'vat_pct' => Fmt::pct($e['vat_bp']),
            'vat_amount' => Money::toDecimal(Money::pct((int)$e['amount'], (int)$e['vat_bp'])),
            'store_id' => $e['store_id'] === null ? null : (int)$e['store_id'], 'store_name' => $e['store_name'] ?? null,
            'recurring' => $e['recurring'], 'recurring_parent_id' => $e['recurring_parent_id'] === null ? null : (int)$e['recurring_parent_id'],
            'created_at' => $e['created_at'], 'updated_at' => $e['updated_at'],
        ];
    }

    public static function find(int $id): array
    {
        return self::db()->one("SELECT e.*, c.name category_name, s.name store_name FROM expenses e LEFT JOIN expense_categories c ON c.id=e.category_id LEFT JOIN stores s ON s.id=e.store_id WHERE e.id=? AND e.deleted_at IS NULL", [$id])
            ?? throw HttpError::notFound('Gider');
    }

    private static function validateExpense(array $d, bool $partial): array
    {
        $err = []; $set = []; $db = self::db();
        $has = fn($k) => !$partial || array_key_exists($k, $d);
        if ($has('category_id')) {
            $cid = (string)($d['category_id'] ?? '');
            if (!ctype_digit($cid) || !$db->val("SELECT id FROM expense_categories WHERE id=? AND active=1", [(int)$cid])) $err['category_id'] = 'Gider kategorisi seçin.';
            else $set['category_id'] = (int)$cid;
        }
        if ($has('description')) { $v = Input::str($d, 'description', $err, 300, true); if ($v !== null) $set['description'] = $v; }
        if ($has('expense_date')) { $v = Input::date($d, 'expense_date', $err, true); if ($v !== null) $set['expense_date'] = $v; }
        if ($has('amount')) {
            $v = Input::money($d, 'amount', $err, true);
            if ($v !== null && $v <= 0) $err['amount'] = 'Tutar sıfırdan büyük olmalı.';
            elseif ($v !== null) $set['amount'] = $v;
        }
        if (array_key_exists('vat_pct', $d)) { $v = Input::pct($d, 'vat_pct', $err, false, 0, 10000); if (!isset($err['vat_pct'])) $set['vat_bp'] = $v ?? 0; }
        if (array_key_exists('store_id', $d)) $set['store_id'] = self::storeId($d['store_id'], $err);
        if (array_key_exists('recurring', $d)) {
            $r = $d['recurring'];
            if ($r === null || $r === '' || $r === false) $set['recurring'] = null;
            elseif ($r === 'monthly') $set['recurring'] = 'monthly';
            else $err['recurring'] = 'Tekrar yalnız "monthly" (aylık) olabilir.';
        }
        Input::fail($err);
        return $set;
    }

    /** İstemciden gelen mağaza kimliği yalnız bu firmanın veritabanında aranır. */
    public static function storeId(mixed $v, array &$err): ?int
    {
        if ($v === null || $v === '') return null;
        $s = (string)$v;
        if (!ctype_digit($s) || !self::db()->val("SELECT id FROM stores WHERE id=? AND deleted_at IS NULL", [(int)$s])) { $err['store_id'] = 'Mağaza bulunamadı.'; return null; }
        return (int)$s;
    }

    public static function create(array $d, ?int $userId): int
    {
        $set = self::validateExpense($d, false);
        $now = date('Y-m-d H:i:s');
        $id = self::db()->insert('expenses', $set + ['vat_bp' => 0, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        if (($set['recurring'] ?? null) === 'monthly') self::generateRecurring($id);
        return $id;
    }

    public static function update(int $id, array $d, ?int $userId): void
    {
        $before = self::find($id);
        $set = self::validateExpense($d, true);
        if (isset($set['recurring']) && $before['recurring_parent_id'] !== null) throw HttpError::validation(['recurring' => 'Tekrarlayan giderin aylık kopyası tekrar ayarı alamaz; ana kaydı düzenleyin.']);
        if (!$set) return;
        $db = self::db();
        $db->tx(function (Db $db) use ($id, $set, $before, $userId) {
            $db->update('expenses', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
            $db->insert('change_log', ['entity' => 'expense', 'entity_id' => (string)$id, 'action' => 'update', 'before_data' => array_intersect_key($before, $set), 'after_data' => $set,
                'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
        if (($set['recurring'] ?? null) === 'monthly') self::generateRecurring($id);
    }

    public static function delete(int $id, ?int $userId): void
    {
        $e = self::find($id); $db = self::db();
        $db->tx(function (Db $db) use ($id, $e, $userId) {
            // ana kayıt silinirse gelecekte kopya üretilmez (geçmiş aylar kalır, ayrı ayrı silinebilir)
            $db->q("UPDATE expenses SET deleted_at=NOW(), updated_at=NOW() WHERE id=?", [$id]);
            $db->insert('change_log', ['entity' => 'expense', 'entity_id' => (string)$id, 'action' => 'delete', 'before_data' => $e, 'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
    }

    /**
     * Aylık tekrarlayan giderlerin eksik aylarını (bu ay dahil) üretir. Mükerrersiz: (recurring_parent_id, expense_date) benzersiz.
     * Gün: ana kaydın günü; kısa aylarda ay sonu (31 Ocak → 28/29 Şubat → 31 Mart).
     */
    public static function generateRecurring(?int $parentId = null, ?string $today = null): array
    {
        $db = self::db(); $today ??= date('Y-m-d'); $n = 0;
        $sql = "SELECT * FROM expenses WHERE recurring='monthly' AND recurring_parent_id IS NULL AND deleted_at IS NULL";
        $parents = $parentId ? $db->all("$sql AND id=?", [$parentId]) : $db->all($sql);
        $thisMonth = substr($today, 0, 7) . '-01';
        foreach ($parents as $p) {
            $day = (int)substr((string)$p['expense_date'], 8, 2);
            $m = date('Y-m-01', strtotime(substr((string)$p['expense_date'], 0, 7) . '-01 +1 month'));
            for ($i = 0; $m <= $thisMonth && $i < 120; $i++, $m = date('Y-m-01', strtotime("$m +1 month"))) {
                $date = substr($m, 0, 8) . str_pad((string)min($day, (int)date('t', strtotime($m))), 2, '0', STR_PAD_LEFT);
                if ($date > $today) break;
                $now = date('Y-m-d H:i:s');
                $st = $db->q("INSERT INTO expenses(category_id, description, expense_date, amount, vat_bp, store_id, recurring, recurring_parent_id, created_by, created_at, updated_at)
                    VALUES(?,?,?,?,?,?,NULL,?,?,?,?) ON DUPLICATE KEY UPDATE id=id",
                    [$p['category_id'], $p['description'], $date, $p['amount'], $p['vat_bp'], $p['store_id'], $p['id'], $p['created_by'], $now, $now]);
                if ($st->rowCount() === 1) $n++;
            }
        }
        return ['created' => $n];
    }

    // ------------------------------------------------------------------ reklam harcamaları
    public static function listAds(array $q, int $page, int $per, int $off): array
    {
        $db = self::db(); $f = Filters::fromQuery($q); $p = [];
        $w = " FROM ad_spends a LEFT JOIN stores s ON s.id=a.store_id LEFT JOIN products pr ON pr.id=a.product_id WHERE 1=1" . $f->daySql('a.spend_date', $p) . $f->storeSql('a.store_id', $p);
        if ($f->productId) { $w .= " AND a.product_id=?"; $p[] = $f->productId; }
        if (!empty($q['channel']) && isset(self::CHANNELS[$q['channel']])) { $w .= " AND a.channel=?"; $p[] = $q['channel']; }
        $t = $db->one("SELECT COUNT(*) n, COALESCE(SUM(a.amount),0) amount $w", $p);
        $order = Input::sort($q, ['spend_date' => 'a.spend_date', 'amount' => 'a.amount'], 'spend_date', 'desc');
        $rows = $db->all("SELECT a.*, s.name store_name, pr.name product_name, pr.sku $w ORDER BY $order, a.id DESC LIMIT $per OFFSET $off", $p);
        return ['data' => array_map([self::class, 'presentAd'], $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$t['n'], 'totals' => ['amount' => Money::toDecimal((int)$t['amount'])]]];
    }

    public static function presentAd(array $a): array
    {
        return [
            'id' => (int)$a['id'], 'store_id' => $a['store_id'] === null ? null : (int)$a['store_id'], 'store_name' => $a['store_name'] ?? null,
            'product_id' => $a['product_id'] === null ? null : (int)$a['product_id'], 'product_name' => $a['product_name'] ?? null, 'sku' => $a['sku'] ?? null,
            'spend_date' => $a['spend_date'], 'amount' => Money::toDecimal((int)$a['amount']), 'channel' => $a['channel'], 'channel_label' => self::CHANNELS[$a['channel']] ?? $a['channel'],
            'source' => $a['source'], 'external_id' => $a['external_id'], 'note' => $a['note'], 'created_at' => $a['created_at'],
            'allocation' => $a['store_id'] === null ? 'operating' : 'orders',
        ];
    }

    public static function findAd(int $id): array
    {
        return self::db()->one("SELECT a.*, s.name store_name, pr.name product_name, pr.sku FROM ad_spends a LEFT JOIN stores s ON s.id=a.store_id LEFT JOIN products pr ON pr.id=a.product_id WHERE a.id=?", [$id])
            ?? throw HttpError::notFound('Reklam harcaması');
    }

    public static function validateAd(array $d, bool $partial): array
    {
        $err = []; $set = [];
        $has = fn($k) => !$partial || array_key_exists($k, $d);
        if ($has('spend_date')) { $v = Input::date($d, 'spend_date', $err, true); if ($v !== null) $set['spend_date'] = $v; }
        if ($has('amount')) {
            $v = Input::money($d, 'amount', $err, true);
            if ($v !== null && $v <= 0) $err['amount'] = 'Tutar sıfırdan büyük olmalı.'; elseif ($v !== null) $set['amount'] = $v;
        }
        if ($has('channel')) {
            $c = (string)($d['channel'] ?? 'marketplace') ?: 'marketplace';
            if (!isset(self::CHANNELS[$c])) $err['channel'] = 'Kanal: marketplace, google, meta ya da other.'; else $set['channel'] = $c;
        }
        if (array_key_exists('store_id', $d)) $set['store_id'] = self::storeId($d['store_id'], $err);
        if (array_key_exists('product_id', $d)) {
            $v = $d['product_id'];
            if ($v === null || $v === '') $set['product_id'] = null;
            elseif (!ctype_digit((string)$v) || !self::db()->val("SELECT id FROM products WHERE id=?", [(int)$v])) $err['product_id'] = 'Ürün bulunamadı.';
            else $set['product_id'] = (int)$v;
        }
        if (array_key_exists('note', $d)) $set['note'] = Input::str($d, 'note', $err, 300);
        Input::fail($err);
        return $set;
    }

    public static function createAd(array $d, string $source = 'manual', ?string $externalId = null): int
    {
        $set = self::validateAd($d, false);
        $id = self::db()->insert('ad_spends', $set + ['source' => $source, 'external_id' => $externalId, 'created_at' => date('Y-m-d H:i:s')]);
        self::queueAdRecalc([[$set['store_id'] ?? null, $set['spend_date']]]);
        return $id;
    }

    public static function updateAd(int $id, array $d, ?int $userId): void
    {
        $before = self::findAd($id);
        $set = self::validateAd($d, true);
        if (!$set) return;
        self::db()->tx(function (Db $db) use ($id, $set, $before, $userId) {
            $db->update('ad_spends', $set, 'id=?', [$id]);
            $db->insert('change_log', ['entity' => 'ad_spend', 'entity_id' => (string)$id, 'action' => 'update', 'before_data' => array_intersect_key($before, $set), 'after_data' => $set,
                'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
        $after = self::findAd($id);
        self::queueAdRecalc([[$before['store_id'], $before['spend_date']], [$after['store_id'], $after['spend_date']]]);
    }

    public static function deleteAd(int $id, ?int $userId): void
    {
        $a = self::findAd($id);
        self::db()->tx(function (Db $db) use ($id, $a, $userId) {
            $db->q("DELETE FROM ad_spends WHERE id=?", [$id]);
            $db->insert('change_log', ['entity' => 'ad_spend', 'entity_id' => (string)$id, 'action' => 'delete', 'before_data' => $a, 'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        });
        self::queueAdRecalc([[$a['store_id'], $a['spend_date']]]);
    }

    /** Mağazaya bağlı reklam: o gün + mağaza siparişleri yeniden hesaplanır (mağazasız reklam yalnız faaliyet kârını etkiler). */
    public static function queueAdRecalc(array $pairs): void
    {
        $seen = [];
        foreach ($pairs as [$store, $day]) {
            if ($store === null || $day === null) continue;
            $k = "$store|$day"; if (isset($seen[$k])) continue; $seen[$k] = true;
            Queue::push('profit.recalculate_range', ['from' => $day, 'to' => $day, 'store_id' => (int)$store, 'reason' => 'ad_spend'], null, 'recalc:ads:' . Tenant::id() . ":$store:$day");
        }
    }
}
