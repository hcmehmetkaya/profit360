<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Buybox\BuyboxService;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\Http\FakeHttpClient;
use Profit360\Modules\Marketplace\Http\ResilientHttpClient;
use Profit360\Modules\Marketplace\MarketplaceMapping;

/** Trendyol Ürün Buybox Kontrol Servisi (resmî doküman yapısı) → durum + fiyat bazında kâr. */
final class BuyboxTest extends ApiTestCase
{
    public function testRefreshStoresStatusAndListComputesProfit(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'buybox@test.test', 'Buybox');
        $this->inTenant($j['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                'rules' => ['commission_bp' => 1800, 'shipping_estimate' => 7500, 'service_fee_estimate' => 1319, 'packaging_per_order' => 0]]);
            $codes = [];
            for ($i = 1; $i <= 12; $i++) {
                $pid = $db->insert('products', ['sku' => "S$i", 'barcode' => "B$i", 'name' => "Ürün $i", 'vat_bp' => 2000, 'current_cost' => 10000, 'created_at' => $now, 'updated_at' => $now]);
                $db->insert('product_listings', ['product_id' => $pid, 'store_id' => $sid, 'barcode' => "B$i", 'sku' => "S$i", 'title' => "Ürün $i", 'list_price' => 40000, 'created_at' => $now, 'updated_at' => $now]);
                $codes[] = "B$i";
            }
            $bodies = [];
            $http = (new FakeHttpClient())->on('POST', '#/integration/product/sellers/1/products/buybox-information#', function (array $req) use (&$bodies) {
                $b = json_decode((string)$req['body'], true)['barcodes']; $bodies[] = $b;
                return ['buyboxInfo' => array_map(fn($c) => match ($c) {
                    'B1' => ['barcode' => 'B1', 'buyboxOrder' => 1, 'buyboxPrice' => 380.0, 'hasMultipleSeller' => true],   // TSF 400 × %95 sepette indirim
                    'B2' => ['barcode' => 'B2', 'buyboxOrder' => 3, 'buyboxPrice' => 250.0, 'hasMultipleSeller' => true, 'secondBuyboxPrice' => 260.5],
                    default => ['barcode' => $c, 'buyboxOrder' => 1, 'buyboxPrice' => 400.0, 'hasMultipleSeller' => false],
                }, $b)];
            });
            $a = new TrendyolAdapter(['seller_id' => '1', 'api_key' => 'k', 'api_secret' => 's'], new ResilientHttpClient($http, 3, 1, fn() => null), MarketplaceMapping::for('trendyol'), 'u');
            $r = BuyboxService::refresh($sid, $a);
            $this->assertSame(12, $r['checked']);
            $this->assertSame([10, 2], array_map('count', $bodies));           // en çok 10 barkod / istek

            $l = BuyboxService::list($sid);
            $this->assertSame(['total' => 12, 'winning' => 1, 'losing' => 1, 'single' => 10, 'competitive' => 2], array_intersect_key($l['summary'], array_flip(['total', 'winning', 'losing', 'single', 'competitive'])));
            $this->assertSame('50.00', $l['summary']['win_rate_pct']);
            $by = array_column($l['data'], null, 'barcode');
            $this->assertSame(['losing', 3, '250.00', '260.50'], [$by['B2']['status'], $by['B2']['order'], $by['B2']['buybox_price'], $by['B2']['second_price']]);
            $this->assertSame('400.00', $by['B2']['list_price']);
            $this->assertNotNull($by['B2']['own']['profit']);
            $this->assertTrue((float)$by['B2']['at_buybox']['profit'] < (float)$by['B2']['own']['profit']);
            $this->assertSame('winning', $by['B1']['status']);
            // kendi fiyatınız müşterinin gördüğü fiyattır: buybox sizdeyse buybox fiyatı (TSF 400 değil 380)
            $this->assertSame(['380.00', 'buybox', '380.00'], [$by['B1']['own_price'], $by['B1']['own_price_basis'], $by['B1']['own']['price']]);
            // buybox başkasında, promosyon oranı yok → TSF (uyarılı)
            $this->assertSame(['400.00', 'list'], [$by['B2']['own_price'], $by['B2']['own_price_basis']]);
            // promosyon Excel'inden oran (müşteri 237,50 / TSF 250 = %95) → 400 × %95 = 380
            $iid = $db->insert('promo_imports', ['store_id' => $sid, 'kind' => 'commission_tariff', 'rows_total' => 1, 'created_at' => $now]);
            $db->insert('promo_tariff_items', ['import_id' => $iid, 'barcode' => 'B2', 'customer_price' => 23750, 'current_tsf' => 25000, 'tariffs' => '[]', 'created_at' => $now]);
            $b2 = array_column(BuyboxService::list($sid)['data'], null, 'barcode')['B2'];
            $this->assertSame(['380.00', 'promo_ratio'], [$b2['own_price'], $b2['own_price_basis']]);

            $q = BuyboxService::quote($sid, 'B2', '249,90');
            $this->assertSame('249.90', $q['price']);
            $this->assertArrayHasKey('profit', $q);
        });
    }
}
