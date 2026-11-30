<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

use Profit360\Core\Money;
use Profit360\Core\Spreadsheet;

/**
 * Aktarım hücresi çözücüleri (tüm işleyiciler kullanabilir). Geçersiz değer → \InvalidArgumentException (Türkçe mesaj);
 * boş hücre → null. Para kuruş, oran baz puan döner; kayan nokta kullanılmaz.
 */
final class ImportValue
{
    public static function text(?string $v, int $max = 400): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (str_starts_with($v, "'")) $v = substr($v, 1);           // CSV enjeksiyon koruması öneki
        return mb_substr($v, 0, $max);
    }

    public static function money(?string $v): ?int
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        try { return Money::parse($v); } catch (\InvalidArgumentException) { throw new \InvalidArgumentException('Geçerli bir tutar girin (ör. 1.234,56).'); }
    }

    public static function pct(?string $v): ?int
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        try { $bp = Money::parseBp($v); } catch (\InvalidArgumentException) { throw new \InvalidArgumentException('Geçerli bir oran girin (ör. 20 ya da %21,5).'); }
        if ($bp < 0 || $bp > 10000) throw new \InvalidArgumentException('Oran 0 ile 100 arasında olmalı.');
        return $bp;
    }

    public static function int(?string $v): ?int
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $v = preg_replace('/[.,]0+$/', '', $v);
        if (!preg_match('/^-?\d{1,9}$/', $v)) throw new \InvalidArgumentException('Tam sayı girin.');
        return (int)$v;
    }

    public static function bool(?string $v): ?bool
    {
        $n = mb_strtolower(trim((string)$v));
        if ($n === '') return null;
        if (in_array($n, ['1', 'evet', 'e', 'true', 'yes', 'var', 'x'], true)) return true;
        if (in_array($n, ['0', 'hayır', 'hayir', 'h', 'false', 'no', 'yok'], true)) return false;
        throw new \InvalidArgumentException('Evet ya da Hayır girin.');
    }

    public static function date(?string $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $d = Spreadsheet::date($v) ?? throw new \InvalidArgumentException('Geçerli bir tarih girin (GG.AA.YYYY).');
        return $d;
    }

    /** Tarih + (varsa) saat → Y-m-d H:i:s. Excel seri tarih-saati (46023.5) de kabul edilir. */
    public static function dateTime(?string $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (is_numeric($v) && (float)$v > 20000 && (float)$v < 80000) {
            $sec = (int)round(((float)$v - 25569) * 86400);
            return gmdate('Y-m-d H:i:s', $sec);
        }
        $d = self::date($v);
        $t = preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*$/', $v, $m) && (int)$m[1] < 24 && (int)$m[2] < 60 ? sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0) : '00:00:00';
        return "$d $t";
    }

    /** Başlık / eş anlamlı eşleştirme için: küçük harf, Türkçe aksansız, yalnız harf-rakam. */
    public static function norm(string $s): string
    {
        $s = strtr($s, ['İ' => 'i', 'I' => 'ı']);
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
        return preg_replace('/[^a-z0-9]+/', '', $s) ?? '';
    }
}
