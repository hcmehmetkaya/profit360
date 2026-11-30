<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Pricing\PricingEngine;

/** Fiyatlandırma API'si: string ⇄ kuruş/baz puan dönüşümleri motorla birebir, ön doldurma ve simülasyon. */
final class PricingApiTest extends ApiTestCase
{
    use SeedsCommerce;

    public function testQuoteConvertsExactlyAroundEngine(): void
    {
        $s = $this->browser();
        $this->register($s, 'pr1@test.test', 'Fiyat 1');
        [$st, $j] = $this->call($s, 'POST', '/api/v1/pricing/quote', ['unit_cost' => '100', 'commission_pct' => '21,5', 'shipping' => '48,00', 'service_fee' => '10',
            'vat_pct' => '20', 'target_margin_pct' => '20', 'rounding' => 'none', 'current_price' => '399.90', 'campaign_discount_pct' => '10', 'min_margin_pct' => '5']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $e = (new PricingEngine())->quote(['unit_cost' => 10000, 'commission_bp' => 2150, 'shipping' => 4800, 'service_fee' => 1000, 'packaging' => 0, 'ad_cost' => 0, 'vat_bp' => 2000,
            'fee_vat_bp' => 2000, 'target_margin_bp' => 2000, 'min_margin_bp' => 500, 'rounding' => 'none', 'current_price' => 39990, 'campaign_discount_bp' => 1000]);
        $this->assertSame('148.33', $j['fixed_costs_ex_vat']);
        $this->assertSame('226.75', $j['break_even_price']);
        $this->assertSame(number_format($e['target_price'] / 100, 2, '.', ''), $j['target_price']);
        $this->assertSame(number_format($e['recommended']['profit'] / 100, 2, '.', ''), $j['recommended']['profit']);
        $this->assertSame(number_format($e['recommended']['margin_bp'] / 100, 2, '.', ''), $j['recommended']['margin_pct']);
        $this->assertArrayNotHasKey('margin_bp', $j['recommended']);
        $this->assertSame('359.91', $j['campaign_price']);
        $this->assertSame(number_format($e['max_discount_bp'] / 100, 2, '.', ''), $j['max_discount_pct']);
        $this->assertSame('21.50', $j['input']['commission_pct']);
        $this->assertSame('399.90', $j['current']['price']);

        [$st, $err] = $this->call($s, 'POST', '/api/v1/pricing/quote', ['commission_pct' => '150', 'target_margin_pct' => 'abc', 'rounding' => '77']);
        $this->assertSame(422, $st);
        $this->assertEqualsCanonicalizing(['unit_cost', 'commission_pct', 'shipping', 'target_margin_pct', 'rounding'], array_keys($err['error']['fields']));

        [$st, $j] = $this->call($s, 'POST', '/api/v1/pricing/quote', ['unit_cost' => '100', 'commission_pct' => '80', 'shipping' => '0', 'target_margin_pct' => '30']);
        $this->assertSame(200, $st);
        $this->assertNull($j['target_price']);
        $this->assertNull($j['recommended_price']);
        $this->assertNotEmpty($j['notes']);
    }

    public function testDefaultsSimulateRbacAndIsolation(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'pr2@test.test', 'Fiyat 2');
        [$pid, $nop] = $this->inTenant($c['company_id'], function (Db $db) {
            $sid = $this->seedStore($db, ['rules' => ['commission_bp' => 2000, 'shipping_estimate' => 3600, 'service_fee_estimate' => 600]]);
            $pid = $this->seedProduct($db, 'PRC', 10000, ['vat_bp' => 1000]);
            $nop = $this->seedProduct($db, 'NOPRICE', 5000);
            $now = date('Y-m-d H:i:s');
            $db->insert('product_listings', ['product_id' => $pid, 'store_id' => $sid, 'sku' => 'PRC', 'list_price' => 39990, 'commission_bp' => 1800, 'created_at' => $now, 'updated_at' => $now]);
            return [$pid, $nop];
        });
        [$st, $j] = $this->call($s, 'GET', "/api/v1/pricing/defaults/$pid");
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $d = $j['defaults'];
        $this->assertSame('100.00', $d['unit_cost']);
        $this->assertSame('18.00', $d['commission_pct']);
        $this->assertSame('listing', $d['sources']['commission']);
        $this->assertSame('36.00', $d['shipping']);
        $this->assertSame('6.00', $d['service_fee']);
        $this->assertSame('10.00', $d['vat_pct']);
        $this->assertSame('399.90', $d['current_price']);
        [, $j2] = $this->call($s, 'GET', "/api/v1/pricing/defaults/$nop");
        $this->assertSame('20.00', $j2['defaults']['commission_pct'], 'listing yoksa firma/mağaza kuralı');
        $this->assertNull($j2['defaults']['current_price']);

        // ürün kimliğiyle teklif: eksik alanlar varsayılanlardan
        [$st, $q] = $this->call($s, 'POST', '/api/v1/pricing/quote', ['product_id' => $pid, 'target_margin_pct' => '25']);
        $this->assertSame(200, $st, json_encode($q, JSON_UNESCAPED_UNICODE));
        $this->assertSame('18.00', $q['input']['commission_pct']);
        $this->assertSame('399.90', $q['current']['price']);
        $this->assertGreaterThanOrEqual(25.0, (float)$q['recommended']['margin_pct']);

        [$st, $sim] = $this->call($s, 'POST', '/api/v1/pricing/simulate', ['product_ids' => [$pid, $nop], 'mode' => 'change', 'change_pct' => '10']);
        $this->assertSame(200, $st, json_encode($sim, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $sim['rows']);
        $this->assertSame('439.89', $sim['rows'][0]['new']['price']);
        $this->assertSame(0, $sim['rows'][0]['expected_qty']);
        $this->assertSame($nop, $sim['skipped'][0]['product_id']);
        $this->assertContains('current_price', $sim['skipped'][0]['missing']);
        [$st, $sim] = $this->call($s, 'POST', '/api/v1/pricing/simulate', ['filters' => ['q' => 'PRC'], 'mode' => 'target_margin', 'margin_pct' => '30', 'rounding' => '99']);
        $this->assertSame(200, $st);
        $this->assertStringEndsWith('.99', $sim['rows'][0]['new']['price']);
        [$st] = $this->call($s, 'POST', '/api/v1/pricing/simulate', ['product_ids' => [$pid], 'mode' => 'target_margin']);
        $this->assertSame(422, $st);

        $v = $this->inviteUser($s, 'viewer@pr2.test', 'viewer');
        [$st] = $this->call($v, 'POST', '/api/v1/pricing/quote', ['unit_cost' => '1', 'commission_pct' => '1', 'shipping' => '1', 'target_margin_pct' => '1']);
        $this->assertSame(403, $st);

        $b = $this->browser();
        $this->register($b, 'pr2b@test.test', 'Fiyat 2B');
        [$st] = $this->call($b, 'GET', "/api/v1/pricing/defaults/$pid");
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'POST', '/api/v1/pricing/quote', ['product_id' => $pid, 'target_margin_pct' => '20']);
        $this->assertSame(404, $st);

        $this->setPlan($c['company_id'], 'start');
        [$st, $e] = $this->call($s, 'GET', "/api/v1/pricing/defaults/$pid");
        $this->assertSame(402, $st);
        $this->assertSame('pricing', $e['error']['feature']);
    }
}
