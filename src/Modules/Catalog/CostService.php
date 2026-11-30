<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;

/**
 * Maliyet sürümleri — TEK yazma kapısı (API, toplu işlem, yüzde güncelleme, Excel aktarımı, KOBIFIX360 entegrasyonu).
 *
 * Kurallar:
 *  1. cost_versions satırları DEĞİŞMEZ: güncelleme/silme yoktur; her değişiklik yeni satırdır.
 *  2. total = bileşenlerin toplamı (KDV hariç, kuruş). Bileşenler negatif olamaz.
 *  3. Ürünün hiç sürümü yoksa ve valid_from verilmemişse → ilk maliyet, '2000-01-01 00:00:00' (tüm geçmişe uygulanır).
 *     Sürüm varsa ve valid_from verilmemişse → şimdi.
 *  4. Önceki sürüm varken valid_from < bugün → geçmişe dönük düzeltme: `costs.retroactive` izni + gerekçe zorunlu,
 *     is_correction=1, change_log kaydı.
 *  5. Üretim bileşenleri (raw_material, labor, energy, waste, overhead) paket özelliği `production_costs` ister.
 *  6. products.current_cost güncellenir, profit.recalculate_product kuyruğa konur (valid_from'dan itibaren), cost.changed.v1 yayınlanır.
 */
final class CostService
{
    public const COMPONENTS = ['purchase', 'raw_material', 'labor', 'energy', 'packaging', 'waste', 'freight', 'customs', 'overhead'];
    public const PRODUCTION = ['raw_material', 'labor', 'energy', 'waste', 'overhead'];
    public const SOURCES = ['manual', 'import', 'bulk', 'percent', 'kobifix'];
    public const INITIAL_VALID_FROM = '2000-01-01 00:00:00';
    public const COMPONENT_LABELS = [
        'purchase' => 'Alış maliyeti', 'raw_material' => 'Hammadde', 'labor' => 'İşçilik', 'energy' => 'Enerji', 'packaging' => 'Ambalaj',
        'waste' => 'Fire', 'freight' => 'Nakliye', 'customs' => 'Gümrük', 'overhead' => 'Genel üretim gideri',
    ];

    private static function db(): Db { return Database::tenant(); }

    /**
     * @param array<string,int> $components kuruş (KDV hariç)
     * @param string[] $permissions çağıranın izinleri (Permissions::forRole)
     * @return array oluşturulan sürüm (self::present biçiminde değil, ham satır + previous_total)
     */
    public static function addVersion(int $productId, array $components, ?string $validFrom, ?string $reason, string $source, ?int $userId, array $permissions, ?int $importId = null): array
    {
        if (!in_array($source, self::SOURCES, true)) throw new \InvalidArgumentException("Geçersiz maliyet kaynağı: $source");
        $db = self::db();
        $product = $db->one("SELECT id, sku, name FROM products WHERE id=?", [$productId]) ?? throw HttpError::notFound('Ürün');

        // --- bileşenler
        $err = []; $c = array_fill_keys(self::COMPONENTS, 0);
        foreach ($components as $k => $v) {
            if (!in_array($k, self::COMPONENTS, true)) { $err["components.$k"] = 'Bilinmeyen maliyet bileşeni.'; continue; }
            if (!is_int($v)) { $err["components.$k"] = 'Geçerli bir tutar girin.'; continue; }
            if ($v < 0) { $err["components.$k"] = 'Maliyet negatif olamaz.'; continue; }
            if ($v > 100_000_000_000) { $err["components.$k"] = 'Tutar çok büyük.'; continue; }
            $c[$k] = $v;
        }
        if (!$components) $err['components'] = 'En az bir maliyet bileşeni girin.';
        if ($err) throw HttpError::validation($err);
        $total = array_sum($c);

        $reason = $reason === null ? null : (trim($reason) === '' ? null : mb_substr(trim($reason), 0, 500));

        // --- üretim maliyetleri paket özelliği
        if (array_filter(array_intersect_key($c, array_flip(self::PRODUCTION)))) {
            $company = Tenant::require();
            if (!Entitlements::hasFeature($company, 'production_costs'))
                throw HttpError::planLimit('Üretim maliyeti bileşenleri (hammadde, işçilik, enerji, fire, genel üretim gideri) mevcut paketinizde bulunmuyor. BUSINESS paketine yükselterek kullanabilirsiniz.', ['feature' => 'production_costs']);
        }

        return $db->tx(function (Db $db) use ($product, $productId, $c, $total, $validFrom, $reason, $source, $userId, $permissions, $importId) {
            // aynı ürüne eşzamanlı iki yazım "ilk maliyet" kararını bozmasın
            $db->one("SELECT id FROM products WHERE id=? FOR UPDATE", [$productId]);
            $hasPrior = (bool)$db->val("SELECT 1 FROM cost_versions WHERE product_id=? LIMIT 1", [$productId]);
            $now = date('Y-m-d H:i:s');
            $isCorrection = false;
            if ($validFrom === null || trim($validFrom) === '') {
                $vf = $hasPrior ? $now : self::INITIAL_VALID_FROM;
            } else {
                $vf = \Profit360\Modules\Catalog\Support\Input::parseDateTime($validFrom) ?? throw HttpError::validation(['valid_from' => 'Geçerli bir tarih girin (YYYY-AA-GG).']);
                if ($vf < '2000-01-01 00:00:00') throw HttpError::validation(['valid_from' => 'Geçerlilik tarihi 2000 yılından önce olamaz.']);
                if ($hasPrior && $vf < date('Y-m-d 00:00:00')) {
                    if (!in_array('costs.retroactive', $permissions, true)) throw HttpError::forbidden('Geçmişe dönük maliyet düzeltmesi için yetkiniz yok. Firma yöneticinizden "Geçmişe dönük maliyet düzeltmesi" izni isteyin.');
                    if ($reason === null || mb_strlen($reason) < 3) throw HttpError::validation(['reason' => 'Geçmişe dönük maliyet düzeltmesi için gerekçe zorunludur.']);
                    $isCorrection = true;
                }
            }
            $prev = $db->one("SELECT * FROM cost_versions WHERE product_id=? AND valid_from <= ? ORDER BY valid_from DESC, id DESC LIMIT 1", [$productId, $vf]);
            $id = $db->insert('cost_versions', $c + [
                'product_id' => $productId, 'valid_from' => $vf, 'total' => $total, 'currency' => 'TRY', 'source' => $source, 'import_id' => $importId,
                'is_correction' => $isCorrection ? 1 : 0, 'reason' => $reason, 'created_by' => $userId, 'created_at' => $now,
            ]);
            $current = self::refreshCurrentCost($productId);
            $db->insert('change_log', [
                'entity' => 'cost_version', 'entity_id' => (string)$productId, 'action' => $isCorrection ? 'retro_correction' : ($hasPrior ? 'cost_added' : 'initial_cost'),
                'before_data' => $prev ? ['cost_version_id' => (int)$prev['id'], 'total' => (int)$prev['total'], 'valid_from' => $prev['valid_from']] : null,
                'after_data' => ['cost_version_id' => $id, 'total' => $total, 'valid_from' => $vf, 'components' => $c, 'source' => $source],
                'reason' => $reason, 'user_id' => $userId, 'created_at' => $now,
            ]);
            Outbox::publish('cost.changed.v1', [
                'product_id' => $productId, 'sku' => $product['sku'], 'cost_version_id' => $id, 'valid_from' => $vf, 'total' => $total,
                'previous_total' => $prev ? (int)$prev['total'] : null, 'current_cost' => $current, 'is_correction' => $isCorrection, 'source' => $source,
            ], 'cost.changed:' . Tenant::id() . ':' . $id);
            // Etkilenen siparişler: yalnız bu ürünün, valid_from'dan itibaren (idempotent: girdi değişmeyen sipariş yeni sürüm üretmez)
            Queue::push('profit.recalculate_product', ['product_id' => $productId, 'from' => $vf, 'reason' => $isCorrection ? 'correction' : 'cost_change'],
                null, 'recalc:product:' . Tenant::id() . ':' . $productId . ':' . md5($vf));
            if ($isCorrection) Audit::log('cost.retro_correction', "product:$productId", ['cost_version_id' => $id, 'valid_from' => $vf, 'total' => $total, 'reason' => $reason]);
            return ['id' => $id, 'product_id' => $productId, 'valid_from' => $vf, 'total' => $total, 'components' => $c, 'is_correction' => $isCorrection,
                'previous_total' => $prev ? (int)$prev['total'] : null, 'source' => $source, 'reason' => $reason];
        });
    }

    /** Bugün geçerli sürüm → products.current_cost (gelecek tarihli sürümler günlük iş ile devreye girer). */
    public static function refreshCurrentCost(int $productId): ?int
    {
        $db = self::db();
        $v = $db->val("SELECT total FROM cost_versions WHERE product_id=? AND valid_from <= ? ORDER BY valid_from DESC, id DESC LIMIT 1", [$productId, date('Y-m-d H:i:s')]);
        $cur = $v === null ? null : (int)$v;
        $db->q("UPDATE products SET current_cost=?, updated_at=NOW() WHERE id=? AND NOT (current_cost <=> ?)", [$cur, $productId, $cur]);
        return $cur;
    }

    /** Günlük iş: gelecek tarihli sürümleri current_cost'a yansıtır. */
    public static function refreshAllCurrentCosts(): array
    {
        $n = 0;
        foreach (self::db()->all("SELECT DISTINCT product_id FROM cost_versions WHERE valid_from > DATE_SUB(NOW(), INTERVAL 2 DAY)") as $r) { self::refreshCurrentCost((int)$r['product_id']); $n++; }
        return ['checked' => $n];
    }

    /** Bugün geçerli sürüm (bileşenleriyle) */
    public static function currentVersion(int $productId): ?array
    {
        return self::db()->one("SELECT * FROM cost_versions WHERE product_id=? AND valid_from <= ? ORDER BY valid_from DESC, id DESC LIMIT 1", [$productId, date('Y-m-d H:i:s')]);
    }

    /**
     * Yüzdesel güncelleme: yeni toplam = eski + Money::pct(eski, bp). Fark bileşenlere ağırlıklarıyla kuruş kaybı olmadan dağıtılır
     * (toplam = bileşenler toplamı değişmezi korunur).
     * @return array<string,int> yeni bileşenler
     */
    public static function applyPercent(array $version, int $changeBp): array
    {
        $comp = []; foreach (self::COMPONENTS as $k) $comp[$k] = (int)$version[$k];
        $total = array_sum($comp);
        $delta = Money::pct($total, $changeBp);
        if ($delta === 0 || $total === 0) return $comp;
        foreach (Money::allocate($delta, $comp) as $k => $a) $comp[$k] += $a;
        foreach ($comp as $k => $v) if ($v < 0) $comp[$k] = 0;  // yalnız ≤ −%100 değişimde olur; doğrulama bunu engeller
        return $comp;
    }

    /** Sürüm satırı → API biçimi */
    public static function present(array $v, array $userNames = []): array
    {
        $comp = []; foreach (self::COMPONENTS as $k) $comp[$k] = Money::toDecimal((int)$v[$k]);
        return [
            'id' => (int)$v['id'], 'valid_from' => $v['valid_from'], 'components' => $comp, 'total' => Money::toDecimal((int)$v['total']),
            'source' => $v['source'], 'is_correction' => (bool)$v['is_correction'], 'reason' => $v['reason'],
            'created_by_name' => $v['created_by'] ? ($userNames[(int)$v['created_by']] ?? null) : null, 'created_at' => $v['created_at'],
        ];
    }

    /** Platform kullanıcı adları (yalnız ad; firma verisi değildir) */
    public static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $out = [];
        foreach (Database::platform()->all("SELECT id, name FROM users WHERE id IN (" . Db::in($ids) . ")", $ids) as $u) $out[(int)$u['id']] = $u['name'];
        return $out;
    }

    /**
     * API'den gelen {components:{...}} ya da {total} → kuruş bileşenler. total tek başına verilirse alış maliyeti kabul edilir.
     * Hem bileşen hem total verilirse toplamın uyuşması zorunludur.
     */
    public static function parseComponents(array $d, string $prefix = ''): array
    {
        $err = []; $out = []; $e2 = []; $e3 = [];
        $compIn = $d['components'] ?? null;
        if ($compIn !== null && !is_array($compIn)) throw HttpError::validation([$prefix . 'components' => 'Geçersiz maliyet bileşenleri.']);
        foreach ((array)$compIn as $k => $v) {
            if (!in_array($k, self::COMPONENTS, true)) { $err[$prefix . "components.$k"] = 'Bilinmeyen maliyet bileşeni.'; continue; }
            $x = Support\Input::money((array)$compIn, (string)$k, $e2);
            if (!empty($e2)) { $err[$prefix . "components.$k"] = reset($e2); $e2 = []; continue; }
            if ($x !== null) $out[$k] = $x;
        }
        $total = Support\Input::money($d, 'total', $e3);
        if (!empty($e3)) $err[$prefix . 'total'] = reset($e3);
        if ($err) throw HttpError::validation($err);
        if (!$out && $total === null) throw HttpError::validation([$prefix . 'components' => 'Maliyet bileşenlerini ya da toplam maliyeti girin.']);
        if (!$out) $out = ['purchase' => $total];
        elseif ($total !== null && $total !== array_sum($out)) throw HttpError::validation([$prefix . 'total' => 'Toplam maliyet bileşenlerin toplamıyla uyuşmuyor.']);
        return $out;
    }
}
