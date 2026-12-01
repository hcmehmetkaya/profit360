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
}
