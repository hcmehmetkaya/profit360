<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\FeatureFlags;

/** Güncelleme sırasında konan dosya bayrağı (storage/.maintenance): API 503, giriş uçları açık; bayrak kalkınca normal. */
final class MaintenanceFlagTest extends ApiTestCase
{
    public function testFileFlagPutsApiInMaintenance(): void
    {
        $s = $this->browser();
        $this->register($s, 'bakim@test.test', 'Bakım');
        $f = FeatureFlags::maintenanceFile();
        file_put_contents($f, 'test');
        try {
            [$st, $j] = $this->call($s, 'GET', '/api/v1/dashboard/summary');
            $this->assertSame(503, $st);
            $this->assertSame('maintenance', $j['error']['code']);
            [$st2] = $this->call($s, 'GET', '/api/v1/auth/csrf');
            $this->assertSame(200, $st2);
        } finally { @unlink($f); }
        [$st3] = $this->call($s, 'GET', '/api/v1/dashboard/summary');
        $this->assertSame(200, $st3);
    }
}
