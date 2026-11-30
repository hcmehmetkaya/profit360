<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog\Support;

use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;

/**
 * API girdi dönüştürücüleri (Catalog, Orders, Expenses, Pricing ortak kullanır).
 * Para: Money::parse → kuruş · Oran: Money::parseBp → baz puan · Hatalar $err dizisine Türkçe mesajla yazılır.
 */
final class Input
{
    public static function money(array $d, string $k, array &$err, bool $required = false, bool $allowNegative = false, ?int $max = 100_000_000_000): ?int
    {
        if (!array_key_exists($k, $d) || $d[$k] === null || $d[$k] === '') {
            if ($required) $err[$k] = 'Bu alan zorunlu.';
            return null;
        }
        if (is_bool($d[$k]) || is_array($d[$k])) { $err[$k] = 'Geçerli bir tutar girin.'; return null; }
        try { $v = Money::parse($d[$k]); }
        catch (\InvalidArgumentException) { $err[$k] = 'Geçerli bir tutar girin.'; return null; }
        if (!$allowNegative && $v < 0) { $err[$k] = 'Tutar negatif olamaz.'; return null; }
        if ($max !== null && abs((int)$v) > $max) { $err[$k] = 'Tutar çok büyük.'; return null; }
        return $v;
    }

    /** Yüzde ("21,5", "%20") → baz puan; sınırlar baz puan cinsinden. */
    public static function pct(array $d, string $k, array &$err, bool $required = false, int $min = 0, int $max = 10000): ?int
    {
        if (!array_key_exists($k, $d) || $d[$k] === null || $d[$k] === '') {
            if ($required) $err[$k] = 'Bu alan zorunlu.';
            return null;
        }
        if (is_bool($d[$k]) || is_array($d[$k])) { $err[$k] = 'Geçerli bir oran girin.'; return null; }
        try { $v = Money::parseBp($d[$k]); }
        catch (\InvalidArgumentException) { $err[$k] = 'Geçerli bir oran girin.'; return null; }
        if ($v < $min || $v > $max) { $err[$k] = 'Oran ' . Money::bpToDecimal($min) . ' ile ' . Money::bpToDecimal($max) . ' arasında olmalı.'; return null; }
        return $v;
    }

    /** YYYY-MM-DD (ya da 31.12.2026) → Y-m-d */
    public static function date(array $d, string $k, array &$err, bool $required = false): ?string
    {
        $v = $d[$k] ?? null;
        if ($v === null || $v === '') { if ($required) $err[$k] = 'Bu alan zorunlu.'; return null; }
        $r = self::parseDate((string)$v);
        if ($r === null) $err[$k] = 'Geçerli bir tarih girin (YYYY-AA-GG).';
        return $r;
    }

    public static function parseDate(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $v, $m)) return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        return null;
    }

    /** Tarih ya da tarih-saat → 'Y-m-d H:i:s' (yalnız tarih verilirse günün başı). */
    public static function parseDateTime(string $v): ?string
    {
        $v = trim($v);
        if ($d = self::parseDate($v)) return $d . ' 00:00:00';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
            if (!self::parseDate($m[1]) || (int)$m[2] > 23 || (int)$m[3] > 59 || (int)($m[4] ?? 0) > 59) return null;
            return sprintf('%s %02d:%02d:%02d', $m[1], $m[2], $m[3], (int)($m[4] ?? 0));
        }
        if (preg_match('/^(\d{1,2}[.\/]\d{1,2}[.\/]\d{4})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m) && ($d = self::parseDate($m[1]))) {
            if ((int)$m[2] > 23 || (int)$m[3] > 59 || (int)($m[4] ?? 0) > 59) return null;
            return sprintf('%s %02d:%02d:%02d', $d, $m[2], $m[3], (int)($m[4] ?? 0));
        }
        return null;
    }

    public static function str(array $d, string $k, array &$err, int $maxLen, bool $required = false): ?string
    {
        $v = $d[$k] ?? null;
        if (is_array($v)) { $err[$k] = 'Geçersiz değer.'; return null; }
        $v = $v === null ? '' : trim((string)$v);
        if ($v === '') { if ($required) $err[$k] = 'Bu alan zorunlu.'; return null; }
        if (mb_strlen($v) > $maxLen) { $err[$k] = "En fazla $maxLen karakter olabilir."; return null; }
        return $v;
    }

    public static function bool(mixed $v): ?bool
    {
        if ($v === null || $v === '') return null;
        if (is_bool($v)) return $v;
        $s = mb_strtolower(trim((string)$v));
        if (in_array($s, ['1', 'true', 'evet', 'e', 'yes', 'var', 'x'], true)) return true;
        if (in_array($s, ['0', 'false', 'hayır', 'hayir', 'h', 'no', 'yok'], true)) return false;
        return null;
    }

    /** "1,2,3" ya da [1,2,3] → pozitif tam sayılar */
    public static function ids(mixed $v): array
    {
        if ($v === null || $v === '') return [];
        $parts = is_array($v) ? $v : explode(',', (string)$v);
        $out = [];
        foreach ($parts as $p) { $p = trim((string)$p); if ($p !== '' && ctype_digit($p) && (int)$p > 0) $out[] = (int)$p; }
        return array_values(array_unique($out));
    }

    public static function strings(mixed $v): array
    {
        if ($v === null || $v === '') return [];
        $parts = is_array($v) ? $v : explode(',', (string)$v);
        return array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 60), $parts), fn($x) => $x !== '')));
    }

    public static function fail(array $err): void { if ($err) throw HttpError::validation($err); }

    /** LIKE için kaçış */
    public static function like(string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; }

    /** Sıralama: whitelist eşlemesi; bilinmeyen alan varsayılana düşer. */
    public static function sort(array $query, array $map, string $default, string $defaultDir = 'desc'): string
    {
        $k = (string)($query['sort'] ?? $default);
        $col = $map[$k] ?? $map[$default];
        $dir = strtolower((string)($query['dir'] ?? $defaultDir)) === 'asc' ? 'ASC' : 'DESC';
        return "$col $dir";
    }
}
