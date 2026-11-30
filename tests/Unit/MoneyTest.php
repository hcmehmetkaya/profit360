<?php
declare(strict_types=1);

namespace Profit360\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Profit360\Core\Money;

final class MoneyTest extends TestCase
{
    public function testParse(): void
    {
        $this->assertSame(123456, Money::parse('1.234,56'));
        $this->assertSame(123456, Money::parse('1,234.56'));
        $this->assertSame(123456, Money::parse('1234.56'));
        $this->assertSame(123450, Money::parse('1234,5'));
        $this->assertSame(-1200, Money::parse('-12'));
        $this->assertSame(1001, Money::parse('10.005'));   // yarım yukarı
        $this->assertSame(123456, Money::parse('1.234,56 ₺'));
        $this->assertSame(120000000, Money::parse('1.200.000'));
        $this->assertSame(1050, Money::parse(10.5));
        $this->assertNull(Money::parse(''));
        $this->assertSame(2150, Money::parseBp('%21,5'));
    }

    public function testParseRejectsGarbage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::parse('12abc');
    }

    public function testVatSplitIsLossless(): void
    {
        foreach ([1, 99, 12345, 999999, 25000, 7, 100001] as $g) foreach ([0, 100, 1000, 2000] as $v) {
            $this->assertSame($g, Money::exVat($g, $v) + Money::vatOf($g, $v));
        }
        $this->assertSame(20833, Money::exVat(25000, 2000));
        $this->assertSame(12000, Money::incVat(10000, 2000));
    }

    public function testRoundingHalfUpAwayFromZero(): void
    {
        $this->assertSame(3, Money::mulDiv(5, 1, 2));
        $this->assertSame(-3, Money::mulDiv(-5, 1, 2));
        $this->assertSame(2, Money::mulDiv(5, 2, 5));
        $this->assertSame(1, Money::pct(5, 2000));    // 5 × %20 = 1
    }

    public function testAllocateSumsExactly(): void
    {
        $a = Money::allocate(1000, ['a' => 1, 'b' => 1, 'c' => 1]);
        $this->assertSame(1000, array_sum($a));
        $this->assertSame(334, max($a));
        $this->assertSame(-1000, array_sum(Money::allocate(-1000, [3, 7, 11])));
        $this->assertSame(10, array_sum(Money::allocate(10, [0, 0])));
    }

    public function testFormat(): void
    {
        $this->assertSame('1.234,56 ₺', Money::format(123456));
        $this->assertSame('-0,05 ₺', Money::format(-5));
        $this->assertSame('1234.56', Money::toDecimal(123456));
    }

    public function testLargeAmountsDoNotOverflow(): void
    {
        $this->assertSame(Money::pct(900000000000000, 2000), 180000000000000);
    }
}
