<?php
// Geri yükleme: php bin/restore.php <yedek.sql.gz> <hedef_veritabanı> [--force]
// Örnek doğrulama (üretime dokunmadan): php bin/restore.php storage/backups/20261130-023000/p360_platform.sql.gz p360_restore_check
// Hedef üretim adlarından biriyse (config db.platform ya da db.tenant_prefix ile başlıyorsa) ya da hedefte tablo varsa
// --force OLMADAN REDDEDİLİR. Üretime dönüşten önce mevcut durumun yedeğini alın ve bakım modunu açın.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Modules\Admin\Backup;

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--force'));
$force = in_array('--force', $argv, true);
if (count($args) !== 2) { fwrite(STDERR, "Kullanım: php bin/restore.php <yedek.sql.gz> <hedef_veritabanı> [--force]\n"); exit(2); }
try {
    $r = Backup::restore($args[0], $args[1], $force);
    echo "tamam: {$r['target']} veritabanına {$r['tables']} tablo yüklendi\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'HATA: ' . $e->getMessage() . "\n");
    exit(1);
}
