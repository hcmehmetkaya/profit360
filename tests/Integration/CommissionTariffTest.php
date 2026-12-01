<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Spreadsheet;
use Profit360\Modules\Alerts\AlertRules;
use Profit360\Modules\Pricing\PricingEngine;
use Profit360\Modules\Promotions\CommissionTariffService;

/** Trendyol "Ürün Komisyon Tarifeleri" Excel'i (HİKWO dışa aktarımındaki 38 sütunluk yapı, yapay veriyle) → aralık bazında gerçek kâr. */
final class CommissionTariffTest extends ApiTestCase
{
    private const HEAD = ['ÜRÜN İSMİ', 'BARKOD', 'SATICI STOK KODU', 'BEDEN', 'MODEL KODU', 'KATEGORİ', 'MARKA', 'STOK', '1.Fiyat Alt Limit', '2.Fiyat Üst Limiti', '2.Fiyat Alt Limit',
        '3.Fiyat Üst Limiti', '3.Fiyat Alt Limit', '4.Fiyat Üst Limiti', 'Tarih aralığı (3 Gün)', '1.KOMİSYON', '2.KOMİSYON', '3.KOMİSYON', '4.KOMİSYON', 'Tarih aralığı (4 Gün)',
        '1.KOMİSYON', '2.KOMİSYON', '3.KOMİSYON', '4.KOMİSYON', 'KOMİSYONA ESAS FİYAT', 'GÜNCEL KOMİSYON', 'GÜNCEL TSF', 'Müşterinin Gördüğü Güncel Fiyat',
        'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar', 'YENİ TSF (FİYAT GÜNCELLE)', 'Hesaplanan Komisyon (3 Gün)', 'Hesaplanan Komisyon (4 Gün)', 'Tarife Seçimi',
        'FIRST EXTERNAL ID', 'SECOND EXTERNAL ID', 'FULL EXTERNAL ID', 'TARİFE GRUBU'];

    private static function file(array $rows): string
    {
        $cols = []; foreach (self::HEAD as $i => $h) $cols[] = ['key' => "c$i", 'label' => $h];
        $data = array_map(fn($r) => array_combine(array_map(fn($i) => "c$i", array_keys($r)), $r), $rows);
        $path = tempnam(sys_get_temp_dir(), 'tar') . '.xlsx';
        file_put_contents($path, Spreadsheet::xlsx($cols, $data, 'KomisyonTarifeleriÜrünleri'));
        return $path;
    }

    private static function row(string $barcode, string $name): array
    {
        $r = array_fill(0, 38, '');
        [$r[0], $r[1], $r[4], $r[5], $r[6], $r[7]] = [$name, $barcode, 'M1', 'Kokulu Taş & Kalıp', 'Örnek', '100'];
        [$r[8], $r[9], $r[10], $r[11], $r[12], $r[13]] = ['185.08', '185.07', '174.53', '174.52', '165.07', '165.06'];
        [$r[19], $r[20], $r[21], $r[22], $r[23]] = ['29 Kasım 08.00-3 Aralık 07.59', '18.0', '14.5', '12.9', '11.4'];
        [$r[24], $r[25], $r[26], $r[27], $r[29]] = ['260.3', '18.0', '274.0', '260.3', "İndirimler\n1) Sepette %5 İndirim"];
        return $r;
    }

    public function testPeriodLabelParsing(): void
    {
        $this->assertSame(['2026-11-29 08:00:00', '2026-12-03 07:59:59'], CommissionTariffService::period('29 Kasım 08.00-3 Aralık 07.59', '2026-12-01 22:00:00'));
        $this->assertSame(['2026-12-30 08:00:00', '2027-01-02 07:59:59'], CommissionTariffService::period('30 Aralık 08.00-2 Ocak 07.59', '2026-12-29 10:00:00'));
        $this->assertSame(['2025-12-30 08:00:00', '2026-01-02 07:59:59'], CommissionTariffService::period('30 Aralık 08.00-2 Ocak 07.59', '2026-01-01 10:00:00'));
        $this->assertNull(CommissionTariffService::period('Süresiz'));
    }

    public function testImportAndTierProfit(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'tarife@test.test', 'Tarife');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1800, 'shipping_estimate' => 7500, 'service_fee_estimate' => 1319, 'packaging_per_order' => 1500]]);
            $pid = $db->insert('products', ['sku' => 'TM', 'barcode' => 'BAR-1', 'name' => 'Taş Mix', 'vat_bp' => 2000, 'current_cost' => 5000, 'created_at' => $now, 'updated_at' => $now]);

            // yanlış dosya → anlaşılır hata
            $bad = tempnam(sys_get_temp_dir(), 'bad') . '.xlsx';
            file_put_contents($bad, Spreadsheet::xlsx([['key' => 'a', 'label' => 'Sipariş No']], [['a' => '1']]));
            try { CommissionTariffService::import(['tmp_name' => $bad, 'name' => 'x.xlsx', 'error' => 0], $sid, null); $this->fail('hata bekleniyordu'); }
            catch (HttpError $e) { $this->assertStringContainsString('Ürün Komisyon Tarifeleri', json_encode($e->fields ?? $e->getMessage(), JSON_UNESCAPED_UNICODE)); }

            $path = self::file([self::row('BAR-1', 'Taş Mix'), self::row('YOK-2', 'Eşleşmeyen')]);
            $r = CommissionTariffService::import(['tmp_name' => $path, 'name' => 'tarife.xlsx', 'error' => 0], null, null);   // tek Trendyol mağazası → otomatik
            $this->assertSame([2, 1], [$r['rows'], $r['matched']]);
            $this->assertStringEndsWith('-12-03 07:59:59', (string)$r['valid_until']);

            $a = CommissionTariffService::analysis(null);
            $this->assertSame(['items' => 2, 'matched' => 1, 'missing_cost' => 0], array_intersect_key($a['summary'], array_flip(['items', 'matched', 'missing_cost'])));
            $it = $a['data'][0];
            $set = $it['tariffs'][0];
            $this->assertSame([1, 4], [$set['current_tier'], count($set['options'])]);
            $o = array_column($set['options'], null, 'n');
            // fiyat noktaları: mevcut aralıkta mevcut fiyat, alt aralıklarda o aralığın en yüksek fiyatı
            $this->assertSame(['260.30', '185.07', '174.52', '165.06'], [$o[1]['price'], $o[2]['price'], $o[3]['price'], $o[4]['price']]);
            $this->assertSame(['18.00', '11.40'], [$o[1]['commission_pct'], $o[4]['commission_pct']]);
            $this->assertSame('274.00', $o[1]['tsf_estimate']);   // 260,30 / 0,95
            $this->assertTrue($o[1]['is_current']);
            // kâr motorla aynı: 75 TL kargo (geçmiş fatura yok, kargo firması bilinmiyor → mağaza kuralı)
            $e = (new PricingEngine())->evaluate(['unit_cost' => 5000, 'commission_bp' => 1800, 'shipping' => 7500, 'service_fee' => 1319, 'packaging' => 1500], 26030);
            $this->assertSame(number_format($e['profit'] / 100, 2, '.', ''), $o[1]['profit']);
            $this->assertSame('rule', $o[1]['shipping_basis']);
            $this->assertTrue($o[1]['best']);
            $this->assertFalse($o[4]['best']);
            $this->assertTrue($a['data'][1]['unmatched']);
            // V0.8.2: eşleşmeyen ürünü kataloğa ekle (maliyetsiz; mükerrer yok)
            $add = CommissionTariffService::addUnmatchedProducts((int)$a['import']['id'], null);
            $this->assertSame(['created' => 1, 'linked' => 1], $add);
            $np = $db->one("SELECT * FROM products WHERE barcode='YOK-2'");
            $this->assertSame(['Eşleşmeyen', null, null], [$np['name'], $np['current_cost'], $np['sku']]);
            $this->assertSame(27400, (int)$db->val("SELECT list_price FROM product_listings WHERE barcode='YOK-2'"));
            $this->assertSame(['created' => 0, 'linked' => 0], CommissionTariffService::addUnmatchedProducts((int)$a['import']['id'], null));
            $a2 = CommissionTariffService::analysis(null);
            $this->assertSame([false, true], [$a2['data'][1]['unmatched'], $a2['data'][1]['cost_missing']]);
            $this->assertSame(2, $a2['import']['matched']);
            $this->assertArrayNotHasKey('profit', array_column($a['data'][1]['tariffs'][0]['options'], null, 'n')[1]);   // maliyet yoksa kâr uydurulmaz

            // dönem bitti → uyarı; yeni (geçerli) tarife yüklenince çözülür
            $db->q("UPDATE promo_imports SET valid_until='2020-01-01 00:00:00'");
            (new AlertRules())->evaluate();
            $al = $db->one("SELECT * FROM alerts WHERE rule='promo_tariff_expired' AND status='open'");
            $this->assertNotNull($al);
            $this->assertSame('/app/promotions', $al['action_url']);
            $this->assertTrue(CommissionTariffService::analysis(null)['import']['expired']);
            $db->q("UPDATE promo_imports SET valid_until='2099-01-01 00:00:00'");
            (new AlertRules())->evaluate();
            $this->assertNull($db->one("SELECT * FROM alerts WHERE rule='promo_tariff_expired' AND status='open'"));
        });
    }

    private const ADV_HEAD = ['ÜRÜN İSMİ', 'BARKOD', 'BEDEN', 'MODEL KODU', 'KATEGORİ', 'MARKA', 'STOK', 'KOMİSYON TARİFESİ', '1 YILDIZ ÜST FİYAT', '1 YILDIZ ALT FİYAT',
        '2 YILDIZ ÜST FİYAT', '2 YILDIZ ALT FİYAT', '3 YILDIZ ÜST FİYAT', 'MÜŞTERİNİN GÖRDÜĞÜ FİYAT', 'TRENDYOL SATIŞ FİYATI', 'Müşterinin Gördüğü Güncel Fiyat',
        'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar', 'YENİ TSF (FİYAT GÜNCELLE)', 'Tarife Sonuna Kadar Uygula', 'EXTERNAL ID', 'TARİFE GRUBU'];

    public function testAdvantageLabelUsesCommissionTariffTiers(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'avantaj@test.test', 'Avantaj');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1900, 'shipping_estimate' => 7500, 'service_fee_estimate' => 1319, 'packaging_per_order' => 1500]]);
            foreach (['BAR-1', 'BAR-2'] as $b) $db->insert('products', ['sku' => $b, 'barcode' => $b, 'name' => $b, 'vat_bp' => 2000, 'current_cost' => 5000, 'created_at' => $now, 'updated_at' => $now]);
            CommissionTariffService::import(['tmp_name' => self::file([self::row('BAR-1', 'Taş Mix')]), 'name' => 'k.xlsx', 'error' => 0], null, null);   // yalnız BAR-1'in tarifesi var
            $cols = []; foreach (self::ADV_HEAD as $i => $h) $cols[] = ['key' => "c$i", 'label' => $h];
            $row = fn(string $b, string $tar) => ['c0' => $b, 'c1' => $b, 'c3' => 'M', 'c6' => '100', 'c7' => $tar, 'c8' => '185,07', 'c9' => '174,53', 'c10' => '174,52', 'c11' => '165,07',
                'c12' => '165,06', 'c13' => '260,30', 'c14' => '274,00', 'c19' => 'Hayır'];
            $path = tempnam(sys_get_temp_dir(), 'adv') . '.xlsx';
            file_put_contents($path, Spreadsheet::xlsx($cols, [$row('BAR-1', 'Var'), $row('BAR-2', 'Yok')], 'YıldızlıÜrünEtiketleri'));
            $r = CommissionTariffService::import(['tmp_name' => $path, 'name' => 'avantaj.xlsx', 'error' => 0], null, null);
            $this->assertSame(['advantage_label', 2, 2], [$r['kind'], $r['rows'], $r['matched']]);

            $a = CommissionTariffService::analysis(null, null, 'advantage_label');
            $this->assertSame('advantage_label', $a['kind']);
            $o = array_column($a['data'][0]['tariffs'][0]['options'], null, 'n');
            $this->assertSame([0, 1, 2, 3], array_keys($o));                        // etiketsiz (mevcut) + 3 yıldız
            $this->assertTrue($o[0]['is_current']);
            $this->assertSame(['260.30', '185.07', '174.52', '165.06'], [$o[0]['price'], $o[1]['price'], $o[2]['price'], $o[3]['price']]);
            // komisyon: yüklenen tarifenin aralığından (260,30 → %18; 185,07 → 2. aralık %14,5; 165,06 → 4. aralık %11,4)
            $this->assertSame(['18.00', '14.50', '12.90', '11.40'], [$o[0]['commission_pct'], $o[1]['commission_pct'], $o[2]['commission_pct'], $o[3]['commission_pct']]);
            $this->assertSame('tariff', $o[1]['commission_basis']);
            $this->assertNotNull($o[1]['profit']);
            // tarifesi olmayan ürün: güncel komisyon (mağaza kuralı %19) varsayılır ve etiketlenir
            $o2 = array_column($a['data'][1]['tariffs'][0]['options'], null, 'n');
            $this->assertSame(['19.00', 'current'], [$o2[3]['commission_pct'], $o2[3]['commission_basis']]);
            // komisyon tarifesi analizi ayrı kalır
            $this->assertSame('commission_tariff', CommissionTariffService::analysis(null)['kind']);
        });
    }

    public function testFlashOffersGroupedWithTariffCommission(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'flas@test.test', 'Flaş');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1900, 'shipping_estimate' => 7500, 'service_fee_estimate' => 1319, 'packaging_per_order' => 1500]]);
            foreach (['BAR-1', 'BAR-2'] as $b) $db->insert('products', ['sku' => $b, 'barcode' => $b, 'name' => $b, 'vat_bp' => 2000, 'current_cost' => 5000, 'created_at' => $now, 'updated_at' => $now]);
            CommissionTariffService::import(['tmp_name' => self::file([self::row('BAR-1', 'Taş Mix')]), 'name' => 'k.xlsx', 'error' => 0], null, null);
            $head = ['Model Kodu', 'Barkod', 'Ürün Adı', 'Kategori', 'Marka', 'Stok', 'Mevcut Fiyat', 'Müşterinin Gördüğü Fiyat', 'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar',
                'Mevcut Komisyon', 'Güncellenecek Fiyat', '24 Saat Fiyat', '3 Saat Fiyat', 'Senin Belirlediğin Flaş Fiyatı', '24 Saat Flaş Başlangıç Tarihi', '24 Saat Flaş Bitiş Tarihi',
                '3 Saat Flaş Başlangıç Tarihi', '3 Saat Flaş Bitiş Tarihi', 'Ürün Komisyon Tarife Seçeneği', 'Kampanyalı Ürün', 'Ürün Id'];
            $cols = []; foreach ($head as $i => $h) $cols[] = ['key' => "c$i", 'label' => $h];
            $row = fn(string $b, string $price, string $day, string $kom) => ['c0' => 'M', 'c1' => $b, 'c2' => $b, 'c5' => '100', 'c6' => '274.0', 'c7' => '260.30', 'c8' => '-',
                'c10' => $kom, 'c12' => $price, 'c15' => "$day/12/2026 00:00", 'c16' => "$day/12/2026 23:59", 'c19' => 'Var', 'c20' => '-'];
            $path = tempnam(sys_get_temp_dir(), 'fl') . '.xlsx';
            file_put_contents($path, Spreadsheet::xlsx($cols, [$row('BAR-1', '170.00', '03', '18.0'), $row('BAR-1', '170.00', '02', '18.0'), $row('BAR-1', '160.00', '05', '18.0'),
                $row('BAR-2', '150.00', '02', '21.0')], 'TeklifÜrünleri'));
            $r = CommissionTariffService::import(['tmp_name' => $path, 'name' => 'flas.xlsx', 'error' => 0], null, null);
            $this->assertSame(['flash', 2, 2], [$r['kind'], $r['rows'], $r['matched']]);
            $this->assertSame('2026-12-05 23:59:00', $r['valid_until']);

            $a = CommissionTariffService::analysis(null, null, 'flash');
            $o = array_column($a['data'][0]['tariffs'][0]['options'], null, 'n');
            $this->assertSame([0, 1, 2], array_keys($o));                                  // mevcut + 2 farklı flaş fiyatı (aynı fiyatlı 2 gün birleşti)
            $this->assertTrue($o[0]['is_current']);
            $this->assertSame(['170.00', '2 Ara, 3 Ara'], [$o[1]['price'], $o[1]['subtitle']]);
            $this->assertSame(['12.90', 'tariff'], [$o[1]['commission_pct'], $o[1]['commission_basis']]);   // 170 → tarife 3. aralık
            $this->assertSame('11.40', $o[2]['commission_pct']);                            // 160 → 4. aralık
            // tarifesi olmayan ürün: dosyadaki mevcut komisyon
            $o2 = array_column($a['data'][1]['tariffs'][0]['options'], null, 'n');
            $this->assertSame(['21.00', 'current'], [$o2[1]['commission_pct'], $o2[1]['commission_basis']]);
        });
    }
}
