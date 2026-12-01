<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Modules\Reports\ReportRegistry;
use ZipArchive;

/** 20 rapor, toplam tutarlılığı, paket kısıtı, dışa aktarma (csv/xlsx/pdf, asenkron), firma izolasyonu. */
final class ReportsTest extends ApiTestCase
{
    use AnalyticsFixture;

    private static array $s = [];
    private static int $cid = 0;

    private const KEYS = ['sales_daily', 'sales_weekly', 'sales_monthly', 'order_profit', 'product_profit', 'marketplace_performance', 'store_comparison', 'category_performance',
        'brand_performance', 'loss_products', 'commissions', 'shipping_costs', 'returns', 'return_loss', 'ad_spend', 'operating_expenses', 'cost_changes', 'payouts', 'income_expense',
        'period_comparison', 'operating_profit'];

    private function fixture(): void
    {
        if (self::$cid) return;
        $s = $this->browser();
        $j = $this->register($s, 'reports@test.test', 'Rapor Firma');
        self::$s = $s; self::$cid = (int)$j['company_id'];
        $this->inTenant(self::$cid, fn(Db $db) => $this->seedAnalytics($db));
    }

    private function report(string $key, array $q = []): array
    {
        $this->fixture();
        [$st, $j] = $this->call(self::$s, 'GET', "/api/v1/reports/$key", $q + self::period(['date_to' => date('Y-m-d')]));
        $this->assertSame(200, $st, "$key: " . json_encode($j, JSON_UNESCAPED_UNICODE));
        return $j;
    }

    public function testCatalogListsAllTwentyReports(): void
    {
        $this->fixture();
        [$st, $j] = $this->call(self::$s, 'GET', '/api/v1/reports');
        $this->assertSame(200, $st);
        $this->assertSame(self::KEYS, array_column($j['data'], 'key'));
        foreach ($j['data'] as $r) {
            $this->assertSame(in_array($r['key'], ReportRegistry::BASIC, true) ? 'reports_basic' : 'reports_advanced', $r['feature']);
            $this->assertNotEmpty($r['columns']);
            foreach ($r['columns'] as $c) $this->assertContains($c['type'], ['money', 'pct', 'int', 'text', 'date']);
            $this->assertArrayHasKey('x', $r['chart']);
        }
    }

    public function testEveryReportReturnsConsistentTotals(): void
    {
        foreach (self::KEYS as $key) {
            $j = $this->report($key);
            $this->assertNotEmpty($j['rows'], "$key satır döndürmeli");
            $this->assertNotEmpty($j['notes'], "$key veri kalitesi notu");
            $this->assertArrayHasKey('incomplete_orders', $j['data_quality']);
            $this->assertSame(array_column($j['columns'], 'key'), array_keys($j['totals']), $key);
            $def = ReportRegistry::get($key);
            foreach ($def['columns'] as $c) {
                if (!$c['sum']) continue;
                $vals = array_filter(array_column($j['rows'], $c['key']), fn($v) => $v !== null);
                $sum = $c['type'] === 'money' ? array_sum(array_map(fn($v) => self::k($v), $vals)) : array_sum($vals);
                $tot = $c['type'] === 'money' ? self::k($j['totals'][$c['key']]) : $j['totals'][$c['key']];
                $this->assertSame($vals ? $sum : null, $tot, "$key.{$c['key']}: satırların toplamı = toplam");
            }
            $this->assertCount(min(500, count($j['rows'])), $j['chart_data']);
        }
    }

    public function testReportFiguresMatchKpis(): void
    {
        $t = $this->report('sales_daily')['totals'];
        $this->assertSame('25.00', $t['contribution_profit']);
        $this->assertSame('650.00', $t['net_sales']);
        $this->assertSame('600.00', $t['complete_net_sales']);
        $this->assertSame('4.17', $t['margin_pct']);
        $this->assertSame('25.00', $this->report('sales_monthly')['totals']['contribution_profit']);
        $this->assertSame('25.00', $this->report('sales_weekly')['totals']['contribution_profit']);

        $op = $this->report('operating_profit');
        $this->assertSame('-105.00', $op['totals']['operating_profit']);
        $this->assertSame('30.00', $op['totals']['unallocated_ad_cost']);
        $ie = $this->report('income_expense');
        $this->assertSame('-105.00', $ie['totals']['operating_profit']);
        $this->assertSame(self::k($ie['totals']['income']) - self::k($ie['totals']['total_expense']), self::k($ie['totals']['operating_profit']));

        $orders = $this->report('order_profit');
        $this->assertCount(5, $orders['rows']);
        $inc = array_values(array_filter($orders['rows'], fn($r) => $r['profit_status'] === 'INCOMPLETE'))[0];
        $this->assertNull($inc['contribution_profit']);
        $this->assertSame('Eksik verili', $inc['status_label']);
        $this->assertSame('25.00', $orders['totals']['contribution_profit']);
        $this->assertSame(['ON-2'], array_column($this->report('order_profit', ['q' => 'ON-2'])['rows'], 'order_number'));

        $loss = $this->report('loss_products');
        $this->assertSame(['P2'], array_column($loss['rows'], 'sku'));
        $this->assertSame('-60.00', $loss['totals']['contribution_profit']);
        $pp = $this->report('product_profit');
        $this->assertSame(['P1', 'P3', 'P2'], array_column($pp['rows'], 'sku'));
        $this->assertSame(['P1'], array_column($this->report('product_profit', ['q' => 'P1'])['rows'], 'sku'));

        $mp = array_column($this->report('marketplace_performance')['rows'], null, 'key');
        $this->assertSame('15.00', $mp['hepsiburada']['margin_pct']);
        $this->assertSame('20.00', $mp['hepsiburada']['commission_rate_pct']);

        $ret = $this->report('returns');
        $this->assertSame(1, $ret['totals']['units_returned']);
        $this->assertSame('20.00', $ret['totals']['return_cost']);
        // iade zararı: iade maliyeti (kargo+işlem / satılamayan ürün) + boşa giden gönderi kargosu payı
        $rl = $this->report('return_loss');
        $t = $rl['totals'];
        $this->assertSame(1, $t['units_returned']);
        $this->assertSame('20.00', bcadd($t['return_shipping'], $t['writeoff'], 2));
        $this->assertSame($t['total_loss'], bcadd(bcadd($t['return_shipping'], $t['writeoff'], 2), $t['lost_outbound_shipping'], 2));
        $this->assertNotNull($rl['rows'][0]['loss_per_return']);

        $ads = $this->report('ad_spend')['totals'];
        $this->assertSame('50.00', $ads['ad_spends_total']);
        $this->assertSame('15.00', $ads['order_ad_cost']);
        $this->assertSame('30.00', $ads['unallocated_ad_cost']);
        $this->assertArrayHasKey('ad_profit_index_pct', $ads);
        $this->assertArrayHasKey('ad_revenue_index_pct', $ads);

        $ex = $this->report('operating_expenses')['totals'];
        $this->assertSame('100.00', $ex['amount']);
        $this->assertSame('120.00', $ex['amount_incl_vat']);

        $pay = $this->report('payouts');
        $this->assertSame('156.00', $pay['totals']['amount']);

        $cmp = $this->report('period_comparison', self::period(['compare_from' => '2026-09-21', 'compare_to' => '2026-09-30']));
        $row = array_column($cmp['rows'], null, 'key')['contribution_profit'];
        $this->assertSame(['25.00', '70.00', '-45.00', '-64.29'], [$row['current'], $row['previous'], $row['change'], $row['change_pct']]);
        $this->assertSame('2026-09-21', $cmp['period']['compare_from']);
        $def = $this->report('period_comparison', self::period());
        $this->assertSame('2026-09-21', $def['period']['compare_from'], 'varsayılan: önceki eşit dönem');

        $wk = $this->report('shipping_costs', ['granularity' => 'week']);
        $this->assertSame('week', $wk['granularity']);
        $this->assertSame('120.00', $wk['totals']['shipping']);
        $this->assertSame('30.00', $wk['totals']['shipping_per_order']);

        [$st, $e] = $this->call(self::$s, 'GET', '/api/v1/reports/shipping_costs', ['granularity' => 'year']);
        $this->assertSame(422, $st);
        [$st] = $this->call(self::$s, 'GET', '/api/v1/reports/olmayan_rapor');
        $this->assertSame(404, $st);
    }

    public function testAdvancedReportsRequirePlan(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'start-plan@test.test', 'Start Firma');
        Database::platform()->q("UPDATE subscriptions SET plan_code='start', status='active', current_period_end=DATE_ADD(NOW(), INTERVAL 20 DAY) WHERE company_id=?", [$j['company_id']]);
        foreach (self::KEYS as $key) {
            [$st, $e] = $this->call($o, 'GET', "/api/v1/reports/$key");
            if (in_array($key, ReportRegistry::BASIC, true)) $this->assertSame(200, $st, $key);
            else { $this->assertSame(402, $st, $key); $this->assertSame('plan_limit', $e['error']['code']); $this->assertSame('reports_advanced', $e['error']['feature']); }
        }
        [$st] = $this->call($o, 'POST', '/api/v1/reports/income_expense/export', ['format' => 'csv']);
        $this->assertSame(402, $st);
        [$st, $c] = $this->call($o, 'GET', '/api/v1/reports');
        $this->assertSame(200, $st);
        $this->assertFalse(array_column($c['data'], 'available', 'key')['payouts']);
        [$st] = $this->call($o, 'GET', '/api/v1/settlements/summary');
        $this->assertSame(402, $st);
    }

    public function testCsvXlsxPdfExport(): void
    {
        $this->fixture();
        [$st, $r] = $this->call(self::$s, 'POST', '/api/v1/reports/sales_daily/export', ['format' => 'csv', 'filters' => self::period()]);
        $this->assertSame(200, $st);
        $csv = $r['raw'];
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertStringContainsString('Katkı kârı', $lines[0]);
        $this->assertCount(1 + 5 + 1, $lines, 'başlık + 5 satış günü + toplam');
        $this->assertStringStartsWith('TOPLAM;', end($lines));
        $this->assertStringContainsString(';25,00;', end($lines));
        $this->assertStringContainsString('2026-10-03', $csv);

        [$st, $r] = $this->call(self::$s, 'POST', '/api/v1/reports/product_profit/export', ['format' => 'xlsx', 'filters' => self::period()]);
        $this->assertSame(200, $st);
        $tmp = tempnam(sys_get_temp_dir(), 'x'); file_put_contents($tmp, $r['raw']);
        $z = new ZipArchive(); $this->assertTrue($z->open($tmp) === true);
        $sheet = (string)$z->getFromName('xl/worksheets/sheet1.xml'); $z->close(); @unlink($tmp);
        $this->assertStringContainsString('Ürün P1', $sheet);
        $this->assertStringContainsString('<v>85.00</v>', $sheet);
        $this->assertStringContainsString('TOPLAM', $sheet);

        [$st, $r] = $this->call(self::$s, 'POST', '/api/v1/reports/order_profit/export', ['format' => 'pdf', 'filters' => self::period()]);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('Rapor Firma', $r['raw']);
        $this->assertStringContainsString('01.10.2026 – 10.10.2026', $r['raw']);
        $this->assertStringContainsString('Veri kalitesi', $r['raw']);
        $this->assertStringContainsString('@media print', $r['raw']);
        $this->assertStringContainsString('Eksik verili', $r['raw']);

        [$st] = $this->call(self::$s, 'POST', '/api/v1/reports/sales_daily/export', ['format' => 'doc']);
        $this->assertSame(422, $st);
        [$st] = $this->call(self::$s, 'POST', '/api/v1/reports/sales_daily/export', ['format' => 'csv'], [], false);
        $this->assertSame(419, $st);
    }

    public function testLargeExportIsAsyncAndTenantScoped(): void
    {
        $a = $this->browser();
        $ja = $this->register($a, 'big-export@test.test', 'Büyük Firma');
        $this->inTenant($ja['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $pid = $db->insert('products', ['sku' => 'BIG', 'name' => 'Çok sürümlü ürün', 'created_at' => $now, 'updated_at' => $now]);
            $vals = []; $p = [];
            for ($i = 0; $i < 5001; $i++) { $vals[] = '(?,?,?,?,?,?)'; array_push($p, $pid, date('Y-m-d H:i:s', strtotime("2025-01-01 +$i minutes")), 1000 + $i, 1000 + $i, 'import', $now); }
            $db->q("INSERT INTO cost_versions(product_id, valid_from, purchase, total, source, created_at) VALUES " . implode(',', $vals), $p);
        });
        $today = date('Y-m-d');
        [$st, $scr] = $this->call($a, 'GET', '/api/v1/reports/cost_changes', ['date_from' => $today, 'date_to' => $today]);
        $this->assertSame(200, $st);
        $this->assertTrue($scr['meta']['truncated']);
        $this->assertCount(5000, $scr['rows']);
        $this->assertSame(['59.99', '60.00', '0.01'], [$scr['rows'][0]['previous_cost'], $scr['rows'][0]['new_cost'], $scr['rows'][0]['change']]);
        [$st, $r] = $this->call($a, 'POST', '/api/v1/reports/cost_changes/export', ['format' => 'csv', 'filters' => ['date_from' => $today, 'date_to' => $today]]);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $id = $r['export_id'];
        $this->assertSame('queued', $r['status']);
        [$st, $x] = $this->call($a, 'GET', "/api/v1/exports/$id");
        $this->assertSame('queued', $x['status']);
        $this->assertNull($x['download_url']);
        $this->drainQueue();
        [$st, $x] = $this->call($a, 'GET', "/api/v1/exports/$id");
        $this->assertSame(200, $st);
        $this->assertSame('done', $x['status'], json_encode($x));
        $this->assertSame(5001, $x['rows_count']);
        $path = $this->inTenant($ja['company_id'], fn(Db $db) => $db->val("SELECT file_path FROM exports WHERE id=?", [$id]));
        $this->assertStringStartsWith('exports/' . $ja['company_id'] . '/', $path);
        [$st, $d] = $this->call($a, 'GET', "/api/v1/exports/$id/download");
        $this->assertSame(200, $st);
        $this->assertCount(1 + 5001, array_filter(explode("\n", trim(substr($d['raw'], 3)))));

        // B firması A'nın dışa aktarma kimliğini göremez / indiremez
        $b = $this->browser();
        $this->register($b, 'other-export@test.test', 'Diğer Firma');
        [$st] = $this->call($b, 'GET', "/api/v1/exports/$id");
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'GET', "/api/v1/exports/$id/download");
        $this->assertSame(404, $st);

        // 24 saat sonra süresi dolar
        $this->inTenant($ja['company_id'], fn(Db $db) => $db->q("UPDATE exports SET expires_at=DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id=?", [$id]));
        [$st, $e] = $this->call($a, 'GET', "/api/v1/exports/$id/download");
        $this->assertSame(410, $st);
        $this->assertSame('export_expired', $e['error']['code']);
        @unlink(dirname(__DIR__, 2) . '/storage/' . $path);
    }
}
