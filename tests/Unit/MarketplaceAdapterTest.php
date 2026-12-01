<?php
declare(strict_types=1);

namespace Profit360\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Profit360\Core\Config;
use Profit360\Modules\Marketplace\Adapters\HepsiburadaAdapter;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\Dto\Window;
use Profit360\Modules\Marketplace\Http\FakeHttpClient;
use Profit360\Modules\Marketplace\Http\HttpResponse;
use Profit360\Modules\Marketplace\Http\ResilientHttpClient;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceMapping;
use Profit360\Modules\ProfitEngine\TxType;

/** Pazaryeri adaptörleri: fikstür JSON (KOBIFIX360 alan adlarıyla) → normalize DTO. Gerçek ağ yok. */
final class MarketplaceAdapterTest extends TestCase
{
    private const TY_CRED = ['seller_id' => '123456', 'api_key' => 'TYKEY-abcdef', 'api_secret' => 'TYSECRET-zyx987'];
    private const HB_CRED = ['merchant_id' => 'm-42', 'service_key' => 'HBKEY-s3cr3t', 'integrator_user' => 'kobifix_dev'];

    public static function setUpBeforeClass(): void { if (!Config::isLoaded()) Config::load(['env' => 'testing']); }

    public static function fixture(string $name): array { return json_decode((string)file_get_contents(__DIR__ . '/../Fixtures/marketplace/' . $name), true); }

    private function ty(FakeHttpClient $http): TrendyolAdapter
    {
        return new TrendyolAdapter(self::TY_CRED, new ResilientHttpClient($http, 3, 1, fn() => null), MarketplaceMapping::DEFAULTS['trendyol'], 'u');
    }

    private function hb(FakeHttpClient $http): HepsiburadaAdapter
    {
        return new HepsiburadaAdapter(self::HB_CRED, new ResilientHttpClient($http, 3, 1, fn() => null), MarketplaceMapping::DEFAULTS['hepsiburada'], 'u');
    }

    public function testTrendyolOrdersMapping(): void
    {
        $http = (new FakeHttpClient())->on('GET', '#/integration/order/sellers/123456/v2/orders$#', self::fixture('trendyol_orders.json'));
        $r = $this->ty($http)->fetchOrders(new Window('2026-11-15', '2026-11-28'), null);
        $this->assertNull($r->nextCursor);
        $this->assertSame(1, $r->apiCalls);
        $this->assertCount(2, $r->orders);
        $req = $http->requests[0];
        $this->assertSame('Basic ' . base64_encode('TYKEY-abcdef:TYSECRET-zyx987'), $req['headers']['Authorization']);
        $this->assertSame('123456 - SelfIntegration', $req['headers']['User-Agent']);
        $this->assertSame(TrendyolAdapter::ms('2026-11-15 00:00:00'), $req['query']['startDate']);
        $this->assertSame('PackageLastModifiedDate', $req['query']['orderByField']);

        $o = $r->orders[0];
        $this->assertSame('3001001', $o->externalKey);
        $this->assertSame('10512345678', $o->orderNumber);
        $this->assertSame('2026-11-20 14:30:00', $o->orderDate);
        $this->assertSame('DELIVERED', $o->status);
        $this->assertSame('2026-11-23 09:10:00', $o->deliveredAt);
        $this->assertSame('İstanbul', $o->customerCity);
        [$l1, $l2] = $o->lines;
        $this->assertSame('9001', $l1->externalLineId);
        $this->assertSame('KUPA-001', $l1->sku);
        $this->assertSame(2, $l1->qty);
        $this->assertSame(14990, $l1->unitPrice);            // birim fiyat alanı (KDV dahil)
        $this->assertSame(3000, $l1->sellerDiscount);        // lineSellerDiscount 15,00 × 2 adet (birim başına — HİKWO ile doğrulandı)
        $this->assertSame(1000, $l1->marketplaceDiscount);   // lineTyDiscount 5,00 × 2 adet
        $this->assertNull($l2->sku, 'Trendyol alan adını değer olarak gönderdiğinde ("merchantSku") yok sayılır');
        $this->assertSame(9900, $l2->unitPrice);
        // KVKK: ham yükte kişisel veri yok, il kalır
        $raw = json_encode($o->raw, JSON_UNESCAPED_UNICODE);
        foreach (['Ayşe', 'Yılmaz', '05321234567', 'Moda Cad', 'trendyolmail', '11111111111', '1234567890'] as $pii) $this->assertStringNotContainsString($pii, $raw);
        $this->assertStringContainsString('Kadıköy', $raw);
        $this->assertSame(3001001, $o->raw['shipmentPackageId'], 'ham yükün geri kalanı değişmez');

        $c = $r->orders[1];
        $this->assertSame('3001002', $c->externalKey, 'V1 "id" alanı yedek olarak okunur');
        $this->assertSame('CANCELLED', $c->status);
        $this->assertSame(1, $c->lines[0]->cancelledQty);
        $this->assertSame(1000, $c->lines[0]->sellerDiscount, 'yalnız toplam "discount" varsa varsayılan: satıcı indirimi (doğrulanmalı)');
    }

    public function testTrendyolFallsBackToV1On404AndRetries429(): void
    {
        $http = (new FakeHttpClient())
            ->on('GET', '#/v2/orders$#', new HttpResponse(404, '{"message":"Not Found"}'))
            ->on('GET', '#/sellers/123456/orders$#', new HttpResponse(429, '{}', ['retry-after' => '0']), 1)
            ->on('GET', '#/sellers/123456/orders$#', ['content' => [], 'totalPages' => 0]);
        $r = $this->ty($http)->fetchOrders(new Window('2026-11-15', '2026-11-28'), null);
        $this->assertSame(['orders_v' => 'v1'], $r->state);
        $this->assertCount(3, $http->requests);
    }

    public function testTrendyolAuthErrorDoesNotLeakSecret(): void
    {
        $http = (new FakeHttpClient())->on('GET', '#orders#', new HttpResponse(401, '{"message":"unauthorized"}'));
        $a = $this->ty($http);
        $t = $a->testConnection();
        $this->assertFalse($t['ok']);
        $this->assertStringContainsString('yetkilendirme', $t['message']);
        try { $a->fetchOrders(new Window('2026-11-01', '2026-11-02'), null); $this->fail('auth hatası bekleniyordu'); }
        catch (MarketplaceError $e) {
            $this->assertTrue($e->isAuth());
            $this->assertStringNotContainsString('TYSECRET', $e->getMessage());
        }
    }

    public function testTrendyolFinanceClassification(): void
    {
        $fx = self::fixture('trendyol_finance.json');
        $a = $this->ty(new FakeHttpClient());
        $all = [];
        foreach ($fx['settlements'] as $x) foreach ($a->mapFinance($x, 'trendyol.settlement') as $t) $all[$t->externalId . '/' . $t->type] = $t;
        foreach ($fx['otherfinancials'] as $x) foreach ($a->mapFinance($x, 'trendyol.otherfinancial') as $t) $all[$t->externalId . '/' . $t->type] = $t;

        $sale = $all['700001/SALE'];
        $this->assertSame(27980, $sale->amount);                         // credit − debt
        $this->assertTrue($sale->isPaid);
        $this->assertSame('555001', $sale->paymentRef);
        $this->assertSame('2026-11-28', $sale->dueDate);
        $comm = $all['700001/COMMISSION'];
        $this->assertSame(-5036, $comm->amount, 'Sale satırındaki commissionAmount ayrı COMMISSION hareketi olur');
        $this->assertFalse($comm->needsReview, 'credit − komisyon = sellerRevenue tutarlı');
        $this->assertSame(-1782, $all['700002/COMMISSION']->amount);
        $this->assertSame([TxType::SHIPPING, -5490, false], [$all['800001/SHIPPING']->type, $all['800001/SHIPPING']->amount, $all['800001/SHIPPING']->needsReview]);
        $this->assertSame(-1019, $all['800002/SERVICE_FEE']->amount);
        $this->assertTrue($all['800003/OTHER_DEDUCTION']->needsReview, 'tanınmayan kesinti incelemeye düşer');
        $this->assertSame(-750, $all['800003/OTHER_DEDUCTION']->amount);
        $this->assertSame(-379, $all['800004/WITHHOLDING']->amount);
        $pay = $all['800005/PAYMENT'];
        $this->assertSame(100000, $pay->amount, 'ödeme emri satıcı açısından + nakit girişi');
        $this->assertSame('555001', $pay->paymentRef);
        $this->assertSame('2026-11-28', $pay->paymentDate);
        $this->assertSame([TxType::OTHER_CREDIT, 1200, true], [$all['800006/OTHER_CREDIT']->type, $all['800006/OTHER_CREDIT']->amount, $all['800006/OTHER_CREDIT']->needsReview]);
    }

    public function testTrendyolFinancePagingWalksAllTypes(): void
    {
        $http = (new FakeHttpClient())->on('GET', '#/finance/che/sellers/123456/(settlements|otherfinancials)$#', fn(array $q) => ['content' => [], 'totalPages' => 0]);
        $a = $this->ty($http); $c = null; $n = 0;
        do { $r = $a->fetchFinance(new Window('2026-11-01', '2026-11-15'), $c); $c = $r->nextCursor; $n++; } while ($c !== null && $n < 100);
        $this->assertSame(count(TrendyolAdapter::SETTLE_TYPES) + count(TrendyolAdapter::OTHER_TYPES), $n);
        $this->assertSame(500, $http->requests[0]['query']['size']);
    }

    public function testHepsiburadaMapping(): void
    {
        $fx = self::fixture('hepsiburada.json');
        $a = $this->hb(new FakeHttpClient());
        $open = $a->groupOpen($fx['open']['items']);
        $this->assertCount(1, $open, 'paketli kalem açık listeden alınmaz');
        $o = $open[0];
        $this->assertSame('OHB-5001', $o->externalKey);
        $this->assertTrue($o->provisional);
        $this->assertSame('CREATED', $o->status);
        $this->assertSame('Ankara', $o->customerCity);
        $this->assertCount(2, $o->lines);
        $l = $o->lines[0];
        $this->assertSame([25000, 2500, 0, 1200], [$l->unitPrice, $l->sellerDiscount, $l->marketplaceDiscount, $l->commissionBp], 'birim 250, satır 225 → 25 indirim; komisyon 27/225 = %12');
        $this->assertSame('TSHIRT-01', $l->sku);
        $this->assertStringNotContainsString('Zeynep', json_encode($o->raw, JSON_UNESCAPED_UNICODE));

        $p = $a->mapPackage($fx['packages'][0], 'Packaged');
        $this->assertSame('PKG-9001', $p->externalKey);
        $this->assertSame(['OHB-5001'], $p->supersedes);
        $this->assertFalse($p->statusAuthoritative);
        $this->assertSame('PROCESSING', $p->status);
        $this->assertStringNotContainsString('05001112233', json_encode($p->raw));

        $t = []; foreach ($fx['transactions'] as $x) { $m = $a->mapFinance($x); $t[$m->externalId] = $m; }
        $this->assertSame([TxType::COMMISSION, -2700, false], [$t['T-1']->type, $t['T-1']->amount, $t['T-1']->needsReview]);
        $this->assertSame('PKG-9001', $t['T-1']->packageKey);
        $this->assertSame([TxType::SHIPPING, -3250], [$t['T-2']->type, $t['T-2']->amount]);
        $this->assertSame([TxType::SALE, 34500], [$t['T-3']->type, $t['T-3']->amount]);
        $this->assertSame(TxType::PENALTY, $t['T-4']->type);
        $this->assertSame([TxType::OTHER_DEDUCTION, true], [$t['T-5']->type, $t['T-5']->needsReview]);
        $this->assertSame([TxType::RETURN, -6000, 1], [$t['T-6']->type, $t['T-6']->amount, $t['T-6']->returnQty]);
    }

    public function testHepsiburadaOrderPhasesAndHeaders(): void
    {
        $fx = self::fixture('hepsiburada.json');
        $http = (new FakeHttpClient())
            ->on('GET', '#/oms/orders/merchantid/m-42$#', $fx['open'])
            ->on('GET', '#/oms/packages/merchantid/m-42$#', $fx['packages'])
            ->on('GET', '#/packages/merchantid/m-42/delivered$#', fn(array $q) => $q['query']['begindate'] === '2026-11-27 00:00' ? $fx['delivered'] : [])
            ->on('GET', '#/packages/merchantid/m-42/(shipped|undelivered)$#', [])
            ->on('GET', '#/orders/merchantid/m-42/cancelled$#', []);
        Config::set('marketplace.hb_base', 'https://hb.test');
        try {
            $a = $this->hb($http); $c = null; $orders = []; $updates = []; $n = 0;
            do { $r = $a->fetchOrders(new Window('2026-11-26', '2026-11-27'), $c); $c = $r->nextCursor; $orders = [...$orders, ...$r->orders]; $updates = [...$updates, ...$r->statusUpdates]; } while ($c !== null && ++$n < 50);
        } finally { Config::set('marketplace.hb_base', null); }
        $this->assertSame(['OHB-5001', 'PKG-9001'], array_map(fn($o) => $o->externalKey, $orders));
        $this->assertCount(1, $updates);
        $this->assertSame(['PKG-9001', 'DELIVERED', '2026-11-27 15:20:00'], [$updates[0]->externalKey, $updates[0]->status, $updates[0]->at]);
        $h = $http->requests[0]['headers'];
        $this->assertSame('Basic ' . base64_encode('m-42:HBKEY-s3cr3t'), $h['Authorization']);
        $this->assertSame('kobifix_dev', $h['User-Agent']);
        $this->assertSame('https://hb.test/oms/orders/merchantid/m-42', $http->requests[0]['url']);
    }

    public function testUnknownTypeFallsBackToReview(): void
    {
        [$t, $review] = MarketplaceMapping::classify(MarketplaceMapping::DEFAULTS['trendyol'], 'BrandNewType', 'x', -500);
        $this->assertSame([TxType::OTHER_DEDUCTION, true], [$t, $review]);
        [$t, $review] = MarketplaceMapping::classify(MarketplaceMapping::DEFAULTS['trendyol'], 'BrandNewType', 'x', 500);
        $this->assertSame([TxType::OTHER_CREDIT, true], [$t, $review]);
        [$t] = MarketplaceMapping::classify(MarketplaceMapping::DEFAULTS['trendyol'], 'DeductionInvoices', 'İade Kargo Bedeli', -500);
        $this->assertSame(TxType::RETURN_SHIPPING, $t);
    }

    /** HİKWO gerçek siparişi 11892951781: 3 adet, birim 349,00; satır indirimi 57,33. amount BİRİM tutardır, adede bölünmez. */
    public function testTrendyolMultiQtyLineUsesUnitPrice(): void
    {
        $a = $this->ty(new FakeHttpClient());
        $pkg = ['shipmentPackageId' => 900001, 'orderNumber' => '11892951781', 'orderDate' => 1796076300000, 'shipmentPackageStatus' => 'Picking',
            'lines' => [['id' => 77001, 'quantity' => 3, 'price' => 349.0, 'amount' => 349.0, 'discount' => 57.33, 'barcode' => '5645FHDFHGDF44', 'merchantSku' => '5645FHDFHGDF44', 'productName' => 'Premium Taş Tozu']]];
        $o = $a->mapPackage($pkg);
        $l = $o->lines[0];
        // Trendyol paneli: 3 satır × (349,00 − 57,33 indirim − 52,50 komisyon) → net 717,52
        $this->assertSame([3, 34900, 17199], [$l->qty, $l->unitPrice, $l->sellerDiscount]);
        $this->assertSame(87501, $l->qty * $l->unitPrice - $l->sellerDiscount);   // satıcı geliri KDV dahil: 1.047,00 − 171,99
        // birim fiyat alanı yoksa amount yine BİRİM kabul edilir
        unset($pkg['lines'][0]['price']);
        $this->assertSame(34900, $a->mapPackage($pkg)->lines[0]->unitPrice);
    }

    /** HİKWO gerçek verisi: finans yanıtında transactionType Türkçe ("Satış"); sorgulanan tür esas alınır, etiket yedek eşlenir. */
    public function testTrendyolLocalizedFinanceTypes(): void
    {
        $a = $this->ty(new FakeHttpClient());
        $w = [];
        $x = ['id' => 'f1', 'transactionType' => 'Satış', 'credit' => 274.0, 'debt' => 0, 'commissionAmount' => 50.06, 'orderNumber' => '11867858679', 'barcode' => '6456TY4564544', 'transactionDate' => 1796000000000];
        $byQuery = $a->mapFinance($x, 'trendyol.settlement', $w, 'Sale');
        $this->assertSame(['SALE', 'COMMISSION'], array_map(fn($t) => $t->type, $byQuery));
        $this->assertSame([27400, -5006], array_map(fn($t) => $t->amount, $byQuery));
        $this->assertFalse($byQuery[0]->needsReview);
        $byLabel = $a->mapFinance($x, 'trendyol.settlement', $w);                 // sorgu türü bilinmeden (ham kayıttan)
        $this->assertSame('SALE', $byLabel[0]->type);
        $coupon = $a->mapFinance(['id' => 'f2', 'transactionType' => 'Kupon', 'credit' => 0, 'debt' => 10.0, 'transactionDate' => 1796000000000], 'trendyol.settlement', $w);
        $this->assertSame(['COUPON', -1000], [$coupon[0]->type, $coupon[0]->amount]);
    }

    /** HİKWO gerçek kesinti faturası etiketleri (2026-12-01): açıklama kalıbı değil, Trendyol'un tür etiketi esas alınır. */
    public function testTrendyolDeductionInvoiceLabels(): void
    {
        $a = $this->ty(new FakeHttpClient()); $w = [];
        $cases = [
            ['Platform Hizmet Bedeli', 'Teknolojik altyapı giderleri ve sistem işletimi için her bir gönderi', 'SERVICE_FEE'],
            ['Kargo Fatura', 'Kargo taşıma işlemini kargo firmaları yaptığından/yaptırdığı', 'INFO'],   // kalemlere ayrılır
            ['Yanlış Ürün Faturası', 'Yanlış ürün gönderimi sebebiyle tarafınıza yansıtılan tazmin', 'PENALTY'],
            ['Komisyon Faturası', '01 Kasım - 07 Kasım arası Trendyol hakediş tutarı', 'INFO'],
            ['Virman Ödemesi', 'Kargo Virmanı - İşbu virman', 'INFO'],
            ['AZ-Uluslararası Hizmet Bedeli', 'Mikro ihracat siparişleri için gönderi başına', 'SERVICE_FEE'],
            ['Erken Ödeme Kesinti Faturası', 'Erken Ödeme Kesintisi 10101733', 'OTHER_DEDUCTION'],
        ];
        foreach ($cases as $i => [$label, $desc, $expected]) {
            $t = $a->mapFinance(['id' => "D$i", 'transactionType' => $label, 'description' => $desc, 'credit' => 0, 'debt' => 12.0, 'transactionDate' => 1796000000000], 'trendyol.otherfinancial', $w, 'DeductionInvoices')[0];
            $this->assertSame($expected, $t->type, $label);
            $this->assertFalse($t->needsReview, $label);
        }
    }

    /** HİKWO ham verisi, sipariş 11867290381: amount=lineGrossAmount=274 (liste), price=lineUnitPrice=250,30 (indirimli), lineSellerDiscount=23,70 (kupon dahil). */
    public function testTrendyolUsesGrossAmountNotDiscountedPrice(): void
    {
        $a = $this->ty(new FakeHttpClient());
        $pkg = ['shipmentPackageId' => 900002, 'orderNumber' => '11867290381', 'orderDate' => 1796000000000, 'shipmentPackageStatus' => 'Delivered',
            'lines' => [['id' => 1, 'quantity' => 1, 'price' => 250.30, 'lineUnitPrice' => 250.30, 'amount' => 274.0, 'lineGrossAmount' => 274.0,
                'discount' => 23.70, 'lineSellerDiscount' => 23.70, 'lineTyDiscount' => 0, 'barcode' => '6456TY4564544', 'merchantSku' => 'S', 'productName' => 'Taş Mix']]];
        $l = $a->mapPackage($pkg)->lines[0];
        $this->assertSame([27400, 2370, 0], [$l->unitPrice, $l->sellerDiscount, $l->marketplaceDiscount]);
        $this->assertSame(25030, $l->unitPrice * $l->qty - $l->sellerDiscount);     // Trendyol paneli: 274,00 − 23,70 = 250,30
        // yalnız indirimli fiyat varsa: liste fiyatı = price + indirim
        unset($pkg['lines'][0]['amount'], $pkg['lines'][0]['lineGrossAmount']);
        $this->assertSame(27400, $a->mapPackage($pkg)->lines[0]->unitPrice);
    }
}
