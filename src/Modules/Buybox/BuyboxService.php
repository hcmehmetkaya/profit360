<?php
declare(strict_types=1);

namespace Profit360\Modules\Buybox;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Money;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceRegistry;
use Profit360\Modules\Promotions\PriceProfit;

/** Trendyol buybox durumu (resmî Ürün Buybox Kontrol Servisi) ve fiyat bazında gerçek kâr. */
final class BuyboxService
{
    public const MAX_BARCODES = 5000;

    /** Mağazanın barkodları: ürün listeleri, yoksa son 180 günde satılan ürünler. @return array<string, ?int> barkod → ürün */
    public static function barcodes(Db $db, int $sid): array
    {
        $out = [];
        foreach ($db->all("SELECT barcode, MAX(product_id) pid FROM product_listings WHERE store_id=? AND barcode IS NOT NULL AND barcode<>'' GROUP BY barcode LIMIT " . self::MAX_BARCODES, [$sid]) as $r)
            $out[(string)$r['barcode']] = $r['pid'] ? (int)$r['pid'] : null;
        foreach ($db->all("SELECT l.barcode, MAX(l.product_id) pid FROM order_lines l JOIN orders o ON o.id=l.order_id WHERE o.store_id=? AND o.order_date > NOW() - INTERVAL 180 DAY
            AND l.barcode IS NOT NULL AND l.barcode<>'' GROUP BY l.barcode LIMIT " . self::MAX_BARCODES, [$sid]) as $r)
            $out[(string)$r['barcode']] ??= $r['pid'] ? (int)$r['pid'] : null;
        return array_slice($out, 0, self::MAX_BARCODES, true);
    }

    /** Trendyol'dan çeker ve saklar (iş kuyruğundan). */
    public static function refresh(int $storeId, ?TrendyolAdapter $adapter = null): array
    {
        $db = Database::tenant();
        $st = $db->one("SELECT * FROM stores WHERE id=? AND deleted_at IS NULL", [$storeId]);
        if (!$st || $st['marketplace'] !== 'trendyol') return ['checked' => 0, 'skipped' => 'not_trendyol'];
        if (!$adapter) {
            $a = MarketplaceRegistry::adapter('trendyol', Crypto::decryptJson($st['credentials_enc']), [], 'store:' . Tenant::id() . ':' . $storeId, (bool)$st['is_test_env']);
            if (!$a instanceof TrendyolAdapter) return ['checked' => 0, 'skipped' => 'adapter'];
            $adapter = $a;
        }
        $codes = self::barcodes($db, $storeId);
        $now = date('Y-m-d H:i:s'); $n = 0; $errors = 0;
        foreach (array_chunk(array_keys($codes), 10) as $chunk) {
            try { $rows = $adapter->fetchBuybox($chunk); }
            catch (MarketplaceError $e) {
                $errors++;
                Log::warning('buybox.fetch_failed', ['store' => $storeId, 'error' => $e->getMessage()]);
                if ($e->kind === MarketplaceError::AUTH || $errors >= 3) break;
                continue;
            }
            foreach ($rows as $r) {
                $m = fn($v) => $v === null ? null : Money::parse($v);
                $db->q("INSERT INTO buybox_status (store_id, barcode, product_id, buybox_order, buybox_price, second_price, third_price, has_multiple_seller, checked_at, raw)
                    VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id), buybox_order=VALUES(buybox_order), buybox_price=VALUES(buybox_price),
                    second_price=VALUES(second_price), third_price=VALUES(third_price), has_multiple_seller=VALUES(has_multiple_seller), checked_at=VALUES(checked_at), raw=VALUES(raw)",
                    [$storeId, $r['barcode'], $codes[$r['barcode']] ?? null, $r['order'], $m($r['price']), $m($r['second']), $m($r['third']),
                        $r['multiple'] === null ? null : (int)$r['multiple'], $now, json_encode($r['raw'], JSON_UNESCAPED_UNICODE)]);
                $n++;
            }
        }
        return ['checked' => $n, 'barcodes' => count($codes), 'errors' => $errors];
    }

    public static function enqueue(?int $storeId): array
    {
        $db = Database::tenant();
        $stores = $storeId ? $db->all("SELECT id FROM stores WHERE id=? AND marketplace='trendyol' AND deleted_at IS NULL", [$storeId])
            : $db->all("SELECT id FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL AND status='active'");
        if (!$stores) throw HttpError::validation(['store_id' => 'Buybox için bağlı bir Trendyol mağazası gerekli.']);
        foreach ($stores as $s) Queue::push('buybox.refresh', ['store_id' => (int)$s['id']], Tenant::id(), 'buybox:' . Tenant::id() . ':' . $s['id']);
        return ['queued' => count($stores)];
    }

    public static function status(int $order, ?bool $multiple): string
    {
        return match (true) {
            $multiple === false => 'single', $order === 1 => 'winning', default => 'losing',
        };
    }

    public static function list(mixed $storeId): array
    {
        $db = Database::tenant();
        $sid = $storeId !== null && $storeId !== '' ? (int)$storeId : (int)$db->val("SELECT id FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL ORDER BY id LIMIT 1");
        if (!$sid) return ['store_id' => null, 'data' => [], 'summary' => null];
        $rows = $db->all("SELECT b.*, COALESCE(p.name, pl.title) name, p.sku, p.current_cost, p.vat_bp, pl.list_price
            FROM buybox_status b LEFT JOIN products p ON p.id=b.product_id
            LEFT JOIN product_listings pl ON pl.id=(SELECT MAX(id) FROM product_listings x WHERE x.store_id=b.store_id AND x.barcode=b.barcode)
            WHERE b.store_id=? ORDER BY (b.buybox_order IS NULL), b.has_multiple_seller DESC, b.buybox_order DESC, name", [$sid]);
        $pp = new PriceProfit($db, $sid);
        // müşterinin gördüğü fiyat / TSF oranı (sepette indirim vb.): son yüklenen Trendyol promosyon Excel'lerinden
        $ratio = [];
        if ($db->val("SHOW TABLES LIKE 'promo_imports'"))
            foreach ($db->all("SELECT i.barcode, i.customer_price, i.current_tsf FROM promo_tariff_items i JOIN (SELECT MAX(id) id FROM promo_imports WHERE store_id=? GROUP BY kind) l ON l.id=i.import_id
                WHERE i.customer_price > 0 AND i.current_tsf > 0 ORDER BY i.import_id", [$sid]) as $x) $ratio[(string)$x['barcode']] = [(int)$x['customer_price'], (int)$x['current_tsf']];
        $pp->preloadDesi(array_values(array_filter(array_map(fn($r) => $r['product_id'] ? (int)$r['product_id'] : null, $rows))));
        $sum = ['total' => 0, 'winning' => 0, 'losing' => 0, 'single' => 0, 'competitive' => 0, 'losing_profitable' => 0];
        $out = []; $last = null;
        foreach ($rows as $r) {
            $order = $r['buybox_order'] === null ? null : (int)$r['buybox_order'];
            $multi = $r['has_multiple_seller'] === null ? null : (bool)$r['has_multiple_seller'];
            $status = $order === null ? 'unknown' : self::status($order, $multi);
            $sum['total']++; if ($status !== 'unknown') $sum[$status]++; if ($multi) $sum['competitive']++;
            $last = max($last ?? '', (string)$r['checked_at']);
            $cost = $r['current_cost'] === null ? null : (int)$r['current_cost'];
            $vat = $r['vat_bp'] === null ? 2000 : (int)$r['vat_bp'];
            $pid = $r['product_id'] ? (int)$r['product_id'] : null;
            // Kendi satış fiyatınız MÜŞTERİNİN GÖRDÜĞÜ fiyattır (HİKWO'da doğrulandı: buyboxPrice 379,05 = TSF 399 × %95 sepette indirim).
            // Buybox sizdeyse buybox fiyatı sizin fiyatınızdır; değilse TSF promosyon Excel'indeki oranla indirgenir; o da yoksa TSF (indirimler hariç, uyarılı).
            [$ownPrice, $ownBasis] = match (true) {
                $order === 1 && $r['buybox_price'] !== null => [(int)$r['buybox_price'], 'buybox'],
                $r['list_price'] !== null && isset($ratio[$r['barcode']]) => [intdiv((int)$r['list_price'] * $ratio[$r['barcode']][0], $ratio[$r['barcode']][1]), 'promo_ratio'],
                $r['list_price'] !== null => [(int)$r['list_price'], 'list'],
                default => [null, null],
            };
            $own = $ownPrice !== null ? $pp->evaluate($pid, $r['barcode'], $ownPrice, $cost, $vat) : null;
            $bb = $r['buybox_price'] !== null ? $pp->evaluate($pid, $r['barcode'], (int)$r['buybox_price'], $cost, $vat) : null;
            if ($status === 'losing' && isset($bb['_p']) && $bb['_p'] > 0) $sum['losing_profitable']++;
            unset($own['_p'], $bb['_p']);
            $out[] = ['barcode' => $r['barcode'], 'product_id' => $pid, 'name' => $r['name'], 'sku' => $r['sku'], 'order' => $order, 'multiple_sellers' => $multi, 'status' => $status,
                'list_price' => $r['list_price'] === null ? null : Money::toDecimal((int)$r['list_price']), 'buybox_price' => $r['buybox_price'] === null ? null : Money::toDecimal((int)$r['buybox_price']),
                'second_price' => $r['second_price'] === null ? null : Money::toDecimal((int)$r['second_price']), 'third_price' => $r['third_price'] === null ? null : Money::toDecimal((int)$r['third_price']),
                'own_price' => $ownPrice === null ? null : Money::toDecimal($ownPrice), 'own_price_basis' => $ownBasis, 'own' => $own, 'at_buybox' => $bb, 'cost_missing' => $pid !== null && $cost === null, 'unmatched' => $pid === null, 'checked_at' => $r['checked_at']];
        }
        $sum['win_rate_pct'] = $sum['competitive'] ? Money::bpToDecimal(Money::ratioBp($sum['winning'], $sum['competitive'])) : null;
        return ['store_id' => $sid, 'last_checked_at' => $last, 'target_margin_pct' => Money::bpToDecimal($pp->targetBp()), 'summary' => $sum, 'data' => $out,
            'notes' => ['Veri Trendyol Ürün Buybox Kontrol Servisi\'nden gelir (salt okunur): buybox sırası, buybox fiyatı ve birden fazla satıcı olup olmadığı. 3 saatte bir ve "Verileri güncelle" ile yenilenir.',
                'Buybox fiyatı müşterinin gördüğü fiyattır (sepette indirim gibi promosyonlar düşülmüş). Bu yüzden kendi fiyatınız da müşterinin gördüğü fiyatla karşılaştırılır: buybox sizdeyse buybox fiyatı; değilse TSF, yüklediğiniz Trendyol promosyon Excel\'indeki indirim oranıyla; o da yoksa TSF (indirimler hariç — gerçek kâr daha düşük olabilir).',
                'Kâr, tek adetlik sipariş için hesaplanır (komisyon tarifeniz, gerçek kargo, hizmet bedeli, ambalaj, maliyet).',
                'Kazanma oranı: rakipli ürünlerde buybox\'ın sizde olduğu ürün oranı.']];
    }

    /** Elle girilen fiyatta kâr (Hesapla). */
    public static function quote(mixed $storeId, string $barcode, mixed $price): array
    {
        $db = Database::tenant();
        $p = Money::parse(str_replace(',', '.', (string)$price));
        if ($p === null || $p <= 0) throw HttpError::validation(['price' => 'Geçerli bir fiyat girin.']);
        $r = $db->one("SELECT b.store_id, b.product_id, p.current_cost, p.vat_bp FROM buybox_status b LEFT JOIN products p ON p.id=b.product_id WHERE b.barcode=?" . ($storeId ? ' AND b.store_id=' . (int)$storeId : '') . " LIMIT 1", [$barcode])
            ?? throw HttpError::notFound('Ürün');
        $res = (new PriceProfit($db, (int)$r['store_id']))->evaluate($r['product_id'] ? (int)$r['product_id'] : null, $barcode, $p, $r['current_cost'] === null ? null : (int)$r['current_cost'],
            $r['vat_bp'] === null ? 2000 : (int)$r['vat_bp']);
        unset($res['_p']);
        return $res;
    }
}
