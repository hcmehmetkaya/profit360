<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\Http\HttpError;

/**
 * Ortak rapor filtreleri (docs/API.md "Ortak rapor filtreleri"): date_from, date_to, store_id (çoklu), marketplace (çoklu),
 * category, brand, product_id, q. Varsayılan dönem: bugün dahil son 30 gün.
 * SQL parçaları yalnız yer tutucu (?) üretir; değerler parametre dizisine eklenir.
 */
final class Filters
{
    public const MAX_DAYS = 1100;

    public string $from;
    public string $to;
    /** @var int[] */
    public array $storeIds = [];
    /** @var string[] */
    public array $marketplaces = [];
    public ?string $category = null;
    public ?string $brand = null;
    public ?int $productId = null;
    public ?string $q = null;

    public static function fromInput(array $in, int $defaultDays = 30): self
    {
        $f = new self();
        $errors = [];
        $to = self::date($in['date_to'] ?? null);
        $from = self::date($in['date_from'] ?? null);
        if (($in['date_to'] ?? '') !== '' && $to === null) $errors['date_to'] = 'Geçerli bir tarih girin (YYYY-AA-GG).';
        if (($in['date_from'] ?? '') !== '' && $from === null) $errors['date_from'] = 'Geçerli bir tarih girin (YYYY-AA-GG).';
        $f->to = $to ?? date('Y-m-d');
        $f->from = $from ?? date('Y-m-d', strtotime($f->to . ' -' . ($defaultDays - 1) . ' days'));
        if (!$errors && $f->from > $f->to) $errors['date_from'] = 'Başlangıç tarihi bitiş tarihinden sonra olamaz.';
        if (!$errors && $f->days() > self::MAX_DAYS) $errors['date_from'] = 'Tarih aralığı en fazla ' . self::MAX_DAYS . ' gün olabilir.';

        foreach (self::list($in['store_id'] ?? null) as $s) {
            if (!ctype_digit($s)) { $errors['store_id'] = 'Geçersiz mağaza.'; continue; }
            $f->storeIds[] = (int)$s;
        }
        foreach (self::list($in['marketplace'] ?? null) as $m) {
            $m = strtolower($m);
            if (!preg_match('/^[a-z0-9_]{1,30}$/', $m)) { $errors['marketplace'] = 'Geçersiz pazaryeri.'; continue; }
            $f->marketplaces[] = $m;
        }
        foreach (['category', 'brand'] as $k) {
            $v = trim((string)($in[$k] ?? ''));
            if ($v !== '') $f->$k = mb_substr($v, 0, 200);
        }
        $pid = trim((string)($in['product_id'] ?? ''));
        if ($pid !== '') { if (!ctype_digit($pid)) $errors['product_id'] = 'Geçersiz ürün.'; else $f->productId = (int)$pid; }
        $q = trim((string)($in['q'] ?? ''));
        if ($q !== '') $f->q = mb_substr($q, 0, 100);
        if ($errors) throw HttpError::validation($errors);
        $f->storeIds = array_values(array_unique($f->storeIds));
        $f->marketplaces = array_values(array_unique($f->marketplaces));
        return $f;
    }

    public function toArray(): array
    {
        return array_filter([
            'date_from' => $this->from, 'date_to' => $this->to,
            'store_id' => $this->storeIds ? implode(',', $this->storeIds) : null,
            'marketplace' => $this->marketplaces ? implode(',', $this->marketplaces) : null,
            'category' => $this->category, 'brand' => $this->brand, 'product_id' => $this->productId, 'q' => $this->q,
        ], fn($v) => $v !== null);
    }

    public function withRange(string $from, string $to): self { $c = clone $this; $c->from = $from; $c->to = $to; return $c; }

    /** Önceki eşit uzunluktaki dönem. */
    public function previous(): self
    {
        $n = $this->days();
        $to = date('Y-m-d', strtotime($this->from . ' -1 day'));
        return $this->withRange(date('Y-m-d', strtotime($to . ' -' . ($n - 1) . ' days')), $to);
    }

    public function days(): int { return (int)((strtotime($this->to . ' 12:00:00') - strtotime($this->from . ' 12:00:00')) / 86400) + 1; }

    /** Ürün seviyesinde filtre var mı (kategori/marka/ürün) → kaynak order_line_profit olur. */
    public function productLevel(): bool { return $this->category !== null || $this->brand !== null || $this->productId !== null; }

    public function storeFiltered(): bool { return $this->storeIds !== [] || $this->marketplaces !== []; }

    /** " AND <col> IN (...)" — mağaza ve pazaryeri filtresi (pazaryeri → stores alt sorgusu, birincil anahtar üzerinden). */
    public function storeSql(string $col, array &$p): string
    {
        $sql = '';
        if ($this->storeIds) { $sql .= " AND $col IN (" . implode(',', array_fill(0, count($this->storeIds), '?')) . ')'; array_push($p, ...$this->storeIds); }
        if ($this->marketplaces) {
            $sql .= " AND $col IN (SELECT id FROM stores WHERE marketplace IN (" . implode(',', array_fill(0, count($this->marketplaces), '?')) . '))';
            array_push($p, ...$this->marketplaces);
        }
        return $sql;
    }

    /** Ürün filtreleri: $prod = products takma adı, $pidCol = satırdaki ürün kimliği sütunu. $withQ: q metin araması ürün adı/SKU/barkodda. */
    public function productSql(string $prod, string $pidCol, array &$p, bool $withQ = false): string
    {
        $sql = '';
        if ($this->category !== null) { $sql .= " AND $prod.category = ?"; $p[] = $this->category; }
        if ($this->brand !== null) { $sql .= " AND $prod.brand = ?"; $p[] = $this->brand; }
        if ($this->productId !== null) { $sql .= " AND $pidCol = ?"; $p[] = $this->productId; }
        if ($withQ && $this->q !== null) {
            $like = '%' . addcslashes($this->q, '%_\\') . '%';
            $sql .= " AND ($prod.name LIKE ? OR $prod.sku LIKE ? OR $prod.barcode LIKE ?)"; array_push($p, $like, $like, $like);
        }
        return $sql;
    }

    public static function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
    }

    /** "1,2" | ["1","2"] → ["1","2"] */
    private static function list(mixed $v): array
    {
        if ($v === null || $v === '') return [];
        $items = is_array($v) ? $v : explode(',', (string)$v);
        return array_values(array_filter(array_map(fn($x) => trim((string)$x), $items), fn($x) => $x !== ''));
    }
}
