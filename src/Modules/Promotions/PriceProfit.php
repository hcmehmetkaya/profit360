<?php
declare(strict_types=1);

namespace Profit360\Modules\Promotions;

use Profit360\Core\Db\Db;
use Profit360\Core\Money;
use Profit360\Modules\Alerts\AlertSettings;
use Profit360\Modules\Pricing\PricingEngine;
use Profit360\Modules\ProfitEngine\CargoEstimator;
use Profit360\Modules\ProfitEngine\ProfitService;
use Profit360\Modules\ProfitEngine\TrendyolCargoTariff;

/**
 * Bir mağazada verilen KDV dahil satış fiyatında birim (tek adetlik sipariş) gerçek kâr. Promosyon ve Buybox ekranları ortak kullanır.
 * Komisyon: ürünün son yüklenen Trendyol komisyon tarifesi aralığı → ürün listesindeki oran → mağaza kuralı.
 * Kargo: fiyatın barem aralığı + ürünün paket desisi için gerçek faturalardaki en sık tutar → Trendyol tarifesi → mağaza kuralı.
 */
final class PriceProfit
{
    private array $rules; private int $target; private ?string $provider; private CargoEstimator $est; private PricingEngine $engine;
    /** @var array<string, array> barkod → tarife aralıkları */
    private array $tiers = [];
    /** @var array<int,int> ürün → desi */
    private array $desi = [];

    public function __construct(private Db $db, private int $storeId)
    {
        $this->rules = (new ProfitService($db))->rulesFor($storeId);
        $this->target = (int)AlertSettings::get()['target_margin_bp'];
        $this->provider = $db->val("SELECT cargo_provider FROM orders WHERE store_id=? AND cargo_provider IS NOT NULL AND order_date > NOW() - INTERVAL 90 DAY GROUP BY cargo_provider ORDER BY COUNT(*) DESC LIMIT 1", [$storeId]);
        $this->est = new CargoEstimator($db); $this->engine = new PricingEngine();
        $ct = $db->val("SELECT id FROM promo_imports WHERE kind='commission_tariff' AND store_id=? ORDER BY id DESC LIMIT 1", [$storeId]);
        if ($ct) foreach ($db->all("SELECT barcode, tariffs FROM promo_tariff_items WHERE import_id=?", [$ct]) as $c)
            $this->tiers[(string)$c['barcode']] = (json_decode((string)$c['tariffs'], true) ?: [])[0]['tiers'] ?? [];
    }

    public function targetBp(): int { return $this->target; }
    public function provider(): ?string { return $this->provider; }

    /** @param int[] $productIds */
    public function preloadDesi(array $productIds): void
    {
        $this->desi += CommissionTariffService::productDesi($this->db, $this->storeId, array_values(array_diff($productIds, array_keys($this->desi))));
    }

    /** @return array{bp: ?int, basis: string} */
    public function commission(string $barcode, int $price): array
    {
        foreach ($this->tiers[$barcode] ?? [] as $t)
            if (($t['min'] === null || $price >= $t['min']) && ($t['max'] === null || $price <= $t['max'])) return ['bp' => (int)$t['commission_bp'], 'basis' => 'tariff'];
        $v = $this->db->val("SELECT commission_bp FROM product_listings WHERE store_id=? AND barcode=? AND commission_bp IS NOT NULL LIMIT 1", [$this->storeId, $barcode]);
        if ($v !== null) return ['bp' => (int)$v, 'basis' => 'listing'];
        return ['bp' => $this->rules['commission_bp'] === null ? null : (int)$this->rules['commission_bp'], 'basis' => 'rule'];
    }

    /**
     * @param ?int $cost KDV hariç birim maliyet (null → kâr hesaplanmaz)
     * @return array dökümlü sonuç (tutarlar ondalık metin); maliyet ya da komisyon yoksa yalnız price/commission
     */
    public function evaluate(?int $productId, string $barcode, int $price, ?int $cost, int $vatBp = 2000, ?int $commissionBp = null): array
    {
        $c = $commissionBp !== null ? ['bp' => $commissionBp, 'basis' => 'given'] : $this->commission($barcode, $price);
        $out = ['price' => Money::toDecimal($price), 'commission_pct' => $c['bp'] === null ? null : Money::bpToDecimal($c['bp']), 'commission_basis' => $c['bp'] === null ? 'missing' : $c['basis']];
        if ($cost === null || $c['bp'] === null) return $out;
        if ($productId && !array_key_exists($productId, $this->desi)) $this->preloadDesi([$productId]);
        $d = $productId ? ($this->desi[$productId] ?? null) : null;
        $band = TrendyolCargoTariff::baremBand(Money::exVat($price, $vatBp));
        $ship = $this->est->expected($this->storeId, $this->provider, date('Y-m-d'), $band, $d);
        $e = $this->engine->evaluate(['unit_cost' => $cost, 'commission_bp' => $c['bp'], 'shipping' => $ship['amount'] ?? (int)($this->rules['shipping_estimate'] ?? 0),
            'service_fee' => (int)($this->rules['service_fee_estimate'] ?? 0), 'packaging' => (int)($this->rules['packaging_per_order'] ?? 0),
            'vat_bp' => $vatBp, 'fee_vat_bp' => (int)($this->rules['fee_vat_bp'] ?? 2000)], $price);
        return $out + ['net_sales' => Money::toDecimal($e['net_sales']), 'commission' => Money::toDecimal($e['commission']), 'shipping' => Money::toDecimal($e['shipping']),
            'shipping_basis' => $ship['basis'] ?? 'rule', 'shipping_note' => $ship['note'] ?? 'Mağaza kuralındaki kargo tahmini', 'desi' => $d,
            'service_fee' => Money::toDecimal($e['service_fee']), 'packaging' => Money::toDecimal($e['packaging']), 'unit_cost' => Money::toDecimal($e['unit_cost']),
            'profit' => Money::toDecimal($e['profit']), 'margin_pct' => Money::bpToDecimal($e['margin_bp']), 'below_target' => $e['margin_bp'] < $this->target, '_p' => $e['profit']];
    }
}
