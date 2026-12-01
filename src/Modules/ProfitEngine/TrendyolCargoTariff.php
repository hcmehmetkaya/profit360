<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

/**
 * Trendyol anlaşmalı kargo tarifesi — YALNIZ YEDEK tahmin içindir (gerçek kargo faturası kalemi ve son 90 günün gerçek
 * fatura ortalaması her zaman önce gelir). Kaynak: satıcının paylaştığı Trendyol dokümanları (HİKWO, 2026-12-01):
 *  - "5 Ekim 2026 itibarıyla geçerli KDV hariç kargo fiyatları" — şimdilik yalnız PTT sütunu, 0–53 desi aktarıldı.
 *  - "Kargo Barem Destek Uygulaması" Tablo 2 (10 Ağustos 2026'dan itibaren taşımaya geçen siparişler): KDV hariç paket
 *    tutarı 0–199,99 ve 200–349,99 TL aralıkları. Tablo 1 (hızlı teslimat koşulları) elimizde yok; Tablo 2 kullanılır.
 * Tutarlar KDV HARİÇ kuruş. Tarife değişince yeni dönem eklenir; eski dönem silinmez.
 */
final class TrendyolCargoTariff
{
    public const BAREM_LIMITS = [20000, 35000];          // KDV hariç paket tutarı üst sınırları (199,99 / 349,99 TL)

    private const BAREM = [
        'ptt' => ['from' => '2026-08-10', 'bands' => [7333, 7874]],
    ];

    private const DESI = [
        'ptt' => ['from' => '2026-10-05', 'prices' => [
            8195, 8195, 8195, 10000, 10560, 11061, 12083, 12917, 13830, 15000,          // 0–9
            16980, 17821, 18717, 19616, 20514, 21408, 22304, 23202, 24098, 24997,      // 10–19
            25894, 26790, 27687, 28583, 29479, 30377, 31275, 32171, 33067, 33964,      // 20–29
            34860, 72028, 73765, 75502, 77239, 78975, 80713, 82448, 84186, 85922,      // 30–39
            87659, 89395, 91133, 92869, 94606, 96342, 98079, 99816, 101553, 103289,    // 40–49
            105027, 106762, 108500, 110236,                                             // 50–53
        ]],
    ];

    /** Kargo firması adından tarife anahtarı ("PTT Kargo Marketplace" → ptt). */
    public static function carrier(?string $provider): ?string
    {
        $p = mb_strtolower((string)$provider);
        return str_contains($p, 'ptt') ? 'ptt' : null;
    }

    /** Barem aralığı: 1 = 0–199,99; 2 = 200–349,99; 0 = barem dışı (desiye göre). */
    public static function baremBand(int $packageExVat): int
    {
        foreach (self::BAREM_LIMITS as $i => $limit) if ($packageExVat < $limit) return $i + 1;
        return 0;
    }

    /** @return ?array{0:int,1:string} [KDV hariç kuruş, açıklama] */
    public static function price(?string $carrier, string $date, int $band, ?int $desi): ?array
    {
        if (!$carrier) return null;
        $d = substr($date, 0, 10);
        if ($band > 0) {
            $b = self::BAREM[$carrier] ?? null;
            if (!$b || $d < $b['from']) return null;
            return [$b['bands'][$band - 1], 'Trendyol barem tablosu (Tablo 2, ' . ($band === 1 ? '0–199,99' : '200–349,99') . ' TL)'];
        }
        $t = self::DESI[$carrier] ?? null;
        if (!$t || $desi === null || $d < $t['from'] || !isset($t['prices'][$desi])) return null;
        return [$t['prices'][$desi], "Trendyol anlaşmalı kargo tarifesi ($desi desi)"];
    }
}
