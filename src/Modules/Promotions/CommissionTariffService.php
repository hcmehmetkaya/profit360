<?php
declare(strict_types=1);

namespace Profit360\Modules\Promotions;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Core\Spreadsheet;
use Profit360\Modules\Alerts\AlertSettings;
use Profit360\Modules\Imports\ImportService;
use Profit360\Modules\Pricing\PricingEngine;
use Profit360\Modules\ProfitEngine\CargoEstimator;
use Profit360\Modules\ProfitEngine\ProfitService;
use Profit360\Modules\ProfitEngine\TrendyolCargoTariff;

/**
 * Trendyol "Ürün Komisyon Tarifeleri" Excel'i (Promosyon & Fiyat → Ürün Komisyon Tarifeleri) → her fiyat aralığında GERÇEK birim kâr.
 * Dosya yapısı HİKWO'nun 01.12.2026 tarihli dışa aktarımından doğrulandı (sayfa "KomisyonTarifeleriÜrünleri", 38 sütun).
 * Aralık sınırları ve komisyonlar "komisyona esas fiyat" (müşterinin gördüğü fiyat, KDV dahil) içindir.
 * Yalnız analiz: Trendyol'a hiçbir şey gönderilmez.
 */
final class CommissionTariffService
{
    private const REQUIRED = ['urun ismi', 'barkod', '1.fiyat alt limit', '2.fiyat ust limiti', '2.fiyat alt limit', '3.fiyat ust limiti', '3.fiyat alt limit', '4.fiyat ust limiti',
        'komisyona esas fiyat', 'guncel komisyon', 'guncel tsf'];

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = strtr($s, ['ı' => 'i', 'i̇' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
        return preg_replace('/\s+/', ' ', $s);
    }

    private const MONTHS = ['ocak' => 1, 'subat' => 2, 'mart' => 3, 'nisan' => 4, 'mayis' => 5, 'haziran' => 6, 'temmuz' => 7, 'agustos' => 8, 'eylul' => 9, 'ekim' => 10, 'kasim' => 11, 'aralik' => 12];

    /**
     * "29 Kasım 08.00-3 Aralık 07.59" → [başlangıç, bitiş] (Y-m-d H:i:s). Yıl metinde yok: dosyanın yüklendiği tarihe en yakın yıl seçilir,
     * bitiş başlangıçtan önceyse (Aralık → Ocak) bir sonraki yıl. Tanınmazsa null.
     * @return ?array{0:string,1:string}
     */
    public static function period(string $label, ?string $ref = null): ?array
    {
        $n = self::norm($label);
        if (!preg_match('/(\d{1,2})\s+([a-z]+)\s+(\d{1,2})[.:](\d{2})\s*-\s*(\d{1,2})\s+([a-z]+)\s+(\d{1,2})[.:](\d{2})/', $n, $m)) return null;
        $m1 = self::MONTHS[$m[2]] ?? null; $m2 = self::MONTHS[$m[6]] ?? null;
        if (!$m1 || !$m2) return null;
        $refTs = strtotime($ref ?? date('Y-m-d H:i:s')); $y = (int)date('Y', $refTs);
        $best = null;
        foreach ([$y - 1, $y, $y + 1] as $yy) {   // başlangıcı referansa en yakın yıl
            $st = mktime((int)$m[3], (int)$m[4], 0, $m1, (int)$m[1], $yy);
            if ($best === null || abs($st - $refTs) < abs($best - $refTs)) $best = $st;
        }
        $sy = (int)date('Y', $best);
        $end = mktime((int)$m[7], (int)$m[8], 59, $m2, (int)$m[5], $sy);
        if ($end < $best) $end = mktime((int)$m[7], (int)$m[8], 59, $m2, (int)$m[5], $sy + 1);
        return [date('Y-m-d H:i:s', $best), date('Y-m-d H:i:s', $end)];
    }

    public const KINDS = ['commission_tariff' => 'Ürün Komisyon Tarifesi', 'advantage_label' => 'Avantajlı Ürün Etiketi', 'flash' => 'Flaş Ürünler'];
    private const FLASH_REQUIRED = ['barkod', 'urun adi', 'mevcut fiyat', 'musterinin gordugu fiyat', 'mevcut komisyon', '24 saat fiyat', '24 saat flas baslangic tarihi', '24 saat flas bitis tarihi'];
    private const ADV_REQUIRED = ['urun ismi', 'barkod', '1 yildiz ust fiyat', '1 yildiz alt fiyat', '2 yildiz ust fiyat', '2 yildiz alt fiyat', '3 yildiz ust fiyat',
        'musterinin gordugu fiyat', 'trendyol satis fiyati'];

    /** Dosya türünü başlıklardan tanır ve ayrıştırır (saf). @return array{kind: string, items: array, warnings: string[]} */
    public static function parse(array $rows): array
    {
        if (!$rows) throw HttpError::validation(['file' => 'Dosya boş.']);
        $head = array_map(fn($h) => self::norm((string)$h), $rows[0]);
        if (in_array('1 yildiz ust fiyat', $head, true)) return ['kind' => 'advantage_label'] + self::parseAdvantage($rows, $head);
        if (in_array('24 saat fiyat', $head, true)) return ['kind' => 'flash'] + self::parseFlash($rows, $head);
        return ['kind' => 'commission_tariff'] + self::parseCommission($rows, $head);
    }

    /**
     * Trendyol "Avantajlı Ürün Etiketleri" Excel'i (sayfa "YıldızlıÜrünEtiketleri", 22 sütun; HİKWO 01.12.2026 dışa aktarımıyla doğrulandı).
     * Yıldız aralıkları müşterinin gördüğü fiyat içindir: 1 yıldız (Avantaj) [alt, üst], 2 yıldız (Çok Avantaj) [alt, üst], 3 yıldız (Süper Avantaj) ≤ üst.
     * Dosyada komisyon ve dönem YOKTUR; komisyon aynı ürünün yüklenmiş komisyon tarifesinden bulunur.
     */
    private static function parseAdvantage(array $rows, array $head): array
    {
        $col = []; foreach ($head as $i => $h) if (!isset($col[$h])) $col[$h] = $i;
        $missing = array_values(array_filter(self::ADV_REQUIRED, fn($k) => !isset($col[$k])));
        if ($missing) throw HttpError::validation(['file' => "Avantajlı Ürün Etiketleri Excel'inde beklenen sütunlar yok: " . implode(', ', $missing) . '.']);
        $num = function ($v): ?int {   // "1.026,00" / "185,07" / 185.07
            $v = str_replace(' ', '', trim((string)$v));
            if ($v === '') return null;
            if (str_contains($v, ',')) $v = str_replace(',', '.', str_replace('.', '', $v));
            return Money::parse($v);
        };
        $items = []; $warnings = [];
        foreach (array_slice($rows, 1) as $ri => $r) {
            $g = fn(string $k) => isset($col[$k]) ? trim((string)($r[$col[$k]] ?? '')) : '';
            if ($g('barkod') === '' && $g('urun ismi') === '') continue;
            $tiers = [
                ['n' => 1, 'name' => 'Avantaj', 'min' => $num($g('1 yildiz alt fiyat')), 'max' => $num($g('1 yildiz ust fiyat'))],
                ['n' => 2, 'name' => 'Çok Avantaj', 'min' => $num($g('2 yildiz alt fiyat')), 'max' => $num($g('2 yildiz ust fiyat'))],
                ['n' => 3, 'name' => 'Süper Avantaj', 'min' => null, 'max' => $num($g('3 yildiz ust fiyat'))],
            ];
            if ($tiers[0]['max'] === null || $tiers[2]['max'] === null) { $warnings[] = 'Satır ' . ($ri + 2) . ': yıldız fiyatları eksik, atlandı.'; continue; }
            $items[] = ['barcode' => $g('barkod'), 'seller_sku' => null, 'model_code' => $g('model kodu') ?: null, 'name' => mb_substr($g('urun ismi'), 0, 400),
                'category' => $g('kategori') ?: null, 'brand' => $g('marka') ?: null, 'stock' => $g('stok') === '' ? null : (int)round((float)$g('stok')),
                'current_tsf' => $num($g('trendyol satis fiyati')), 'customer_price' => $num($g('musterinin gordugu fiyat')), 'current_commission_bp' => null,
                'promotions' => $g('guncel uygulanan promosyonlar') ?: null,
                'tariffs' => [['label' => 'Avantajlı Ürün Etiketi', 'days' => null, 'has_commission_tariff' => mb_strtolower($g('komisyon tarifesi')) === 'var', 'tiers' => $tiers]]];
        }
        if (!$items) throw HttpError::validation(['file' => 'Dosyada geçerli ürün satırı bulunamadı.']);
        return ['items' => $items, 'warnings' => $warnings];
    }

    /**
     * Trendyol "Flaş Ürünler" Excel'i (sayfa "TeklifÜrünleri", 22 sütun; HİKWO 01.12.2026 dışa aktarımıyla doğrulandı). Her satır bir flaş teklifi
     * (ürün × gün); aynı ürünün teklifleri tek kalemde toplanır, aynı fiyatlı günler tek seçenekte birleşir. Dosyada flaş komisyonu YOKTUR:
     * komisyon ürünün yüklenmiş komisyon tarifesi aralığından, yoksa dosyadaki "Mevcut Komisyon"dan alınır.
     */
    private static function parseFlash(array $rows, array $head): array
    {
        $col = []; foreach ($head as $i => $h) if (!isset($col[$h])) $col[$h] = $i;
        $missing = array_values(array_filter(self::FLASH_REQUIRED, fn($k) => !isset($col[$k])));
        if ($missing) throw HttpError::validation(['file' => "Flaş Ürünler Excel'inde beklenen sütunlar yok: " . implode(', ', $missing) . '.']);
        $num = function ($v): ?int { $v = str_replace(' ', '', trim((string)$v)); if ($v === '' || $v === '-') return null;
            if (str_contains($v, ',')) $v = str_replace(',', '.', str_replace('.', '', $v)); return Money::parse($v); };
        $dt = function (string $v): ?string { return preg_match('#^(\d{2})/(\d{2})/(\d{4})\s+(\d{2}):(\d{2})#', trim($v), $m) ? "$m[3]-$m[2]-$m[1] $m[4]:$m[5]:00" : null; };
        $by = []; $warnings = [];
        foreach (array_slice($rows, 1) as $ri => $r) {
            $g = fn(string $k) => isset($col[$k]) ? trim((string)($r[$col[$k]] ?? '')) : '';
            $b = $g('barkod'); if ($b === '') continue;
            $offers = [];
            if (($p = $num($g('24 saat fiyat'))) !== null) $offers[] = ['hours' => 24, 'price' => $p, 'from' => $dt($g('24 saat flas baslangic tarihi')), 'to' => $dt($g('24 saat flas bitis tarihi'))];
            if (($p = $num($g('3 saat fiyat'))) !== null) $offers[] = ['hours' => 3, 'price' => $p, 'from' => $dt($g('3 saat flas baslangic tarihi')), 'to' => $dt($g('3 saat flas bitis tarihi'))];
            if (!$offers) { $warnings[] = 'Satır ' . ($ri + 2) . ': flaş fiyatı yok, atlandı.'; continue; }
            $by[$b] ??= ['barcode' => $b, 'seller_sku' => null, 'model_code' => $g('model kodu') ?: null, 'name' => mb_substr($g('urun adi'), 0, 400), 'category' => $g('kategori') ?: null,
                'brand' => $g('marka') ?: null, 'stock' => $g('stok') === '' ? null : (int)round((float)$g('stok')), 'current_tsf' => $num($g('mevcut fiyat')),
                'customer_price' => $num($g('musterinin gordugu fiyat')), 'current_commission_bp' => $num($g('mevcut komisyon')),
                'promotions' => $g('guncel uygulanan promosyonlar') ?: null, 'offers' => []];
            array_push($by[$b]['offers'], ...$offers);
        }
        $items = [];
        foreach ($by as $it) {
            $groups = [];
            foreach ($it['offers'] as $o) $groups[$o['hours'] . '|' . $o['price']][] = $o;
            $tiers = []; $n = 0;
            foreach ($groups as $gs) {
                usort($gs, fn($a, $b) => strcmp((string)$a['from'], (string)$b['from']));
                $tiers[] = ['n' => ++$n, 'name' => $gs[0]['hours'] . ' saat flaş', 'price' => $gs[0]['price'], 'hours' => $gs[0]['hours'],
                    'windows' => array_map(fn($o) => ['from' => $o['from'], 'to' => $o['to']], $gs), 'min' => null, 'max' => null];
            }
            usort($tiers, fn($a, $b) => strcmp((string)$a['windows'][0]['from'], (string)$b['windows'][0]['from']));
            foreach ($tiers as $i => &$t) $t['n'] = $i + 1;
            unset($t, $it['offers']);
            $items[] = $it + ['tariffs' => [['label' => 'Flaş Ürünler', 'days' => null, 'tiers' => $tiers]]];
        }
        if (!$items) throw HttpError::validation(['file' => 'Dosyada geçerli flaş teklifi bulunamadı.']);
        return ['items' => $items, 'warnings' => $warnings];
    }

    private static function parseCommission(array $rows, array $head): array
    {
        $col = [];
        foreach ($head as $i => $h) if (!isset($col[$h])) $col[$h] = $i;
        $missing = array_values(array_filter(self::REQUIRED, fn($k) => !isset($col[$k])));
        if ($missing) throw HttpError::validation(['file' => "Bu dosya Trendyol 'Ürün Komisyon Tarifeleri' Excel'i gibi görünmüyor (eksik sütun: " . implode(', ', $missing) . "). Promosyon & Fiyat → Ürün Komisyon Tarifeleri sayfasından indirilen dosyayı değiştirmeden yükleyin."]);
        // dönem blokları: "Tarih aralığı (N Gün)" sütunu + ardından 4 komisyon sütunu (aynı başlık iki kez geçtiği için konumla okunur)
        $periods = [];
        foreach ($head as $i => $h) if (preg_match('/^tarih araligi \((\d+) gun\)$/', $h, $m)) $periods[] = ['idx' => $i, 'days' => (int)$m[1]];
        $num = fn($v) => ($v === null || trim((string)$v) === '') ? null : Money::parse(str_replace(',', '.', (string)$v));
        $items = []; $warnings = [];
        foreach (array_slice($rows, 1) as $ri => $r) {
            $g = fn(string $k) => isset($col[$k]) ? trim((string)($r[$col[$k]] ?? '')) : '';
            if ($g('barkod') === '' && $g('urun ismi') === '') continue;
            $L1 = $num($g('1.fiyat alt limit')); $U2 = $num($g('2.fiyat ust limiti')); $L2 = $num($g('2.fiyat alt limit'));
            $U3 = $num($g('3.fiyat ust limiti')); $L3 = $num($g('3.fiyat alt limit')); $U4 = $num($g('4.fiyat ust limiti'));
            $bounds = [[$L1, null], [$L2, $U2], [$L3, $U3], [null, $U4]];
            $tariffs = [];
            foreach ($periods as $p) {
                $label = trim((string)($r[$p['idx']] ?? ''));
                $rates = []; for ($k = 1; $k <= 4; $k++) $rates[] = $num($r[$p['idx'] + $k] ?? null);
                if ($label === '' || in_array(null, $rates, true)) continue;
                $tiers = [];
                foreach ($bounds as $k => [$min, $max]) $tiers[] = ['n' => $k + 1, 'min' => $min, 'max' => $max, 'commission_bp' => $rates[$k]];
                $tariffs[] = ['label' => $label, 'days' => $p['days'], 'tiers' => $tiers];
            }
            if (!$tariffs) { $warnings[] = 'Satır ' . ($ri + 2) . ': geçerli tarife dönemi yok, atlandı.'; continue; }
            $items[] = ['barcode' => $g('barkod'), 'seller_sku' => $g('satici stok kodu') ?: null, 'model_code' => $g('model kodu') ?: null,
                'name' => mb_substr($g('urun ismi'), 0, 400), 'category' => $g('kategori') ?: null, 'brand' => $g('marka') ?: null,
                'stock' => $g('stok') === '' ? null : (int)round((float)$g('stok')),
                'current_tsf' => $num($g('guncel tsf')), 'customer_price' => $num($g('komisyona esas fiyat')) ?? $num($g('musterinin gordugu guncel fiyat')),
                'current_commission_bp' => $num($g('guncel komisyon')), 'promotions' => $g('guncel uygulanan promosyonlar') ?: null, 'tariffs' => $tariffs];
        }
        if (!$items) throw HttpError::validation(['file' => 'Dosyada geçerli tarife satırı bulunamadı.']);
        return ['items' => $items, 'warnings' => $warnings];
    }

    public static function import(?array $file, mixed $storeId, ?int $userId): array
    {
        $db = Database::tenant();
        $sid = self::store($db, $storeId);
        if (!$file || !isset($file['tmp_name'])) throw HttpError::validation(['file' => 'Bir dosya seçin.']);
        if ((int)($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw HttpError::validation(['file' => 'Dosya yüklenemedi (en fazla 20 MB).']);
        $tmp = (string)$file['tmp_name'];
        if (!is_uploaded_file($tmp) && PHP_SAPI !== 'cli') throw HttpError::validation(['file' => 'Geçersiz dosya yüklemesi.']);
        $size = (int)@filesize($tmp);
        if ($size <= 0 || $size > ImportService::MAX_BYTES) throw HttpError::validation(['file' => 'Dosya boş ya da 20 MB\'tan büyük.']);
        $name = basename(str_replace('\\', '/', (string)($file['name'] ?? 'dosya.xlsx')));
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') throw HttpError::validation(['file' => 'Trendyol\'dan indirilen Excel (.xlsx) dosyasını yükleyin.']);
        ImportService::sniff($tmp, 'xlsx');
        try { $rows = Spreadsheet::read($tmp, 'xlsx', 20000); } catch (\RuntimeException $e) { throw HttpError::validation(['file' => $e->getMessage()]); }
        $parsed = self::parse($rows);
        $now = date('Y-m-d H:i:s');
        // geçerlilik: tüm dönemlerin en erken başlangıcı ve en geç bitişi
        $from = null; $until = null;
        foreach ($parsed['items'] as $it) foreach ($it['tariffs'] as $t) {
            $ps = [];
            if ($p = self::period($t['label'], $now)) $ps[] = $p;
            foreach ($t['tiers'] as $tier) foreach ($tier['windows'] ?? [] as $w) if ($w['from'] && $w['to']) $ps[] = [$w['from'], $w['to']];
            foreach ($ps as $p) { $from = $from === null || $p[0] < $from ? $p[0] : $from; $until = $until === null || $p[1] > $until ? $p[1] : $until; }
        }
        $res = $db->tx(function (Db $db) use ($parsed, $sid, $name, $userId, $now, $from, $until) {
            $iid = $db->insert('promo_imports', ['store_id' => $sid, 'kind' => $parsed['kind'], 'file_name' => mb_substr($name, 0, 255), 'rows_total' => count($parsed['items']),
                'valid_from' => $from, 'valid_until' => $until, 'created_by' => $userId, 'created_at' => $now]);
            $matched = 0;
            foreach ($parsed['items'] as $it) {
                $pid = self::matchProduct($db, $sid, $it);
                if ($pid) $matched++;
                $db->insert('promo_tariff_items', ['import_id' => $iid, 'product_id' => $pid, 'barcode' => $it['barcode'], 'seller_sku' => $it['seller_sku'], 'model_code' => $it['model_code'],
                    'name' => $it['name'], 'category' => $it['category'], 'brand' => $it['brand'], 'stock' => $it['stock'], 'current_tsf' => $it['current_tsf'],
                    'customer_price' => $it['customer_price'], 'current_commission_bp' => $it['current_commission_bp'], 'promotions' => $it['promotions'],
                    'tariffs' => json_encode($it['tariffs'], JSON_UNESCAPED_UNICODE), 'created_at' => $now]);
            }
            $db->q("UPDATE promo_imports SET rows_matched=? WHERE id=?", [$matched, $iid]);
            return ['import_id' => $iid, 'kind' => $parsed['kind'], 'kind_label' => self::KINDS[$parsed['kind']], 'rows' => count($parsed['items']), 'matched' => $matched, 'valid_until' => $until];
        });
        Audit::log('promotions.' . $parsed['kind'] . '.imported', "store:$sid", $res);
        return $res + ['warnings' => array_slice($parsed['warnings'], 0, 20)];
    }

    private static function store(Db $db, mixed $storeId): int
    {
        if ($storeId !== null && $storeId !== '') {
            $s = $db->one("SELECT id, marketplace FROM stores WHERE id=? AND deleted_at IS NULL", [(int)$storeId]);
            if (!$s) throw HttpError::validation(['store_id' => 'Mağaza bulunamadı.']);
            if ($s['marketplace'] !== 'trendyol') throw HttpError::validation(['store_id' => 'Komisyon tarifesi Trendyol mağazası içindir.']);
            return (int)$s['id'];
        }
        $all = $db->all("SELECT id FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL ORDER BY id");
        if (count($all) === 1) return (int)$all[0]['id'];
        throw HttpError::validation(['store_id' => $all ? 'Hangi Trendyol mağazası için yüklediğinizi seçin.' : 'Önce bir Trendyol mağazası bağlayın.']);
    }

    private static function matchProduct(Db $db, int $sid, array $it): ?int
    {
        if ($it['barcode'] !== '') {
            $id = $db->val("SELECT product_id FROM product_listings WHERE store_id=? AND barcode=? AND product_id IS NOT NULL LIMIT 1", [$sid, $it['barcode']])
                ?? $db->val("SELECT id FROM products WHERE barcode=? LIMIT 1", [$it['barcode']]);
            if ($id) return (int)$id;
        }
        if ($it['seller_sku']) {
            $id = $db->val("SELECT id FROM products WHERE sku=? LIMIT 1", [$it['seller_sku']]);
            if ($id) return (int)$id;
        }
        return null;
    }

    /** Son içe aktarılan tarifenin analizi. */
    public static function analysis(mixed $storeId, ?int $importId = null, string $kind = 'commission_tariff'): array
    {
        if (!isset(self::KINDS[$kind])) throw HttpError::validation(['kind' => 'Geçerli değerler: ' . implode(', ', array_keys(self::KINDS)) . '.']);
        $db = Database::tenant();
        $imp = $importId ? $db->one("SELECT * FROM promo_imports WHERE id=? AND kind=?", [$importId, $kind])
            : $db->one("SELECT * FROM promo_imports WHERE kind=?" . ($storeId ? ' AND store_id=' . (int)$storeId : '') . " ORDER BY id DESC LIMIT 1", [$kind]);
        if (!$imp) return ['import' => null, 'data' => [], 'summary' => null];
        $sid = (int)$imp['store_id'];
        $rules = (new ProfitService($db))->rulesFor($sid);
        $target = (int)AlertSettings::get()['target_margin_bp'];
        $items = $db->all("SELECT i.*, p.current_cost, p.vat_bp, p.sku product_sku FROM promo_tariff_items i LEFT JOIN products p ON p.id=i.product_id WHERE i.import_id=? ORDER BY i.id", [$imp['id']]);
        $provider = $db->val("SELECT cargo_provider FROM orders WHERE store_id=? AND cargo_provider IS NOT NULL AND order_date > NOW() - INTERVAL 90 DAY GROUP BY cargo_provider ORDER BY COUNT(*) DESC LIMIT 1", [$sid]);
        $desi = self::productDesi($db, $sid, array_values(array_filter(array_map(fn($i) => $i['product_id'] ? (int)$i['product_id'] : null, $items))));
        $est = new CargoEstimator($db); $engine = new PricingEngine(); $today = date('Y-m-d');
        // avantajlı etiket: komisyon aynı ürünün son komisyon tarifesinden (aralık), yoksa güncel komisyondan
        $commTiers = []; $commNow = [];
        if ($kind !== 'commission_tariff') {
            $ct = $db->val("SELECT id FROM promo_imports WHERE kind='commission_tariff' AND store_id=? ORDER BY id DESC LIMIT 1", [$sid]);
            if ($ct) foreach ($db->all("SELECT barcode, tariffs, current_commission_bp FROM promo_tariff_items WHERE import_id=?", [$ct]) as $c) {
                $commTiers[$c['barcode']] = (json_decode((string)$c['tariffs'], true) ?: [])[0]['tiers'] ?? [];
                if ($c['current_commission_bp'] !== null) $commNow[$c['barcode']] = (int)$c['current_commission_bp'];
            }
        }
        $out = []; $sum = ['items' => count($items), 'matched' => 0, 'missing_cost' => 0, 'better_option' => 0, 'below_target_now' => 0];
        foreach ($items as $it) {
            $tariffs = json_decode((string)$it['tariffs'], true) ?: [];
            $pid = $it['product_id'] ? (int)$it['product_id'] : null;
            if ($pid) $sum['matched']++;
            $cost = $it['current_cost'] === null ? null : (int)$it['current_cost'];
            if ($pid && $cost === null) $sum['missing_cost']++;
            $vat = $it['vat_bp'] === null ? 2000 : (int)$it['vat_bp'];
            $d = $pid ? ($desi[$pid] ?? null) : null;
            $cur = $it['customer_price'] === null ? null : (int)$it['customer_price'];
            $ratio = $cur && (int)$it['current_tsf'] > 0 ? [$cur, (int)$it['current_tsf']] : null;   // müşteri fiyatı / TSF (mevcut promosyonlar)
            $sets = [];
            foreach ($tariffs as $t) {
                $opts = []; $curTier = null;
                foreach ($t['tiers'] as $tier) if ($cur !== null && ($tier['min'] === null || $cur >= $tier['min']) && ($tier['max'] === null || $cur <= $tier['max'])) $curTier = $tier['n'];
                $specs = [];
                if ($kind === 'flash') {
                    $curTier = 0;
                    if ($cur !== null) $specs[] = ['n' => 0, 'title' => 'Mevcut fiyat', 'subtitle' => 'Flaşa katılmadan', 'min' => null, 'max' => null, 'price' => $cur, 'current' => true];
                    foreach ($t['tiers'] as $tier) $specs[] = ['n' => $tier['n'], 'title' => $tier['name'], 'subtitle' => self::windowsLabel($tier['windows'] ?? []), 'windows' => $tier['windows'] ?? [],
                        'min' => null, 'max' => null, 'price' => $tier['price'], 'current' => false];
                } elseif ($kind === 'advantage_label') {
                    if ($curTier === null && $cur !== null) $specs[] = ['n' => 0, 'title' => 'Etiketsiz (mevcut fiyat)', 'subtitle' => 'Etiket yok', 'min' => null, 'max' => null, 'price' => $cur, 'current' => true];
                    foreach ($t['tiers'] as $tier) $specs[] = ['n' => $tier['n'], 'title' => $tier['name'] . ' ' . str_repeat('★', $tier['n']), 'min' => $tier['min'], 'max' => $tier['max'],
                        'price' => $tier['n'] === $curTier ? $cur : ($tier['max'] ?? $tier['min']), 'current' => $tier['n'] === $curTier];
                } else {
                    foreach ($t['tiers'] as $tier) $specs[] = ['n' => $tier['n'], 'title' => $tier['n'] . '. aralık', 'min' => $tier['min'], 'max' => $tier['max'], 'commission_bp' => (int)$tier['commission_bp'],
                        'price' => match (true) {
                            $tier['n'] === $curTier => $cur,
                            $curTier !== null && $tier['n'] < $curTier => $tier['min'],            // daha yüksek fiyatlı aralık: o aralığa giren en düşük fiyat
                            default => $tier['max'] ?? $tier['min'],                                 // daha düşük fiyatlı aralık: o aralıktaki en yüksek fiyat
                        }, 'current' => $tier['n'] === $curTier];
                }
                foreach ($specs as $sp) {
                    $price = $sp['price'];
                    if ($price === null || $price <= 0) continue;
                    $cbp = $sp['commission_bp'] ?? null; $cBasis = 'tariff';
                    if ($cbp === null) {   // avantajlı etiket
                        foreach ($commTiers[$it['barcode']] ?? [] as $ct) if (($ct['min'] === null || $price >= $ct['min']) && ($ct['max'] === null || $price <= $ct['max'])) { $cbp = (int)$ct['commission_bp']; break; }
                        if ($cbp === null) { $cBasis = 'current'; $cbp = ($it['current_commission_bp'] !== null ? (int)$it['current_commission_bp'] : null) ?? $commNow[$it['barcode']] ?? self::currentCommission($db, $sid, $it['barcode'], $rules); }
                    }
                    $opt = ['n' => $sp['n'], 'title' => $sp['title'], 'subtitle' => $sp['subtitle'] ?? null, 'windows' => $sp['windows'] ?? null, 'min' => self::m($sp['min']), 'max' => self::m($sp['max']), 'commission_pct' => $cbp === null ? null : Money::bpToDecimal($cbp),
                        'commission_basis' => $cbp === null ? 'missing' : $cBasis,
                        'price' => self::m($price), 'tsf_estimate' => $ratio && $kind !== 'flash' ? self::m(intdiv($price * $ratio[1], $ratio[0])) : null, 'is_current' => $sp['current']];
                    $tier = ['commission_bp' => $cbp];
                    if ($cost !== null && $cbp !== null) {
                        $band = TrendyolCargoTariff::baremBand(Money::exVat($price, $vat));
                        $ship = $est->expected($sid, $provider, $today, $band, $d);
                        $shipIncl = $ship['amount'] ?? (int)($rules['shipping_estimate'] ?? 0);
                        $e = $engine->evaluate(['unit_cost' => $cost, 'commission_bp' => (int)$tier['commission_bp'], 'shipping' => $shipIncl,
                            'service_fee' => (int)($rules['service_fee_estimate'] ?? 0), 'packaging' => (int)($rules['packaging_per_order'] ?? 0),
                            'vat_bp' => $vat, 'fee_vat_bp' => (int)($rules['fee_vat_bp'] ?? 2000)], $price);
                        $opt += ['net_sales' => self::m($e['net_sales']), 'commission' => self::m($e['commission']), 'shipping' => self::m($e['shipping']),
                            'shipping_basis' => $ship['basis'] ?? 'rule', 'shipping_note' => $ship['note'] ?? 'Mağaza kuralındaki kargo tahmini',
                            'service_fee' => self::m($e['service_fee']), 'packaging' => self::m($e['packaging']), 'unit_cost' => self::m($e['unit_cost']),
                            'profit' => self::m($e['profit']), 'margin_pct' => Money::bpToDecimal($e['margin_bp']), 'below_target' => $e['margin_bp'] < $target, '_p' => $e['profit']];
                    }
                    $opts[] = $opt;
                }
                $best = null;
                foreach ($opts as $i => $o) if (isset($o['_p']) && ($best === null || $o['_p'] > $opts[$best]['_p'])) $best = $i;
                foreach ($opts as $i => &$o) { $o['best'] = $i === $best; unset($o['_p']); }
                unset($o);
                $sets[] = ['label' => $t['label'], 'days' => $t['days'] ?? null, 'current_tier' => $curTier, 'options' => $opts];
            }
            $first = $sets[0]['options'] ?? [];
            $now = current(array_filter($first, fn($o) => $o['is_current'])) ?: null;
            $bestO = current(array_filter($first, fn($o) => $o['best'])) ?: null;
            if ($now && $bestO && !$now['best']) $sum['better_option']++;
            if ($now && !empty($now['below_target'])) $sum['below_target_now']++;
            $out[] = ['id' => (int)$it['id'], 'product_id' => $pid, 'name' => $it['name'], 'barcode' => $it['barcode'], 'model_code' => $it['model_code'], 'category' => $it['category'],
                'brand' => $it['brand'], 'stock' => $it['stock'] === null ? null : (int)$it['stock'], 'current_tsf' => self::m($it['current_tsf'] === null ? null : (int)$it['current_tsf']),
                'customer_price' => self::m($cur), 'current_commission_pct' => $it['current_commission_bp'] === null ? null : Money::bpToDecimal((int)$it['current_commission_bp']),
                'promotions' => $it['promotions'], 'cost_missing' => $pid !== null && $cost === null, 'unmatched' => $pid === null, 'desi' => $d, 'tariffs' => $sets];
        }
        return [
            'import' => ['id' => (int)$imp['id'], 'store_id' => $sid, 'file_name' => $imp['file_name'], 'created_at' => $imp['created_at'], 'rows' => (int)$imp['rows_total'], 'matched' => (int)$imp['rows_matched'],
                'valid_from' => $imp['valid_from'] ?? null, 'valid_until' => $imp['valid_until'] ?? null,
                'expired' => !empty($imp['valid_until']) && $imp['valid_until'] < date('Y-m-d H:i:s')],
            'kind' => $kind, 'kind_label' => self::KINDS[$kind], 'has_commission_tariff' => $kind !== 'advantage_label' || $commTiers !== [],
            'target_margin_pct' => Money::bpToDecimal($target), 'cargo_provider' => $provider, 'summary' => $sum, 'data' => $out,
            'notes' => [
                'Fiyatlar komisyona esas fiyattır (müşterinin gördüğü, KDV dahil). "Girilecek TSF" mevcut promosyon oranıyla yaklaşık hesaplanır.',
                'Kâr = KDV hariç satış − komisyon − kargo − hizmet bedeli − ambalaj − ürün maliyeti (birim, tek adetlik sipariş). Kargo fiyat aralığına göre (barem) gerçek faturalardan, yoksa tarifeden, yoksa mağaza kuralından.',
                '"Birim kârı en yüksek" seçenek satış adedindeki değişimi hesaba katmaz; düşük fiyat daha çok satış getirebilir.',
                'Bu ekran yalnız analizdir; Trendyol\'daki fiyat ve tarife seçiminiz değişmez.',
                ...($kind === 'flash' ? ['Flaş Excel\'inde komisyon yoktur: flaş fiyatının komisyonu ürünün yüklenmiş Ürün Komisyon Tarifesi aralığından (Trendyol ekranındaki oranla aynı), yoksa dosyadaki mevcut komisyondan alınır.',
                    'Flaş fiyatı müşterinin ödediği fiyat kabul edilir; üzerine sepette indirim gibi ek promosyon uygulanırsa kâr daha düşük olur. Aynı fiyatlı günler tek seçenekte birleştirildi.'] : []),
                ...($kind === 'advantage_label' ? ['Avantajlı etiket Excel\'inde komisyon yoktur: komisyon, aynı ürünün yüklenmiş Ürün Komisyon Tarifesi\'ndeki aralıktan alınır. Tarifesi olmayan üründe güncel komisyonun değişmediği varsayılır ("güncel komisyon" etiketi).',
                    'Etiketin görünürlük etkisi (satış artışı) hesaba katılmaz; yalnız birim kâr karşılaştırılır.'] : []),
            ],
        ];
    }

    private static function windowsLabel(array $ws): string
    {
        $ay = ['', 'Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
        $parts = array_map(fn($w) => $w['from'] ? (int)substr($w['from'], 8, 2) . ' ' . $ay[(int)substr($w['from'], 5, 2)] : '?', $ws);
        return implode(', ', array_slice($parts, 0, 8)) . (count($parts) > 8 ? ' …' : '');
    }

    /**
     * V0.8.2 veri bütünlüğü: promosyon Excel'inde olup ürün kataloğunda bulunmayan ürünleri (Trendyol ürün kataloğu senkronu yok; ürünler
     * yalnız siparişlerden oluşur → hiç satılmamış ürünler eksik) Trendyol'un resmî dışa aktarımındaki bilgilerle oluşturur.
     * Maliyet GİRİLMEZ (eksik maliyet listesine düşer). SKU yalnız satıcı stok kodu varsa ve boştaysa doldurulur. Ürün listesi kaydı (TSF) eklenir.
     * Aynı barkodlu, sonradan oluşmuş ürün varsa yenisi yaratılmaz; tüm yüklemelerdeki eşleşmeyen kalemler bağlanır.
     */
    public static function addUnmatchedProducts(int $importId, ?int $userId): array
    {
        $db = Database::tenant();
        $imp = $db->one("SELECT * FROM promo_imports WHERE id=?", [$importId]) ?? throw HttpError::notFound('Yükleme');
        $sid = (int)$imp['store_id'];
        $items = $db->all("SELECT * FROM promo_tariff_items WHERE import_id=? AND product_id IS NULL AND barcode IS NOT NULL AND barcode<>''", [$importId]);
        $now = date('Y-m-d H:i:s');
        $res = $db->tx(function (Db $db) use ($items, $sid, $now) {
            $created = 0; $linked = 0; $seen = [];
            foreach ($items as $it) {
                $bc = (string)$it['barcode'];
                if (isset($seen[$bc])) continue;
                $pid = self::matchProduct($db, $sid, $it);
                if (!$pid) {
                    $sku = ($it['seller_sku'] ?? '') !== '' && !$db->val("SELECT 1 FROM products WHERE sku=?", [$it['seller_sku']]) ? (string)$it['seller_sku'] : null;
                    $pid = $db->insert('products', ['sku' => $sku, 'barcode' => $bc, 'name' => mb_substr((string)($it['name'] ?: $bc), 0, 400), 'brand' => $it['brand'], 'category' => $it['category'],
                        'vat_bp' => 2000, 'created_at' => $now, 'updated_at' => $now]);
                    $created++;
                }
                if (!$db->val("SELECT 1 FROM product_listings WHERE store_id=? AND barcode=?", [$sid, $bc]))
                    $db->insert('product_listings', ['product_id' => $pid, 'store_id' => $sid, 'barcode' => $bc, 'sku' => $it['seller_sku'] ?: null, 'title' => $it['name'],
                        'list_price' => $it['current_tsf'], 'match_method' => 'barcode', 'created_at' => $now, 'updated_at' => $now]);
                $linked += $db->q("UPDATE promo_tariff_items i JOIN promo_imports m ON m.id=i.import_id SET i.product_id=? WHERE m.store_id=? AND i.barcode=? AND i.product_id IS NULL", [$pid, $sid, $bc])->rowCount();
                $seen[$bc] = true;
            }
            // sonradan oluşmuş kayıtların matched sayaçları
            $db->q("UPDATE promo_imports m SET rows_matched=(SELECT COUNT(*) FROM promo_tariff_items i WHERE i.import_id=m.id AND i.product_id IS NOT NULL) WHERE m.store_id=?", [$sid]);
            return ['created' => $created, 'linked' => $linked];
        });
        Audit::log('promotions.products_added', "promo_import:$importId", $res + ['user_id' => $userId]);
        return $res;
    }

    /** Komisyon tarifesi olmayan ürünün güncel komisyonu: mağaza listesindeki oran, yoksa mağaza kuralı. */
    private static function currentCommission(Db $db, int $sid, string $barcode, array $rules): ?int
    {
        $v = $db->val("SELECT commission_bp FROM product_listings WHERE store_id=? AND barcode=? AND commission_bp IS NOT NULL LIMIT 1", [$sid, $barcode]);
        return $v !== null ? (int)$v : ($rules['commission_bp'] === null ? null : (int)$rules['commission_bp']);
    }

    /** Ürünün tek adetlik siparişlerinde en sık görülen paket desisi. @return array<int,int> */
    public static function productDesi(Db $db, int $sid, array $pids): array
    {
        if (!$pids) return [];
        $rows = $db->all("SELECT pid, desi, COUNT(*) c FROM (SELECT MAX(l.product_id) pid, MAX(o.cargo_desi) desi FROM orders o JOIN order_lines l ON l.order_id=o.id
            WHERE o.store_id=? AND o.cargo_desi IS NOT NULL AND o.order_date > NOW() - INTERVAL 180 DAY
            GROUP BY o.id HAVING COUNT(*)=1 AND SUM(l.qty - l.cancelled_qty)=1) x WHERE pid IN (" . implode(',', array_map('intval', array_unique($pids))) . ")
            GROUP BY pid, desi ORDER BY pid, c DESC", [$sid]);
        $out = [];
        foreach ($rows as $r) if (!isset($out[(int)$r['pid']])) $out[(int)$r['pid']] = (int)$r['desi'];
        return $out;
    }

    private static function m(?int $v): ?string { return $v === null ? null : Money::toDecimal($v); }
}
