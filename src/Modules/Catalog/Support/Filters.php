<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog\Support;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;

/**
 * Ortak rapor filtreleri (docs/API.md): date_from, date_to, store_id (çoklu), marketplace (çoklu), category, brand, product_id, q.
 * Mağaza kimlikleri yalnız firma veritabanında çözülür: başka firmanın mağaza kimliği burada yoktur → hiçbir satır eşleşmez.
 */
final class Filters
{
    public ?string $from = null;          // Y-m-d
    public ?string $to = null;            // Y-m-d
    /** @var int[]|null null = mağaza kapsamı yok; [] = hiçbir mağaza (eşleşme yok) */
    public ?array $storeIds = null;
    public ?string $category = null;
    public ?string $brand = null;
    public ?int $productId = null;
    public ?string $q = null;

    public static function fromQuery(array $q, ?int $defaultDays = null): self
    {
        $f = new self(); $err = [];
        $f->from = Input::date($q, 'date_from', $err);
        $f->to = Input::date($q, 'date_to', $err);
        Input::fail($err);
        if ($defaultDays !== null) {
            $f->to ??= date('Y-m-d');
            $f->from ??= date('Y-m-d', strtotime($f->to . ' -' . ($defaultDays - 1) . ' days'));
        }
        if ($f->from && $f->to && $f->from > $f->to) throw HttpError::validation(['date_from' => 'Başlangıç tarihi bitiş tarihinden sonra olamaz.']);
        $stores = Input::ids($q['store_id'] ?? null);
        $mps = Input::strings($q['marketplace'] ?? null);
        if ($stores || $mps) {
            $db = Database::tenant(); $sql = "SELECT id FROM stores WHERE 1=1"; $p = [];
            if ($stores) { $sql .= " AND id IN (" . Db::in($stores) . ")"; $p = [...$p, ...$stores]; }
            if ($mps) { $sql .= " AND marketplace IN (" . Db::in($mps) . ")"; $p = [...$p, ...$mps]; }
            $f->storeIds = array_map('intval', array_column($db->all($sql, $p), 'id'));
        }
        foreach (['category', 'brand', 'q'] as $k) { $v = trim((string)($q[$k] ?? '')); $f->$k = $v === '' ? null : mb_substr($v, 0, 200); }
        $pid = (string)($q['product_id'] ?? '');
        $f->productId = ctype_digit($pid) && (int)$pid > 0 ? (int)$pid : null;
        return $f;
    }

    /** " AND col BETWEEN ? AND ?" (DATETIME sütunu, gün sınırları dahil) */
    public function dateSql(string $col, array &$p): string
    {
        $s = '';
        if ($this->from) { $s .= " AND $col >= ?"; $p[] = $this->from . ' 00:00:00'; }
        if ($this->to) { $s .= " AND $col < DATE_ADD(?, INTERVAL 1 DAY)"; $p[] = $this->to; }
        return $s;
    }

    /** DATE sütunu için */
    public function daySql(string $col, array &$p): string
    {
        $s = '';
        if ($this->from) { $s .= " AND $col >= ?"; $p[] = $this->from; }
        if ($this->to) { $s .= " AND $col <= ?"; $p[] = $this->to; }
        return $s;
    }

    public function storeSql(string $col, array &$p): string
    {
        if ($this->storeIds === null) return '';
        if (!$this->storeIds) return ' AND 1=0';
        $p = [...$p, ...$this->storeIds];
        return " AND $col IN (" . Db::in($this->storeIds) . ")";
    }

    public function period(): array { return ['from' => $this->from, 'to' => $this->to]; }
}
