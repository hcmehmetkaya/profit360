<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog\Support;

use Profit360\Core\Money;

/** API çıktı biçimi: para ondalık string, oran `_pct` string, bilinmeyen null (asla 0 değil). */
final class Fmt
{
    /** DB'den gelen kuruş (int ya da SUM() kaynaklı DECIMAL string) → "1234.56" | null */
    public static function m(mixed $v): ?string { return $v === null ? null : Money::toDecimal((int)$v); }

    public static function pct(mixed $bp): ?string { return $bp === null ? null : Money::bpToDecimal((int)$bp); }

    public static function int(mixed $v): ?int { return $v === null ? null : (int)$v; }

    /** Marj: kâr / net satış (net satış 0 ya da kâr bilinmiyorsa null) */
    public static function margin(mixed $profit, mixed $net): ?string
    {
        if ($profit === null || $net === null) return null;
        return self::pct(Money::ratioBp((int)$profit, (int)$net));
    }
}
