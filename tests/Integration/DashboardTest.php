<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Core\Tenant;

/** Genel bakış KPI matematiği: katkı / faaliyet kârı, dağıtılamayan reklam, INCOMPLETE hariç tutma, önceki dönem karşılaştırması, filtreler. */
final class DashboardTest extends ApiTestCase
{
    use AnalyticsFixture;

    private static array $s = [];
    private static int $cid = 0;
    private static array $ids = [];

    private function fixture(): array
    {
        if (!self::$cid) {
            $s = $this->browser();
            $j = $this->register($s, 'dash@test.test', 'Panel Firma');
            self::$s = $s; self::$cid = (int)$j['company_id'];
            self::$ids = $this->inTenant(self::$cid, fn(Db $db) => $this->seedAnalytics($db));
        }
        return self::$ids;
    }

    private function get(string $path, array $q = []): array
    {
        $this->fixture();
        [$st, $j] = $this->call(self::$s, 'GET', $path, $q);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return $j;
    }

    public function testSummaryKpiMath(): void
    {
        $this->fixture();
        $this->assertFalse($this->inTenant(self::$cid, fn() => Tenant::setting('onboarding_report_viewed', false)));
        $j = $this->get('/api/v1/dashboard/summary', self::period());
        $k = $j['kpis'];
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-10-10', 'days' => 10], $j['period']);
        $this->assertSame('900.00', $k['gross_sales']);
        $this->assertSame('650.00', $k['net_sales'], 'satış tüm siparişleri içerir (INCOMPLETE dahil)');
        $this->assertSame('600.00', $k['complete_net_sales']);
        $this->assertSame('25.00', $k['contribution_profit'], '55 − 20 − 40 + 30; INCOMPLETE O3 hariç');
        $this->assertSame('100.00', $k['operating_expenses'], 'silinmiş ve dönem dışı giderler hariç');
        $this->assertSame('30.00', $k['unallocated_ad_cost'], 'satışsız gün (20) + mağazasız (10); INCOMPLETE siparişe dağıtılan 5 hariç');
        $this->assertSame('-105.00', $k['operating_profit'], '25 − 100 − 30');
        $this->assertSame('15.00', $k['ad_cost']);
        $this->assertSame('300.00', $k['product_cost']);
        $this->assertSame('120.00', $k['commission']);
        $this->assertSame('120.00', $k['shipping']);
        $this->assertSame('20.00', $k['return_cost']);
        $this->assertSame('4.17', $k['margin_pct']);
        $this->assertSame(5, $k['orders']);
        $this->assertSame(1, $k['incomplete_orders']);
        $this->assertSame(2, $k['loss_orders']);
        $this->assertSame(1, $k['missing_cost_products']);
        $this->assertSame('16.67', $k['return_rate_pct']);
        $this->assertSame('156.00', $k['pending_payouts'], 'O6 hareketleri: vadesi gelmemiş, ödenmemiş');
        $this->assertSame('264.00', $k['pending_payouts_estimated'], 'hareketi olmayan siparişlerin beklenen hakedişi (Tahmini)');
        $this->assertSame('156.00', $k['received_payouts']);
        $this->assertSame('6.25', $k['profit_per_order'], '25 / 4 eksiksiz sipariş');
        $this->assertSame('estimated', $j['basis']['pending_payouts_estimated']);

        // önceki eşit dönem: 2026-09-21 … 2026-09-30
        $this->assertSame(['from' => '2026-09-21', 'to' => '2026-09-30'], $j['compare_period']);
        $this->assertSame('70.00', $j['compare']['contribution_profit']);
        $this->assertSame('30.00', $j['compare']['operating_expenses']);
        $this->assertSame('40.00', $j['compare']['operating_profit']);
        $this->assertNull($j['compare']['pending_payouts'], 'anlık hakediş önceki döneme uygulanmaz');
        $this->assertSame('-64.29', $j['change_pct']['contribution_profit']);

        $this->assertSame(1, $j['data_quality']['incomplete_orders']);
        $this->assertSame(3, $j['data_quality']['estimated_orders']);
        $this->assertSame('50.00', $j['data_quality']['excluded_net_sales']);
        $this->assertStringContainsString('1 sipariş eksik veri', $j['data_quality']['note']);
        $this->assertTrue($this->inTenant(self::$cid, fn() => Tenant::setting('onboarding_report_viewed')), 'kurulum adımı 5');
    }

    public function testStoreAndProductFilters(): void
    {
        $ids = $this->fixture();
        $k = $this->get('/api/v1/dashboard/summary', self::period(['store_id' => (string)$ids['sa']]))['kpis'];
        $this->assertSame('-5.00', $k['contribution_profit'], '55 − 20 − 40');
        $this->assertSame('20.00', $k['operating_expenses'], 'yalnız A mağazasına bağlı gider');
        $this->assertSame('20.00', $k['unallocated_ad_cost'], 'mağazasız reklam hariç');
        $this->assertSame('-45.00', $k['operating_profit']);

        $k = $this->get('/api/v1/dashboard/summary', self::period(['marketplace' => 'hepsiburada']))['kpis'];
        $this->assertSame('30.00', $k['contribution_profit']);
        $this->assertSame(1, $k['orders']);

        $j = $this->get('/api/v1/dashboard/summary', self::period(['category' => 'Elektronik']));
        $this->assertSame('85.00', $j['kpis']['contribution_profit']);
        $this->assertNull($j['kpis']['operating_profit'], 'ürün filtresinde faaliyet kârı hesaplanmaz');
        $this->assertStringContainsString('faaliyet kârı hesaplanmaz', $j['data_quality']['note']);

        $k = $this->get('/api/v1/dashboard/summary', self::period(['brand' => 'Beta']))['kpis'];
        $this->assertSame('-60.00', $k['contribution_profit']);
        $this->assertSame(1, $k['incomplete_orders']);
        $this->assertSame('200.00', $k['net_sales']);

        $k = $this->get('/api/v1/dashboard/summary', self::period(['product_id' => (string)$ids['p2']]))['kpis'];
        $this->assertSame('-60.00', $k['contribution_profit']);
        $this->assertSame(0, $k['incomplete_orders']);

        [$st, $e] = $this->call(self::$s, 'GET', '/api/v1/dashboard/summary', ['date_from' => '2026-10-10', 'date_to' => '2026-10-01']);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('date_from', $e['error']['fields']);
    }

    public function testTimeseriesBreakdownTopMonthly(): void
    {
        $this->fixture();
        $ts = $this->get('/api/v1/dashboard/timeseries', self::period(['granularity' => 'day']));
        $this->assertCount(10, $ts['data']);
        $sum = array_sum(array_map(fn($r) => self::k($r['contribution_profit']), $ts['data']));
        $this->assertSame(2500, $sum);
        $this->assertSame('-20.00', $ts['data'][2]['contribution_profit']);
        $this->assertSame('0.00', $ts['data'][6]['net_sales']);
        $w = $this->get('/api/v1/dashboard/timeseries', self::period(['granularity' => 'month']));
        $this->assertSame([['2026-10-01', '25.00']], array_map(fn($r) => [$r['date'], $r['contribution_profit']], $w['data']));

        $b = $this->get('/api/v1/dashboard/breakdown', self::period(['by' => 'marketplace']));
        $byKey = array_column($b['data'], null, 'key');
        $this->assertSame('-5.00', $byKey['trendyol']['contribution_profit']);
        $this->assertSame('Hepsiburada', $byKey['hepsiburada']['label']);
        $this->assertSame('15.00', $byKey['hepsiburada']['margin_pct']);

        $b = $this->get('/api/v1/dashboard/breakdown', self::period(['by' => 'category']));
        $this->assertSame(['Elektronik' => '85.00', 'Ev' => '-60.00'], array_column($b['data'], 'contribution_profit', 'key'));
        $b = $this->get('/api/v1/dashboard/breakdown', self::period(['by' => 'brand']));
        $this->assertSame(['Alfa' => '85.00', 'Beta' => '-60.00'], array_column($b['data'], 'contribution_profit', 'key'));
        $b = $this->get('/api/v1/dashboard/breakdown', self::period(['by' => 'store']));
        $this->assertCount(2, $b['data']);
        $c = $this->get('/api/v1/dashboard/breakdown', self::period(['by' => 'cost_type']));
        $costs = array_column($c['data'], 'amount', 'key');
        $this->assertSame('30.00', $costs['unallocated_ad_cost']);
        $this->assertSame('100.00', $costs['operating_expenses']);
        $this->assertSame(30000 + 12000 + 12000 + 2000 + 1500 + 10000 + 3000, self::k($c['total']));

        $top = $this->get('/api/v1/dashboard/top-products', self::period(['type' => 'profit']));
        $this->assertSame(['P1'], array_column($top['data'], 'sku'));
        $this->assertSame('85.00', $top['data'][0]['contribution_profit']);
        $loss = $this->get('/api/v1/dashboard/top-products', self::period(['type' => 'loss']));
        $this->assertSame(['P2'], array_column($loss['data'], 'sku'));

        $m = $this->get('/api/v1/dashboard/monthly', ['date_to' => '2026-10-10']);
        $this->assertCount(12, $m['data']);
        $this->assertSame('2025-11', $m['data'][0]['month']);
        $last = end($m['data']); $prev = $m['data'][10];
        $this->assertSame('2026-10', $last['month']);
        $this->assertSame('25.00', $last['contribution_profit']);
        $this->assertSame('-105.00', $last['operating_profit']);
        $this->assertSame('70.00', $prev['contribution_profit']);
        $this->assertSame('40.00', $prev['operating_profit']);
    }

    public function testPayoutCalendarAndActions(): void
    {
        $this->fixture();
        $due = date('Y-m-d', strtotime('+10 days'));
        $cal = $this->get('/api/v1/dashboard/payout-calendar', ['from' => '2026-10-01', 'to' => date('Y-m-d', strtotime('+20 days'))]);
        $byDate = array_column($cal['data'], null, 'date');
        $this->assertSame('156.00', $byDate[$due]['expected']);
        $this->assertSame(3, $byDate[$due]['count']);
        $this->assertSame('156.00', $byDate['2026-10-09']['received']);
        $this->assertSame('estimated', $cal['totals']['estimated_pending_basis']);

        $this->inTenant(self::$cid, function (Db $db) {
            $now = date('Y-m-d H:i:s');
            foreach ([['info', 'Bilgi'], ['critical', 'Kritik'], ['warning', 'Uyarı'], ['critical', 'Çözüldü']] as $i => [$sev, $t])
                $db->insert('alerts', ['rule' => 'test', 'severity' => $sev, 'title' => $t, 'dedupe_key' => "t$i", 'status' => $t === 'Çözüldü' ? 'resolved' : 'open', 'created_at' => $now, 'updated_at' => $now]);
        });
        $a = $this->get('/api/v1/dashboard/actions');
        $this->assertSame(['Kritik', 'Uyarı', 'Bilgi'], array_column($a['actions'], 'title'));
        $this->assertSame(3, $a['meta']['open']);
        $steps = array_column($a['onboarding']['steps'], 'done', 'key');
        // firma adımı Onboarding modülünün kuralı: yasal unvan + vergi no (testte doldurulmadı)
        $this->assertFalse($steps['company']); $this->assertTrue($steps['store']); $this->assertTrue($steps['import']);
        $this->assertFalse($steps['costs'], 'P3 maliyetsiz');
        $this->assertSame(['company', 'store', 'import', 'costs', 'report'], array_keys($steps));
        $this->assertSame(intdiv(count(array_filter($steps)) * 100, 5), $a['onboarding']['percent']);
    }

    public function testViewerCanReadAndOtherTenantSeesNothing(): void
    {
        $this->fixture();
        $o = $this->browser();
        $this->register($o, 'dash-other@test.test', 'Başka Firma');
        [$st, $j] = $this->call($o, 'GET', '/api/v1/dashboard/summary', self::period());
        $this->assertSame(200, $st);
        $this->assertSame('0.00', $j['kpis']['net_sales']);
        $this->assertSame('0.00', $j['kpis']['contribution_profit']);
        $this->assertNull($j['kpis']['margin_pct'], 'bilinmeyen oran 0 değil null');
    }
}
