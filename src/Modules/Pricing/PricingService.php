<?php
declare(strict_types=1);

namespace Profit360\Modules\Pricing;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Catalog\ProductService;
use Profit360\Modules\Catalog\Support\Filters;
use Profit360\Modules\Catalog\Support\Input;
use Profit360\Modules\ProfitEngine\ProfitService;

/**
 * PricingEngine (saf, kuruş/baz puan) etrafında API dönüşümleri: para string ⇄ kuruş, `_pct` string ⇄ baz puan.
 * Varsayılanlar: ürünün güncel maliyeti, listing komisyonu (yoksa mağaza/firma kuralı), kargo/hizmet tahmini (mağaza/firma kuralı), güncel liste fiyatı.
 */
final class PricingService
{
    public const ROUNDING = ['none', '90', '99', 'integer'];
    /** Çıktıda oran olan (baz puan) anahtarlar → `_pct` */
    private const BP_KEYS = ['margin_bp' => 'margin_pct', 'markup_bp' => 'markup_pct', 'max_discount_bp' => 'max_discount_pct', 'commission_bp' => 'commission_pct',
        'vat_bp' => 'vat_pct', 'fee_vat_bp' => 'fee_vat_pct', 'target_margin_bp' => 'target_margin_pct', 'min_margin_bp' => 'min_margin_pct', 'campaign_discount_bp' => 'campaign_discount_pct'];
    /** Para olmayan tam sayılar */
    private const PLAIN_KEYS = ['product_id', 'expected_qty', 'store_id'];

    private static function db(): Db { return Database::tenant(); }

    /** Motor çıktısını API biçimine çevirir (özyinelemeli). */
    public static function present(mixed $v, ?string $key = null): mixed
    {
        if (is_array($v)) {
            $o = [];
            foreach ($v as $k => $x) {
                if (is_string($k) && isset(self::BP_KEYS[$k])) $o[self::BP_KEYS[$k]] = $x === null ? null : Money::bpToDecimal((int)$x);
                else $o[$k] = self::present($x, is_string($k) ? $k : null);
            }
            return $o;
        }
        if (is_int($v) && !in_array($key, self::PLAIN_KEYS, true)) return Money::toDecimal($v);
        return $v;
    }

    /** Ürün için ön doldurma değerleri (iç biçim). */
    public static function defaultsRaw(int $productId, ?int $storeId = null): array
    {
        $db = self::db();
        $p = ProductService::find($productId);
        $lq = "SELECT pl.*, s.marketplace, s.name store_name FROM product_listings pl JOIN stores s ON s.id=pl.store_id AND s.deleted_at IS NULL WHERE pl.product_id=?";
        $listing = $storeId ? $db->one("$lq AND pl.store_id=? ORDER BY pl.updated_at DESC LIMIT 1", [$productId, $storeId])
            : $db->one("$lq ORDER BY (pl.list_price IS NULL), pl.updated_at DESC, pl.id LIMIT 1", [$productId]);
        $sid = $storeId ?? ($listing ? (int)$listing['store_id'] : null);
        if ($sid === null) {   // listing yok: firmanın tek aktif mağazası varsa onun kuralları
            $only = $db->all("SELECT id FROM stores WHERE deleted_at IS NULL AND status='active' LIMIT 2");
            if (count($only) === 1) $sid = (int)$only[0]['id'];
        }
        $rules = (new ProfitService($db))->rulesFor($sid ?? 0);
        $commission = $listing && $listing['commission_bp'] !== null ? (int)$listing['commission_bp'] : ($rules['commission_bp'] === null ? null : (int)$rules['commission_bp']);
        return [
            'product_id' => $productId, 'store_id' => $sid, 'store_name' => $listing['store_name'] ?? null, 'marketplace' => $listing['marketplace'] ?? null,
            'unit_cost' => $p['current_cost'] === null ? null : (int)$p['current_cost'],
            'commission_bp' => $commission,
            'shipping' => $rules['shipping_estimate'] === null ? null : (int)$rules['shipping_estimate'],
            'service_fee' => $rules['service_fee_estimate'] === null ? 0 : (int)$rules['service_fee_estimate'],
            'packaging' => (int)($rules['packaging_per_order'] ?? 0),
            'vat_bp' => (int)$p['vat_bp'], 'fee_vat_bp' => (int)($rules['fee_vat_bp'] ?? 2000),
            'current_price' => $listing && $listing['list_price'] !== null ? (int)$listing['list_price'] : null,
            'sources' => [
                'unit_cost' => $p['current_cost'] === null ? 'missing' : 'cost_version',
                'commission' => $listing && $listing['commission_bp'] !== null ? 'listing' : ($commission === null ? 'missing' : 'rules'),
                'shipping' => $rules['shipping_estimate'] === null ? 'missing' : 'rules',
                'current_price' => $listing && $listing['list_price'] !== null ? 'listing' : 'missing',
            ],
        ];
    }

    public static function defaults(int $productId, ?int $storeId): array
    {
        $d = self::defaultsRaw($productId, $storeId);
        $p = ProductService::find($productId);
        return ['defaults' => self::present(array_diff_key($d, ['sources' => 1])) + ['sources' => $d['sources']],
            'product' => ['id' => (int)$p['id'], 'sku' => $p['sku'], 'name' => $p['name']]];
    }

    /** /pricing/quote girdisi → motor parametreleri */
    public static function quoteParams(array $d): array
    {
        $err = []; $def = null;
        if (!empty($d['product_id'])) {
            $pid = (string)$d['product_id'];
            if (!ctype_digit($pid)) throw HttpError::notFound('Ürün');
            $def = self::defaultsRaw((int)$pid, isset($d['store_id']) && ctype_digit((string)$d['store_id']) ? (int)$d['store_id'] : null);
        }
        $pick = fn(string $k, ?int $v, $fallbackKey) => $v ?? ($def[$fallbackKey] ?? null);
        $p = [];
        $p['unit_cost'] = $pick('unit_cost', Input::money($d, 'unit_cost', $err), 'unit_cost');
        $p['commission_bp'] = $pick('commission_pct', Input::pct($d, 'commission_pct', $err, false, 0, 9999), 'commission_bp');
        $p['shipping'] = $pick('shipping', Input::money($d, 'shipping', $err), 'shipping');
        $p['service_fee'] = $pick('service_fee', Input::money($d, 'service_fee', $err), 'service_fee') ?? 0;
        $p['packaging'] = $pick('packaging', Input::money($d, 'packaging', $err), 'packaging') ?? 0;
        $p['ad_cost'] = Input::money($d, 'ad_cost', $err) ?? 0;
        $p['vat_bp'] = $pick('vat_pct', Input::pct($d, 'vat_pct', $err, false, 0, 10000), 'vat_bp') ?? 2000;
        $p['fee_vat_bp'] = $pick('fee_vat_pct', Input::pct($d, 'fee_vat_pct', $err, false, 0, 10000), 'fee_vat_bp') ?? 2000;
        $p['target_margin_bp'] = Input::pct($d, 'target_margin_pct', $err, true, -10000, 9999);
        if (($m = Input::pct($d, 'min_margin_pct', $err, false, -10000, 9999)) !== null) $p['min_margin_bp'] = $m;
        if (($cp = $pick('current_price', Input::money($d, 'current_price', $err), 'current_price')) !== null) $p['current_price'] = $cp;
        if (($cd = Input::pct($d, 'campaign_discount_pct', $err, false, 0, 10000)) !== null) $p['campaign_discount_bp'] = $cd;
        $p['rounding'] = self::rounding($d, $err);
        foreach (['unit_cost' => 'unit_cost', 'commission_bp' => 'commission_pct', 'shipping' => 'shipping'] as $k => $api)
            if ($p[$k] === null && !isset($err[$api])) $err[$api] = 'Bu alan zorunlu.';
        if (isset($p['campaign_discount_bp']) && !isset($p['current_price']) && !isset($err['current_price'])) $err['current_price'] = 'Kampanya hesabı için mevcut fiyat gerekli.';
        Input::fail($err);
        return $p;
    }

    private static function rounding(array $d, array &$err): string
    {
        $r = (string)($d['rounding'] ?? '90');
        if (!in_array($r, self::ROUNDING, true)) { $err['rounding'] = 'Yuvarlama: none, 90, 99 ya da integer.'; return '90'; }
        return $r;
    }

    public static function quote(array $d): array
    {
        $p = self::quoteParams($d);
        $q = (new PricingEngine())->quote($p);
        $out = self::present($q);
        $out['input'] = self::present(array_diff_key($p, ['rounding' => 1])) + ['rounding' => $p['rounding']];
        $out['notes'] = [];
        if ($q['target_price'] === null) $out['notes'][] = 'Bu komisyon oranı ve hedef marjla hiçbir fiyat hedefe ulaşamaz. Hedef marjı ya da giderleri düşürün.';
        $out['notes'][] = 'Fiyatlar KDV dahildir; kâr ve marj KDV hariç net satış üzerinden hesaplanır.';
        return $out;
    }

    /** {product_ids|filters, mode:"change"|"target_margin", change_pct?, margin_pct?, rounding?, store_id?} */
    public static function simulate(array $d): array
    {
        $err = [];
        $mode = (string)($d['mode'] ?? 'change');
        if (!in_array($mode, ['change', 'target_margin'], true)) $err['mode'] = 'Mod: change ya da target_margin.';
        $scenario = ['mode' => $mode, 'rounding' => self::rounding($d, $err)];
        if ($mode === 'change') $scenario['change_bp'] = Input::pct($d, 'change_pct', $err, true, -9999, 100000);
        if ($mode === 'target_margin') $scenario['margin_bp'] = Input::pct($d, 'margin_pct', $err, true, -10000, 9999);
        Input::fail($err);
        $db = self::db();
        if (array_key_exists('product_ids', $d) && $d['product_ids'] !== null) {
            $ids = Input::ids($d['product_ids']);
            if (!$ids) throw HttpError::validation(['product_ids' => 'En az bir ürün seçin.']);
            $ids = array_map('intval', array_column($db->all("SELECT id FROM products WHERE id IN (" . Db::in($ids) . ") ORDER BY id", $ids), 'id'));
        } else {
            $fq = is_array($d['filters'] ?? null) ? $d['filters'] : [];
            $f = Filters::fromQuery($fq); $p = [];
            $ids = array_map('intval', array_column($db->all("SELECT p.id FROM products p" . ProductService::where($f, $fq, $p) . " AND p.active=1 ORDER BY p.id LIMIT 501", $p), 'id'));
        }
        if (count($ids) > 500) throw HttpError::validation(['product_ids' => 'Simülasyon en fazla 500 ürünle çalışır; filtreyi daraltın.']);
        $storeId = isset($d['store_id']) && ctype_digit((string)$d['store_id']) ? (int)$d['store_id'] : null;
        // beklenen adet: son 30 gün satılan adet (talep değişmez varsayımı)
        $qty = [];
        if ($ids) foreach ($db->all("SELECT product_id, SUM(kept_qty) u FROM order_line_profit WHERE product_id IN (" . Db::in($ids) . ") AND order_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) GROUP BY product_id", $ids) as $r) $qty[(int)$r['product_id']] = (int)$r['u'];
        $items = []; $skipped = [];
        foreach ($ids as $pid) {
            $def = self::defaultsRaw($pid, $storeId);
            $missing = array_keys(array_filter(['unit_cost' => $def['unit_cost'], 'commission_pct' => $def['commission_bp'], 'shipping' => $def['shipping'], 'current_price' => $def['current_price']], fn($v) => $v === null));
            if ($missing) { $skipped[] = ['product_id' => $pid, 'missing' => $missing, 'message' => 'Eksik veri: ' . implode(', ', $missing)]; continue; }
            $sku = $db->val("SELECT sku FROM products WHERE id=?", [$pid]);
            $items[] = ['product_id' => $pid, 'sku' => $sku, 'unit_cost' => $def['unit_cost'], 'commission_bp' => $def['commission_bp'], 'shipping' => $def['shipping'],
                'service_fee' => $def['service_fee'], 'packaging' => $def['packaging'], 'vat_bp' => $def['vat_bp'], 'fee_vat_bp' => $def['fee_vat_bp'],
                'current_price' => $def['current_price'], 'expected_qty' => $qty[$pid] ?? 0];
        }
        $res = (new PricingEngine())->simulate($items, $scenario);
        return ['rows' => self::present($res['rows']), 'totals' => self::present($res['totals']), 'skipped' => $skipped,
            'notes' => [$res['note'], 'Beklenen adet: son 30 günde satılan adet.']];
    }
}
