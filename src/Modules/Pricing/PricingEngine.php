<?php
declare(strict_types=1);

namespace Profit360\Modules\Pricing;

use InvalidArgumentException;
use Profit360\Core\Money;

/**
 * Akıllı fiyatlandırma motoru (saf). Fiyat P = KDV DAHİL satış fiyatı (kuruş).
 *
 * Kâr(P) = P/(1+v) − P·c/(1+f) − F
 *   v: satış KDV oranı, c: komisyon oranı (KDV dahil fiyat üzerinden), f: pazaryeri fatura KDV oranı
 *   F: sabit giderler (KDV hariç) = ürün maliyeti + kargo/(1+f) + hizmet/(1+f) + ambalaj + reklam
 * Hedef marj m (KDV hariç net satış üzerinden): Kâr = m·P/(1+v)
 *   ⇒ P = F·(B+v)(B+f) / ((B−m)(B+f) − c(B+v))     (B = 10000, oranlar baz puan)
 * Tüm işlemler tam sayı; fiyatlar yukarı yuvarlanır ki hedef marj garanti olsun.
 */
final class PricingEngine
{
    private const B = Money::BP;

    /**
     * @param array $p ['unit_cost' (KDV hariç), 'commission_bp', 'shipping' (KDV dahil), 'service_fee' (KDV dahil)=0, 'packaging' (KDV hariç)=0,
     *                  'ad_cost' (KDV hariç, birim başı)=0, 'vat_bp'=2000, 'fee_vat_bp'=2000, 'target_margin_bp', 'min_margin_bp'=0,
     *                  'current_price'? (KDV dahil), 'campaign_discount_bp'?, 'rounding' => 'none'|'90'|'99'|'integer']
     */
    public function quote(array $p): array
    {
        foreach (['unit_cost', 'commission_bp', 'shipping', 'target_margin_bp'] as $k) if (!isset($p[$k])) throw new InvalidArgumentException("$k gerekli");
        $v = (int)($p['vat_bp'] ?? 2000); $f = (int)($p['fee_vat_bp'] ?? 2000); $c = (int)$p['commission_bp'];
        $fixed = $this->fixed($p);
        $breakEven = $this->priceForMargin($fixed, 0, $c, $v, $f);
        $minPrice = $this->priceForMargin($fixed, (int)($p['min_margin_bp'] ?? 0), $c, $v, $f);
        $target = $this->priceForMargin($fixed, (int)$p['target_margin_bp'], $c, $v, $f);
        $recommended = $target === null ? null : $this->round($target, (string)($p['rounding'] ?? '90'));
        $out = [
            'fixed_costs_ex_vat' => $fixed,
            'break_even_price' => $breakEven,
            'min_price' => $minPrice,
            'target_price' => $target,
            'recommended_price' => $recommended,
            'recommended' => $recommended === null ? null : $this->evaluate($p, $recommended),
        ];
        if (isset($p['current_price'])) {
            $cur = (int)$p['current_price'];
            $out['current'] = $this->evaluate($p, $cur);
            $out['max_discount_bp'] = $minPrice === null || $cur <= 0 ? null : max(0, Money::ratioBp($cur - $minPrice, $cur));
            $out['max_discount_amount'] = $minPrice === null ? null : max(0, $cur - $minPrice);
            if (isset($p['campaign_discount_bp'])) {
                $camp = $cur - Money::pct($cur, (int)$p['campaign_discount_bp']);
                $out['campaign_price'] = $camp;
                $out['campaign'] = $this->evaluate($p, $camp);
            }
            if ($recommended !== null) {
                $out['change_impact'] = [
                    'price_delta' => $recommended - $cur,
                    'profit_per_unit_delta' => $out['recommended']['profit'] - $out['current']['profit'],
                ];
            }
        }
        $out['without_ads'] = $this->evaluate(array_replace($p, ['ad_cost' => 0]), $out['recommended_price'] ?? (int)($p['current_price'] ?? 0));
        return $out;
    }

    /** Verilen fiyattan birim kâr dökümü. */
    public function evaluate(array $p, int $price): array
    {
        $v = (int)($p['vat_bp'] ?? 2000); $f = (int)($p['fee_vat_bp'] ?? 2000);
        $net = Money::exVat($price, $v);
        $commission = Money::exVat(Money::pct($price, (int)$p['commission_bp']), $f);
        $shipping = Money::exVat((int)$p['shipping'], $f);
        $service = Money::exVat((int)($p['service_fee'] ?? 0), $f);
        $cost = (int)$p['unit_cost']; $pack = (int)($p['packaging'] ?? 0); $ad = (int)($p['ad_cost'] ?? 0);
        $profit = $net - $commission - $shipping - $service - $cost - $pack - $ad;
        return ['price' => $price, 'net_sales' => $net, 'output_vat' => $price - $net, 'commission' => $commission, 'shipping' => $shipping, 'service_fee' => $service,
            'unit_cost' => $cost, 'packaging' => $pack, 'ad_cost' => $ad, 'profit' => $profit, 'margin_bp' => Money::ratioBp($profit, $net),
            'markup_bp' => $cost > 0 ? Money::ratioBp($profit, $cost) : null];
    }

    /** Toplu simülasyon: her ürün için mevcut ve yeni fiyat (yüzde değişim veya hedef marj). */
    public function simulate(array $items, array $scenario): array
    {
        $rows = []; $tot = ['current_profit' => 0, 'new_profit' => 0];
        foreach ($items as $it) {
            $cur = (int)$it['current_price'];
            $new = match ($scenario['mode'] ?? 'change') {
                'target_margin' => $this->round((int)($this->priceForMargin($this->fixed($it), (int)$scenario['margin_bp'], (int)$it['commission_bp'], (int)($it['vat_bp'] ?? 2000), (int)($it['fee_vat_bp'] ?? 2000)) ?? $cur), (string)($scenario['rounding'] ?? '90')),
                default => $cur + Money::pct($cur, (int)$scenario['change_bp']),
            };
            $a = $this->evaluate($it, $cur); $b = $this->evaluate($it, $new);
            $qty = (int)($it['expected_qty'] ?? 1);
            $rows[] = ['product_id' => $it['product_id'] ?? null, 'sku' => $it['sku'] ?? null, 'current' => $a, 'new' => $b, 'expected_qty' => $qty];
            $tot['current_profit'] += $a['profit'] * $qty; $tot['new_profit'] += $b['profit'] * $qty;
        }
        $tot['delta'] = $tot['new_profit'] - $tot['current_profit'];
        return ['rows' => $rows, 'totals' => $tot, 'note' => 'Simülasyon talep miktarının değişmediğini varsayar (fiyat esnekliği modellenmez).'];
    }

    private function fixed(array $p): int
    {
        $f = (int)($p['fee_vat_bp'] ?? 2000);
        return (int)$p['unit_cost'] + Money::exVat((int)$p['shipping'], $f) + Money::exVat((int)($p['service_fee'] ?? 0), $f) + (int)($p['packaging'] ?? 0) + (int)($p['ad_cost'] ?? 0);
    }

    /** null: bu komisyon/marj kombinasyonunda hiçbir fiyat hedefe ulaşamaz. */
    private function priceForMargin(int $fixed, int $m, int $c, int $v, int $f): ?int
    {
        $den = (self::B - $m) * (self::B + $f) - $c * (self::B + $v);
        if ($den <= 0) return null;
        $num = $fixed * (self::B + $v) * (self::B + $f);
        $q = intdiv($num, $den);
        return $num % $den === 0 ? $q : $q + 1;           // yukarı yuvarla
    }

    /** Psikolojik yuvarlama (her zaman yukarı): '90' → x9,90 ; '99' → x,99 ; 'integer' → tam lira. */
    private function round(int $price, string $mode): int
    {
        return match ($mode) {
            '90' => intdiv(max(0, $price - 990) + 999, 1000) * 1000 + 990,
            '99' => intdiv(max(0, $price - 99) + 99, 100) * 100 + 99,
            'integer' => intdiv($price + 99, 100) * 100,
            default => $price,
        };
    }
}
