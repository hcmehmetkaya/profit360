<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Modules\Admin\Backup;

/** Yedek → farklı adlı veritabanına geri yükleme → içerik doğrulaması; üretim adına --force olmadan yükleme reddi; saklama. */
final class BackupTest extends ApiTestCase
{
    public function testBackupAndRestoreIntoSeparateDatabase(): void
    {
        if (!trim((string)shell_exec('command -v mysqldump'))) $this->markTestSkipped('mysqldump yok');
        $s = $this->browser();
        $j = $this->register($s, 'backup@test.test', 'Yedek Firma');
        $this->inTenant($j['company_id'], fn($db) => $db->insert('products', ['sku' => 'BK-1', 'name' => 'Yedeklenen ürün', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]));
        $px = getenv('P360_TEST_PREFIX') ?: 'p360_test_';
        $tenantDb = (string)Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$j['company_id']]);
        $base = sys_get_temp_dir() . '/p360-backup-test-' . bin2hex(random_bytes(4));
        $target = $px . 'restorechk';
        try {
            $r = Backup::run([Config::get('db.platform'), $tenantDb], 2, $base);
            $this->assertCount(2, $r['files']);
            $this->assertFileExists("{$r['dir']}/manifest.json");
            $tenantFile = "{$r['dir']}/$tenantDb.sql.gz";
            $this->assertFileExists($tenantFile);

            // üretim adlarına (platform / firma öneki) --force olmadan yüklenmez
            try { Backup::restore($tenantFile, (string)Config::get('db.platform')); $this->fail('platform adına yüklenmemeli'); } catch (\RuntimeException $e) { $this->assertStringContainsString('--force', $e->getMessage()); }
            try { Backup::restore($tenantFile, $tenantDb); $this->fail('firma adına yüklenmemeli'); } catch (\RuntimeException $e) { $this->assertStringContainsString('--force', $e->getMessage()); }

            $res = Backup::restore($tenantFile, $target);
            $this->assertGreaterThan(10, $res['tables']);
            $this->assertSame('BK-1', Database::forTenantDb($target)->val("SELECT sku FROM products"));
            $this->assertSame((int)Database::forTenantDb($tenantDb)->val("SELECT COUNT(*) FROM schema_migrations"), (int)Database::forTenantDb($target)->val("SELECT COUNT(*) FROM schema_migrations"));
            // kaynak dokunulmadı
            $this->assertSame('BK-1', Database::forTenantDb($tenantDb)->val("SELECT sku FROM products"));
            // dolu hedefe --force olmadan tekrar yüklenmez
            try { Backup::restore($tenantFile, $target); $this->fail('dolu hedef'); } catch (\RuntimeException $e) { $this->assertStringContainsString('boş değil', $e->getMessage()); }
            // bozuk dosya: manifest sha256 uyuşmaz
            file_put_contents($tenantFile, 'bozuk', FILE_APPEND);
            try { Backup::restore($tenantFile, $px . 'restorechk2'); $this->fail('bozuk dosya'); } catch (\RuntimeException $e) { $this->assertStringContainsString('sha256', $e->getMessage()); }

            // saklama: en yeni 2 klasör kalır
            Backup::run([$tenantDb], 2, $base); sleep(1); Backup::run([$tenantDb], 2, $base);
            $this->assertCount(2, glob("$base/*", GLOB_ONLYDIR));
        } finally {
            Database::server()->exec("DROP DATABASE IF EXISTS `$target`");
            Database::server()->exec("DROP DATABASE IF EXISTS `{$px}restorechk2`");
            Database::reset();
            foreach (glob("$base/*/*") ?: [] as $f) @unlink($f);
            foreach (glob("$base/*") ?: [] as $d) @rmdir($d);
            @rmdir($base);
        }
    }
}
