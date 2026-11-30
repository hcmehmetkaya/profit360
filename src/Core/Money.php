<?php
declare(strict_types=1);

namespace Profit360\Core;

use InvalidArgumentException;

/**
 * Parasal aritmetik. Tüm tutarlar TAM SAYI kuruş (minor unit) olarak tutulur; float asla kullanılmaz.
 * Oranlar baz puan (bp) olarak tutulur: %1 = 100 bp, %20 KDV = 2000 bp, %21,5 komisyon = 2150 bp.
 * Yuvarlama: yarım yukarı, sıfırdan uzağa (ROUND_HALF_UP) — Türk muhasebe uygulamasıyla uyumlu.
 */
final class Money
{
    public const BP = 10000;

    /** a * num / den, half-up rounding (away from zero). Uses intdiv; guards overflow via bcmath when available. */
    public static function mulDiv(int $a, int $num, int $den): int
    {
        if ($den === 0) throw new InvalidArgumentException('Sıfıra bölme.');
        if ($den < 0) { $num = -$num; $den = -$den; }
        $neg = ($a < 0) !== ($num < 0) && $a !== 0 && $num !== 0;
        $aa = abs($a); $nn = abs($num);
        // overflow guard: PHP int is 64 bit. |a| up to ~9e14 kuruş with |num| <= 1e4 is safe; otherwise use bcmath / split.
        if ($nn !== 0 && $aa > intdiv(PHP_INT_MAX, $nn)) {
            if (!function_exists('bcmul')) throw new \OverflowException('Tutar çok büyük.');
            $p = bcmul((string)$aa, (string)$nn, 0);
            $q = bcdiv($p, (string)$den, 0); $r = bcmod($p, (string)$den, 0);
            $res = (int)$q + ((int)bcmul($r, '2', 0) >= $den ? 1 : 0);
        } else {
            $p = $aa * $nn;
            $q = intdiv($p, $den); $r = $p % $den;
            $res = $q + (2 * $r >= $den ? 1 : 0);
        }
        return $neg ? -$res : $res;
    }

    /** amount * bp / 10000 */
    public static function pct(int $amount, int $bp): int { return self::mulDiv($amount, $bp, self::BP); }

    /** KDV dahil tutardan KDV hariç tutar: gross / (1 + vat) */
    public static function exVat(int $gross, int $vatBp): int { return self::mulDiv($gross, self::BP, self::BP + $vatBp); }

    /** KDV dahil tutarın içindeki KDV. exVat + vatOf = gross (kuruş kaybı yok). */
    public static function vatOf(int $gross, int $vatBp): int { return $gross - self::exVat($gross, $vatBp); }

    /** KDV hariç tutara KDV ekler. */
    public static function incVat(int $net, int $vatBp): int { return $net + self::pct($net, $vatBp); }

    /** ratio as bp: part / whole * 10000 (null when whole is 0). */
    public static function ratioBp(int $part, int $whole): ?int { return $whole === 0 ? null : self::mulDiv($part, self::BP, $whole); }

    /**
     * Allocate $amount across weights proportionally, without losing a kuruş (largest remainder method).
     * @param array<array-key,int> $weights
     * @return array<array-key,int>
     */
    public static function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $out = [];
        if ($total <= 0) {
            $n = count($weights); if ($n === 0) return [];
            $weights = array_map(fn() => 1, $weights); $total = $n;
        }
        $sign = $amount < 0 ? -1 : 1; $abs = abs($amount);
        $rema = []; $sum = 0;
        foreach ($weights as $k => $w) {
            $p = $abs * max(0, $w);
            $out[$k] = intdiv($p, $total); $rema[$k] = $p % $total; $sum += $out[$k];
        }
        $left = $abs - $sum;
        arsort($rema);
        foreach (array_keys($rema) as $k) { if ($left <= 0) break; $out[$k]++; $left--; }
        foreach ($out as $k => $v) $out[$k] = $v * $sign;
        return $out;
    }

    /**
     * Parse a human/decimal string into kuruş. Accepts "1234.56", "1.234,56", "1234,5", "-12", 12.5 (float only from trusted JSON numbers).
     */
    public static function parse(string|int|float|null $v): ?int
    {
        if ($v === null || $v === '') return null;
        if (is_int($v)) return $v * 100;
        if (is_float($v)) $v = sprintf('%.6F', $v);
        $s = trim(str_replace(["\u{00A0}", ' ', '₺', 'TL', 'TRY'], '', (string)$v));
        if ($s === '') return null;
        $neg = false;
        if ($s[0] === '-' || $s[0] === '(') { $neg = true; $s = trim($s, '-()'); }
        $lastDot = strrpos($s, '.'); $lastComma = strrpos($s, ',');
        if ($lastDot !== false && $lastComma !== false) {
            $dec = $lastDot > $lastComma ? '.' : ',';
            $s = str_replace($dec === '.' ? ',' : '.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($lastComma !== false) {
            // "1,234" ambiguous: treat comma as decimal separator (TR convention) unless multiple commas
            $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif ($lastDot !== false && substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);
        }
        if (!preg_match('/^\d+(\.\d+)?$/', $s)) throw new InvalidArgumentException("Geçersiz tutar: $v");
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $frac = $frac . '000';
        $minor = (int)$int * 100 + (int)substr($frac, 0, 2);
        if ((int)$frac[2] >= 5) $minor += 1;              // half-up on the 3rd decimal
        return $neg ? -$minor : $minor;
    }

    /** Parse a percentage ("21,5", "21.5", "%20") into basis points. */
    public static function parseBp(string|int|float|null $v): ?int
    {
        if ($v === null || $v === '') return null;
        $s = str_replace(['%', ' '], '', (string)$v);
        $m = self::parse($s);                               // reuse: 21.5 -> 2150 "kuruş" == bp
        return $m;
    }

    /** kuruş -> "1234.56" (machine format) */
    public static function toDecimal(?int $minor): ?string
    {
        if ($minor === null) return null;
        $sign = $minor < 0 ? '-' : ''; $a = abs($minor);
        return $sign . intdiv($a, 100) . '.' . str_pad((string)($a % 100), 2, '0', STR_PAD_LEFT);
    }

    /** kuruş -> "1.234,56 ₺" (Türkçe gösterim) */
    public static function format(?int $minor, string $currency = 'TRY'): string
    {
        if ($minor === null) return '—';
        $sign = $minor < 0 ? '-' : ''; $a = abs($minor);
        $s = number_format(intdiv($a, 100), 0, ',', '.') . ',' . str_pad((string)($a % 100), 2, '0', STR_PAD_LEFT);
        return $sign . $s . ($currency === 'TRY' ? ' ₺' : ' ' . $currency);
    }

    public static function bpToDecimal(?int $bp): ?string { return $bp === null ? null : self::toDecimal($bp); }
}
