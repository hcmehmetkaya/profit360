<?php
declare(strict_types=1);

namespace Profit360\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Profit360\Modules\Pricing\PricingEngine;

final class PricingEngineTest extends TestCase
{
    private array $p = ['unit_cost' => 10000, 'commission_bp' => 2150, 'shipping' => 4800, 'service_fee' => 1000, 'vat_bp' => 2000, 'fee_vat_bp' => 2000, 'target_margin_bp' => 2000, 'rounding' => 'none'];

    public function testBreakEvenGivesZeroProfit(): void
    {
        $e = new PricingEngine(); $q = $e->quote($this->p);
        // F = 10000 + 4000 + 833 = 14833 ; P = 14833 × 12000 × 12000 / (10000×12000 − 2150×12000) = 22674,65 → 22675 (yukarı)
        $this->assertSame(14833, $q['fixed_costs_ex_vat']);
        $this->assertSame(22675, $q['break_even_price']);
        $this->assertGreaterThanOrEqual(0, $e->evaluate($this->p, $q['break_even_price'])['profit']);
        $this->assertLessThan(0, $e->evaluate($this->p, $q['break_even_price'] - 2)['profit']);
    }

    public function testTargetMarginIsMet(): void
    {
        $e = new PricingEngine(); $q = $e->quote($this->p);
        $this->assertGreaterThanOrEqual(2000, $q['recommended']['margin_bp']);
        $this->assertLessThan(2000, $e->evaluate($this->p, $q['target_price'] - 5)['margin_bp']);
    }

    public function testRoundingAndDiscount(): void
    {
        $e = new PricingEngine();
        $q = $e->quote($this->p + ['current_price' => 39990, 'campaign_discount_bp' => 1000, 'min_margin_bp' => 500]);
        $this->assertSame(39990 - 3999, $q['campaign_price']);
        $this->assertGreaterThan(0, $q['max_discount_bp']);
        $r = $e->quote(array_replace($this->p, ['rounding' => '90']));
        $this->assertSame(990, $r['recommended_price'] % 1000);
        $this->assertGreaterThanOrEqual($r['target_price'], $r['recommended_price']);
    }

    public function testImpossibleMarginReturnsNull(): void
    {
        $q = (new PricingEngine())->quote(array_replace($this->p, ['commission_bp' => 8000, 'target_margin_bp' => 3000]));
        $this->assertNull($q['target_price']);
    }

    public function testSimulation(): void
    {
        $s = (new PricingEngine())->simulate([$this->p + ['current_price' => 30000, 'expected_qty' => 10]], ['mode' => 'change', 'change_bp' => 1000]);
        $this->assertSame(33000, $s['rows'][0]['new']['price']);
        $this->assertGreaterThan(0, $s['totals']['delta']);
    }
}
