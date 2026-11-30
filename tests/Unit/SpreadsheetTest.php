<?php
declare(strict_types=1);

namespace Profit360\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Profit360\Core\Spreadsheet;

final class SpreadsheetTest extends TestCase
{
    public function testXlsxRoundTrip(): void
    {
        $cols = [['key' => 'sku', 'label' => 'SKU'], ['key' => 'name', 'label' => 'Ürün adı'], ['key' => 'cost', 'label' => 'Maliyet', 'type' => 'money']];
        $data = Spreadsheet::xlsx($cols, [['sku' => 'A-1', 'name' => 'Çay bardağı ğüşiöç', 'cost' => '12.50'], ['sku' => '=HACK()', 'name' => null, 'cost' => '1000.00']]);
        $f = tempnam(sys_get_temp_dir(), 't') . '.xlsx'; file_put_contents($f, $data);
        $rows = Spreadsheet::read($f, 'xlsx');
        $this->assertSame(['SKU', 'Ürün adı', 'Maliyet'], $rows[0]);
        $this->assertSame(['A-1', 'Çay bardağı ğüşiöç', '12.50'], $rows[1]);
        $this->assertSame('1000.00', $rows[2][2]);
    }

    public function testCsvWriteAndReadWithTurkishExcelConventions(): void
    {
        $csv = Spreadsheet::csv([['key' => 'a', 'label' => 'Ad'], ['key' => 'm', 'label' => 'Tutar', 'type' => 'money']], [['a' => '=1+1', 'm' => '12.50']]);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=1+1;12,50", $csv);
        $f = tempnam(sys_get_temp_dir(), 't'); file_put_contents($f, mb_convert_encoding("SKU;Maliyet\nÇ-1;12,50\n", 'Windows-1254', 'UTF-8'));
        $rows = Spreadsheet::read($f, 'csv');
        $this->assertSame(['Ç-1', '12,50'], $rows[1]);
    }

    public function testDates(): void
    {
        $this->assertSame('2026-12-31', Spreadsheet::date('31.12.2026'));
        $this->assertSame('2026-12-31', Spreadsheet::date('2026-12-31 10:00'));
        $this->assertSame('2026-01-01', Spreadsheet::date('46023'));
        $this->assertNull(Spreadsheet::date('31.02.2026'));
    }
}
