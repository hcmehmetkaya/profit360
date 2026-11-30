<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;

final class OnboardingTest extends ApiTestCase
{
    use SeedsCommerce;

    public function testStepsAndPercentFollowData(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'onb@test.test', 'Kurulum');
        [$st, $j] = $this->call($s, 'GET', '/api/v1/onboarding');
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $j['percent']);
        $this->assertSame(['company', 'store', 'import', 'costs', 'report'], array_column($j['steps'], 'key'));
        $this->assertSame('/app/products?missing_cost=1', $j['steps'][3]['url']);

        $this->call($s, 'PUT', '/api/v1/company', ['legal_name' => 'Kurulum Ltd. Şti.', 'tax_no' => '1234567890']);
        $this->inTenant($c['company_id'], function (Db $db) {
            $sid = $this->seedStore($db);
            $lines = [];
            for ($i = 1; $i <= 5; $i++) $lines[] = [$this->seedProduct($db, "OB$i", $i <= 4 ? 1000 : null), 1, 5000];
            $this->seedOrder($db, $sid, 'OB-1', '2026-11-01 10:00:00', $lines);
        });
        [, $j] = $this->call($s, 'GET', '/api/v1/onboarding');
        $steps = array_column($j['steps'], null, 'key');
        $this->assertTrue($steps['company']['done']);
        $this->assertTrue($steps['store']['done']);
        $this->assertTrue($steps['import']['done']);
        $this->assertTrue($steps['costs']['done'], '4/5 = %80');
        $this->assertSame('80.00', $steps['costs']['progress']['coverage_pct']);
        $this->assertFalse($steps['report']['done']);
        $this->assertSame(80, $j['percent']);

        [$st, $j] = $this->call($s, 'POST', '/api/v1/onboarding/report-viewed');
        $this->assertSame(200, $st);
        $this->assertSame(100, $j['percent']);
        $this->assertTrue($j['completed']);
    }
}
