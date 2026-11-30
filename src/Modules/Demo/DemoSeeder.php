<?php
declare(strict_types=1);

namespace Profit360\Modules\Demo;

use Profit360\Core\Db\Db;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\ProfitEngine\ProfitService;

/**
 * Demo firması için gerçekçi ama AÇIKÇA KURGUSAL veri (ürün adları "Örnek", marka "DemoMarka", barkodlar 200… mağaza-içi aralığı,
 * sipariş numaraları "DEMO-" önekli). Belirlenimci: aynı tohum aynı veriyi üretir (tarihler bugüne göredir).
 * Yalnız demo firmasının KENDİ veritabanına yazar (Tenant bağlamı demo firması olmalı).
 *
 * Üretilen: 2 mağaza (trendyol + hepsiburada, kurallar tanımlı, kimlik bilgisi YOK), 40 ürün (10 üretim maliyet bileşenli,
 * 2 maliyetsiz → "eksik veri" uyarısı), ~90 gün × ~8 sipariş (iptal/iade dahil), finans hareketleri (satış, komisyon, kargo,
 * hizmet bedeli, stopaj, ödeme; bazı ödeme farkları ve açıklanamayan kesinti), işletme giderleri, reklam harcamaları.
 * Sonunda ProfitService::recalculateOrders ile tüm siparişler hesaplanır.
 */
final class DemoSeeder
{
    public const SEED = 360360;

    private const CATEGORIES = [
        'Ev & Yaşam' => ['Dekoratif Yastık Kılıfı', 'Bambu Düzenleyici', 'Seramik Vazo', 'Kokulu Mum', 'Duvar Saati', 'Pamuk Havlu Seti', 'Ahşap Çerçeve', 'Kapı Paspası'],
        'Mutfak' => ['Cam Saklama Kabı Seti', 'Döküm Tava', 'Bıçak Seti', 'Kahve Değirmeni', 'Silikon Spatula Seti', 'Çay Demliği', 'Kesme Tahtası', 'Termos'],
        'Kozmetik' => ['Doğal Sabun', 'El Kremi', 'Dudak Balmı', 'Yüz Maskesi', 'Saç Yağı', 'Vücut Losyonu', 'Banyo Tuzu', 'Masaj Yağı'],
        'Aksesuar' => ['Deri Cüzdan', 'Kartlık', 'Anahtarlık', 'Güneş Gözlüğü Kılıfı', 'Kumaş Çanta', 'Saç Tokası Seti', 'Bileklik', 'Telefon Askısı'],
        'Tekstil' => ['Organik Tişört', 'Örme Bere', 'Yün Atkı', 'Çorap Seti', 'Pijama Takımı', 'Mutfak Önlüğü', 'Bandana', 'Eşofman Altı'],
    ];
    private const CITIES = ['İstanbul', 'Ankara', 'İzmir', 'Bursa', 'Antalya', 'Konya', 'Adana', 'Kocaeli', 'Eskişehir', 'Kayseri', 'Samsun', 'Trabzon'];

    private Db $db;
    private string $now;

    public function __construct(Db $db) { $this->db = $db; $this->now = date('Y-m-d H:i:s'); }

    private static function r(int $min, int $max): int { return mt_rand($min, $max); }
    private static function chance(int $pct): bool { return mt_rand(1, 100) <= $pct; }

    /** @return array{stores:int, products:int, orders:int, transactions:int, profit:array} */
    public function seed(int $days = 90): array
    {
        if (!Tenant::current() || (int)Tenant::current()['is_demo'] !== 1) throw new \RuntimeException('Demo verisi yalnız demo firmasına yazılabilir.');
        mt_srand(self::SEED);
        $db = $this->db;
        $res = $db->tx(function () use ($days) {
            Tenant::setSetting('profit_rules', ['packaging_per_order' => 350, 'return_handling_cost' => 500, 'default_resellable' => true, 'commission_base' => 'after_seller_discount',
                'fee_vat_bp' => 2000, 'fees_include_vat' => true]);
            Tenant::setSetting('demo', ['seed' => self::SEED, 'seeded_at' => $this->now, 'days' => $days, 'note' => 'Bu firmadaki tüm veriler kurgusaldır.']);
            $stores = $this->stores();
            $products = $this->products($stores);
            [$orders, $txCount] = $this->orders($stores, $products, $days);
            $this->expenses($days);
            $this->ads($stores, $days);
            return ['stores' => count($stores), 'products' => count($products), 'orders' => count($orders), 'transactions' => $txCount, 'order_ids' => $orders];
        });
        $profit = (new ProfitService($db))->recalculateOrders($res['order_ids'], 'demo_seed');
        unset($res['order_ids']);
        return $res + ['profit' => ['calculated' => $profit['calculated']]];
    }

    private function stores(): array
    {
        $out = [];
        foreach ([
            ['trendyol', 'Örnek Mağaza · Trendyol (DEMO)', ['commission_bp' => 1900, 'shipping_estimate' => 4790, 'service_fee_estimate' => 1099, 'return_shipping_estimate' => 4790]],
            ['hepsiburada', 'Örnek Mağaza · Hepsiburada (DEMO)', ['commission_bp' => 1700, 'shipping_estimate' => 5290, 'service_fee_estimate' => 0, 'return_shipping_estimate' => 5290]],
        ] as [$mp, $name, $rules]) {
            $out[$mp] = $this->db->insert('stores', ['marketplace' => $mp, 'name' => $name, 'external_seller_id' => 'DEMO-' . strtoupper(substr($mp, 0, 2)), 'credentials_enc' => null,
                'credentials_hint' => null, 'rules' => $rules, 'status' => 'active', 'is_test_env' => 0, 'sync_from' => date('Y-m-d', strtotime('-90 days')),
                'last_sync_at' => $this->now, 'last_success_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now]);
        }
        return $out;
    }

    private function products(array $stores): array
    {
        $out = []; $i = 0;
        $start = '2000-01-01 00:00:00';
        $changeAt = date('Y-m-d 00:00:00', strtotime('-45 days'));
        foreach (self::CATEGORIES as $cat => $names) {
            foreach ($names as $n) {
                $i++;
                $manufactured = in_array($cat, ['Kozmetik', 'Tekstil'], true) && $i % 2 === 0 && count(array_filter($out, fn($p) => $p['manufactured'])) < 10;
                $sku = sprintf('DEMO-%03d', $i);
                $barcode = sprintf('2000000%06d', $i);
                $vat = $cat === 'Tekstil' ? 1000 : 2000;
                $cost = self::r(25, 400) * 100 + self::r(0, 99);                 // KDV hariç birim maliyet (kuruş)
                $price = intdiv($cost * self::r(190, 320), 100);                   // KDV dahil satış fiyatı
                $price = max(4990, intdiv($price, 100) * 100 + 90);                // ...,90 fiyatlama
                $noCost = $i >= 39;                                                // son 2 ürün: maliyet girilmemiş (uyarı göstermek için)
                $pid = $this->db->insert('products', ['sku' => $sku, 'barcode' => $barcode, 'name' => 'Örnek ' . $n, 'brand' => 'DemoMarka', 'category' => $cat, 'vat_bp' => $vat,
                    'desi' => self::r(1, 6) * 100, 'is_manufactured' => $manufactured ? 1 : 0, 'active' => 1, 'current_cost' => $noCost ? null : $cost, 'created_at' => $this->now, 'updated_at' => $this->now]);
                if (!$noCost) {
                    $this->costVersion($pid, $start, $cost, $manufactured, 'İlk maliyet (demo)');
                    if ($i % 7 === 0) {                                             // bazı ürünlerde 45 gün önce maliyet artışı (tarihsel maliyet gösterimi)
                        $cost = Money::pct($cost, 11200);
                        $this->costVersion($pid, $changeAt, $cost, $manufactured, 'Tedarikçi zammı (demo)');
                        $this->db->q("UPDATE products SET current_cost=? WHERE id=?", [$cost, $pid]);
                    }
                }
                foreach ($stores as $mp => $sid) {
                    $comm = $mp === 'trendyol' ? ['Ev & Yaşam' => 2000, 'Mutfak' => 1850, 'Kozmetik' => 2150, 'Aksesuar' => 2200, 'Tekstil' => 2100][$cat] : ['Ev & Yaşam' => 1750, 'Mutfak' => 1600, 'Kozmetik' => 1900, 'Aksesuar' => 2000, 'Tekstil' => 1850][$cat];
                    $this->db->insert('product_listings', ['product_id' => $pid, 'store_id' => $sid, 'external_id' => strtoupper(substr($mp, 0, 2)) . '-' . $sku, 'sku' => $sku, 'barcode' => $barcode,
                        'title' => 'Örnek ' . $n, 'list_price' => $mp === 'hepsiburada' ? $price + 500 : $price, 'commission_bp' => $comm, 'match_method' => 'sku', 'created_at' => $this->now, 'updated_at' => $this->now]);
                }
                $out[] = ['id' => $pid, 'sku' => $sku, 'barcode' => $barcode, 'name' => 'Örnek ' . $n, 'price' => $price, 'vat' => $vat, 'manufactured' => $manufactured, 'cat' => $cat];
            }
        }
        return $out;
    }

    private function costVersion(int $pid, string $from, int $total, bool $manufactured, string $reason): void
    {
        $c = ['purchase' => 0, 'raw_material' => 0, 'labor' => 0, 'energy' => 0, 'packaging' => 0, 'waste' => 0, 'freight' => 0, 'customs' => 0, 'overhead' => 0];
        if ($manufactured) {
            $parts = Money::allocate($total, ['raw_material' => 55, 'labor' => 20, 'energy' => 6, 'packaging' => 7, 'waste' => 4, 'overhead' => 8]);
        } else {
            $parts = Money::allocate($total, ['purchase' => 88, 'packaging' => 5, 'freight' => 7]);
        }
        $this->db->insert('cost_versions', array_merge($c, $parts, ['product_id' => $pid, 'valid_from' => $from, 'total' => $total, 'source' => 'manual', 'reason' => $reason, 'created_at' => $this->now]));
    }

    /** @return array{0:int[],1:int} */
    private function orders(array $stores, array $products, int $days): array
    {
        $ids = []; $tx = 0; $seq = 0; $payouts = [];
        $today = strtotime(date('Y-m-d'));
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = $today - $d * 86400;
            $n = self::r(6, 10) + (in_array((int)date('N', $day), [6, 7], true) ? 2 : 0);
            for ($k = 0; $k < $n; $k++) {
                $seq++;
                $mp = self::chance(62) ? 'trendyol' : 'hepsiburada';
                $sid = $stores[$mp];
                $date = date('Y-m-d H:i:s', $day + self::r(8 * 3600, 23 * 3600));
                $age = $d;
                $status = $age <= 1 ? 'CREATED' : ($age <= 4 ? 'SHIPPED' : 'DELIVERED');
                $cancel = self::chance(4); $return = !$cancel && $age > 6 && self::chance(8);
                if ($cancel) $status = 'CANCELLED'; elseif ($return) $status = 'RETURNED';
                $number = ($mp === 'trendyol' ? 'DEMO-TY-' : 'DEMO-HB-') . (100000 + $seq);
                $oid = $this->db->insert('orders', ['store_id' => $sid, 'marketplace' => $mp, 'external_key' => 'PKG-' . $number, 'order_number' => $number, 'order_date' => $date,
                    'status' => $status, 'raw_status' => $status, 'currency' => 'TRY', 'package_count' => 1, 'customer_city' => self::CITIES[self::r(0, count(self::CITIES) - 1)],
                    'cargo_provider' => $mp === 'trendyol' ? 'Örnek Kargo' : 'Demo Lojistik', 'delivered_at' => $status === 'DELIVERED' ? date('Y-m-d H:i:s', strtotime($date . ' +3 days')) : null,
                    'is_demo' => 1, 'source' => 'demo', 'created_at' => $this->now, 'updated_at' => $this->now]);
                $ids[] = $oid;
                $lineCount = self::chance(75) ? 1 : (self::chance(80) ? 2 : 3);
                $lines = []; $usedP = [];
                for ($l = 0; $l < $lineCount; $l++) {
                    do { $p = $products[self::r(0, count($products) - 1)]; } while (isset($usedP[$p['id']]));
                    $usedP[$p['id']] = true;
                    $qty = self::chance(85) ? 1 : 2;
                    $unit = $mp === 'hepsiburada' ? $p['price'] + 500 : $p['price'];
                    $sd = self::chance(12) ? Money::pct($unit * $qty, self::r(5, 15) * 100) : 0;
                    $md = self::chance(8) ? Money::pct($unit * $qty, 500) : 0;
                    $retQty = $return ? $qty : 0;
                    $resellable = $return ? (self::chance(80) ? 1 : 0) : null;
                    $lid = $this->db->insert('order_lines', ['order_id' => $oid, 'external_line_id' => $number . '-' . ($l + 1), 'product_id' => $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'],
                        'name' => $p['name'], 'qty' => $qty, 'unit_price' => $unit, 'seller_discount' => $sd, 'marketplace_discount' => $md, 'vat_bp' => $p['vat'],
                        'commission_bp' => null, 'cancelled_qty' => $cancel ? $qty : 0, 'returned_qty' => $retQty, 'return_resellable' => $resellable,
                        'raw_status' => $status, 'created_at' => $this->now, 'updated_at' => $this->now]);
                    $comm = (int)$this->db->val("SELECT commission_bp FROM product_listings WHERE store_id=? AND product_id=?", [$sid, $p['id']]);
                    $lines[] = ['id' => $lid, 'barcode' => $p['barcode'], 'seller' => $unit * $qty - $sd, 'vat' => $p['vat'], 'comm_bp' => $comm];
                }
                // finans hareketleri: teslimden ~1 hafta sonra pazaryeri hesaplar; vade sipariş + 21 gün
                if ($cancel || $age < 8) continue;
                $due = date('Y-m-d', strtotime($date . ' +21 days'));
                $paid = $due <= date('Y-m-d');
                $k2 = 0; $settle = 0;
                $add = function (string $type, int $amount, ?string $barcode = null, string $desc = '', bool $review = false) use (&$k2, &$settle, &$tx, $sid, $number, $oid, $date, $due, $paid, $mp) {
                    $k2++; $tx++;
                    if ($type !== 'PAYMENT') $settle += $amount;
                    $this->db->insert('fin_transactions', ['store_id' => $sid, 'source' => 'demo', 'external_id' => $number . '-' . $k2, 'type' => $type, 'raw_type' => $type, 'amount' => $amount,
                        'vat_included' => 1, 'vat_bp' => 2000, 'order_number' => $number, 'order_id' => $oid, 'barcode' => $barcode, 'description' => $desc ?: null,
                        'tx_date' => date('Y-m-d H:i:s', strtotime($date . ' +7 days')), 'due_date' => $due, 'payment_date' => $paid ? $due : null,
                        'payment_ref' => $paid ? 'DEMO-PAY-' . strtoupper(substr($mp, 0, 2)) . '-' . date('oW', strtotime($due)) : null, 'is_paid' => $paid ? 1 : 0,
                        'needs_review' => $review ? 1 : 0, 'created_at' => $this->now, 'updated_at' => $this->now]);
                };
                foreach ($lines as $ln) {
                    $add('SALE', $ln['seller'], $ln['barcode']);
                    $commAmt = Money::pct($ln['seller'], $ln['comm_bp']);
                    if (self::chance(5)) $commAmt += Money::pct($commAmt, self::r(3, 12) * 100);       // pazaryeri farklı oran uygulamış
                    $add('COMMISSION', -$commAmt, $ln['barcode']);
                    $add('WITHHOLDING', -Money::pct(Money::exVat($ln['seller'], $ln['vat']), 100));    // %1 e-ticaret stopajı (KDV hariç tutar üzerinden)
                    if ($return) { $add('RETURN', -$ln['seller'], $ln['barcode']); $add('COMMISSION', $commAmt, $ln['barcode'], 'İade komisyon iadesi'); }
                }
                $ship = ($mp === 'trendyol' ? 4790 : 5290) + self::r(-600, 900);
                $add('SHIPPING', -$ship);
                if ($mp === 'trendyol') $add('SERVICE_FEE', -1099);
                if ($return) $add('RETURN_SHIPPING', -(($mp === 'trendyol' ? 4790 : 5290) + self::r(-300, 300)));
                if (self::chance(2)) $add('OTHER_DEDUCTION', -self::r(500, 3500), null, 'Açıklanamayan kesinti — inceleme gerekli', true);
                if ($paid) {
                    $pay = $settle - (self::chance(4) ? self::r(300, 2500) : 0);                         // bazı ödemelerde fark
                    $add('PAYMENT', $pay);
                    $ref = 'DEMO-PAY-' . strtoupper(substr($mp, 0, 2)) . '-' . date('oW', strtotime($due));
                    $payouts[$sid . '|' . $ref] ??= ['store_id' => $sid, 'ref' => $ref, 'date' => $due, 'amount' => 0, 'expected' => 0];
                    $payouts[$sid . '|' . $ref]['amount'] += $pay; $payouts[$sid . '|' . $ref]['expected'] += $settle;
                    if ($due > $payouts[$sid . '|' . $ref]['date']) $payouts[$sid . '|' . $ref]['date'] = $due;
                }
            }
        }
        foreach ($payouts as $p) {
            $diff = $p['amount'] - $p['expected'];
            $this->db->insert('payouts', ['store_id' => $p['store_id'], 'payment_ref' => $p['ref'], 'payment_date' => $p['date'], 'amount' => $p['amount'], 'expected_amount' => $p['expected'],
                'status' => abs($diff) <= 100 ? 'matched' : 'difference', 'difference' => $diff, 'note' => abs($diff) > 100 ? 'Demo: beklenen ile ödenen arasında fark' : null,
                'created_at' => $this->now, 'updated_at' => $this->now]);
        }
        return [$ids, $tx];
    }

    private function expenses(int $days): void
    {
        $cat = [];
        foreach ($this->db->all("SELECT id, name FROM expense_categories") as $c) $cat[$c['name']] = (int)$c['id'];
        $months = (int)ceil($days / 30);
        for ($m = $months - 1; $m >= 0; $m--) {
            $date = date('Y-m-01', strtotime("-$m months", strtotime(date('Y-m-15'))));
            foreach ([['Kira', 'Depo kirası (demo)', 1500000, 2000], ['Personel', 'Paketleme personeli (demo)', 4200000, 0], ['Muhasebe / mali müşavir', 'Mali müşavir ücreti (demo)', 350000, 2000],
                ['Yazılım ve abonelikler', 'Yazılım abonelikleri (demo)', 120000, 2000], ['Elektrik, su, internet', 'Faturalar (demo)', 180000 + self::r(0, 60000), 2000],
                ['Banka ve POS masrafları', 'Banka masrafları (demo)', 25000 + self::r(0, 10000), 0]] as [$c, $desc, $amt, $vat]) {
                if (!isset($cat[$c])) continue;
                $this->db->insert('expenses', ['category_id' => $cat[$c], 'description' => $desc, 'expense_date' => $date, 'amount' => $amt, 'vat_bp' => $vat, 'store_id' => null,
                    'recurring' => null, 'created_at' => $this->now, 'updated_at' => $this->now]);
            }
        }
    }

    private function ads(array $stores, int $days): void
    {
        $today = strtotime(date('Y-m-d'));
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = date('Y-m-d', $today - $d * 86400);
            if (self::chance(70)) $this->db->insert('ad_spends', ['store_id' => $stores['trendyol'], 'spend_date' => $day, 'amount' => self::r(50, 250) * 100, 'channel' => 'marketplace', 'source' => 'manual',
                'note' => 'Sponsorlu ürün (demo)', 'created_at' => $this->now]);
            if (self::chance(40)) $this->db->insert('ad_spends', ['store_id' => $stores['hepsiburada'], 'spend_date' => $day, 'amount' => self::r(40, 180) * 100, 'channel' => 'marketplace', 'source' => 'manual',
                'note' => 'Reklam kampanyası (demo)', 'created_at' => $this->now]);
            if ($d % 15 === 0) $this->db->insert('ad_spends', ['store_id' => null, 'spend_date' => $day, 'amount' => self::r(500, 1500) * 100, 'channel' => 'meta', 'source' => 'manual',
                'note' => 'Sosyal medya reklamı (demo, mağazaya bağlı değil)', 'created_at' => $this->now]);
        }
    }
}
