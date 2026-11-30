<?php
declare(strict_types=1);

namespace Profit360\Modules\Expenses\Imports;

use Profit360\Core\Db\Database;

/** Aktarım satırındaki mağaza değeri (kimlik ya da ad) → bu firmanın mağaza kimliği. */
final class StoreLookup
{
    public static function map(): array
    {
        $m = ['id' => [], 'name' => []];
        foreach (Database::tenant()->all("SELECT id, name FROM stores WHERE deleted_at IS NULL") as $s) { $m['id'][(int)$s['id']] = true; $m['name'][mb_strtolower($s['name'])] = (int)$s['id']; }
        return $m;
    }

    public static function find(array $map, string $v): ?int
    {
        $v = trim($v);
        if (ctype_digit($v) && isset($map['id'][(int)$v])) return (int)$v;
        return $map['name'][mb_strtolower($v)] ?? null;
    }
}
