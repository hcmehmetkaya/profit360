<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Profit360\Core\App;
use Profit360\Modules\Admin\Updater;
use Profit360\Modules\Admin\UpdateError;
use ZipArchive;

/** Panelden güncelleme (KOBIFIX360 akışı): doğrulama, yedekler, bakım, yazım, sonlandırma, geri alma. Geçici bir kök klasörde çalışır. */
final class UpdaterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        App::get();
        $this->root = sys_get_temp_dir() . '/p360upd-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/Lib', 0755, true); mkdir($this->root . '/storage', 0755, true); mkdir($this->root . '/config', 0755, true);
        file_put_contents($this->root . '/VERSION', "0.8.2-staging\n");
        file_put_contents($this->root . '/src/Lib/A.php', "<?php // eski\n");
        file_put_contents($this->root . '/config/config.php', "<?php return ['gizli' => 1];\n");
    }

    protected function tearDown(): void { exec('rm -rf ' . escapeshellarg($this->root)); }

    private function pkg(array $files, string $ver = '0.8.3-staging', string $app = 'profit360', array $tamper = []): string
    {
        $man = ['app' => $app, 'version' => $ver, 'notes' => '## [0.8.3] deneme', 'files' => []];
        foreach ($files as $n => $d) $man['files'][$n] = hash('sha256', $tamper[$n] ?? $d);
        $p = tempnam(sys_get_temp_dir(), 'pk') . '.zip';
        $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $n => $d) $z->addFromString($n, $d);
        $z->addFromString('GUNCELLEME.json', json_encode($man)); $z->close();
        return $p;
    }

    private function expectFail(callable $fn, string $needle): void
    {
        try { $fn(); $this->fail("hata bekleniyordu: $needle"); } catch (UpdateError $e) { $this->assertStringContainsString($needle, $e->getMessage()); }
    }

    public function testRejectsForeignTamperedProtectedAndOlderPackages(): void
    {
        $u = new Updater($this->root);
        $this->expectFail(fn() => $u->stage($this->pkg(['src/Lib/A.php' => 'x'], '0.9.0', 'kobifix360'), false), 'PROFIT360 güncelleme paketi değil');
        $this->expectFail(fn() => $u->stage($this->pkg(['src/Lib/A.php' => 'gerçek'], '0.9.0', 'profit360', ['src/Lib/A.php' => 'başka']), false), 'bozuk ya da değiştirilmiş');
        $this->expectFail(fn() => $u->stage($this->pkg(['config/config.php' => '<?php'], '0.9.0'), false), 'korunan dosya');
        $this->expectFail(fn() => $u->stage($this->pkg(['storage/x.php' => '<?php'], '0.9.0'), false), 'veri klasörü');
        $this->expectFail(fn() => $u->stage($this->pkg(['src/Lib/evil.phar' => 'x'], '0.9.0'), false), 'izin verilmeyen dosya türü');
        $this->expectFail(fn() => $u->stage($this->pkg(['src/Lib/A.php' => 'x'], '0.8.1-staging'), false), 'kurulu sürümden');
        $this->assertNull($u->stagedInfo());
    }

    public function testStageApplyFinalizeRollback(): void
    {
        $u = new Updater($this->root);
        $s = $u->stage($this->pkg(['src/Lib/A.php' => "<?php // yeni\n", 'src/Lib/B.php' => "<?php // eklendi\n", 'VERSION' => "0.8.3-staging\n"]), false);
        $this->assertSame(['0.8.2-staging', '0.8.3-staging', 2, 1], [$s['from'], $s['to'], $s['changed'], $s['new']]);
        $this->assertTrue($s['preflight']['ok']);
        $this->assertSame("<?php // eski\n", file_get_contents($this->root . '/src/Lib/A.php'), 'stage dosyaya dokunmaz');

        $a = $u->apply('test@ornek');
        $this->assertSame([2, 1, 'finalize'], [$a['changed'], $a['new'], $a['next']]);
        $this->assertNotEmpty($a['db_backup']);
        $this->assertNotEmpty(glob($a['db_backup'] . '/*.sql.gz'), 'tüm veritabanları yedeklendi');
        $this->assertFileExists($this->root . '/storage/.maintenance', 'migration bitene kadar bakım açık');
        $this->assertSame("<?php // yeni\n", file_get_contents($this->root . '/src/Lib/A.php'));
        $this->assertSame('0.8.3-staging', $u->current());
        $this->assertSame("<?php return ['gizli' => 1];\n", file_get_contents($this->root . '/config/config.php'));

        $f = $u->finalize($a['id'], 'test@ornek');
        $this->assertSame('tamam', $f['state']);
        $this->assertFileDoesNotExist($this->root . '/storage/.maintenance');
        $this->assertSame('tamam', $u->last()['state']);

        $r = $u->rollback($a['id'], 'test@ornek', false);
        $this->assertSame('geri_alindi', $r['state']);
        $this->assertSame("<?php // eski\n", file_get_contents($this->root . '/src/Lib/A.php'));
        $this->assertFileDoesNotExist($this->root . '/src/Lib/B.php');
        $this->assertSame('0.8.2-staging', $u->current());
        $this->expectFail(fn() => $u->rollback($a['id'], 'x', false), 'zaten geri alınmış');
        $this->assertCount(1, $u->history());
    }
}
