<?php
// Yedekleme: php bin/backup.php [--keep=14] [--dir=/yol]
// cron önerisi (her gece 02:30): 30 2 * * * php /yol/bin/backup.php --keep=14 >> /yol/storage/logs/backup.log 2>&1
// Platform veritabanı + TÜM firma veritabanları → storage/backups/<YYYYmmdd-HHMMSS>/<db>.sql.gz + manifest.json
// Yedekleri sunucu dışına da kopyalayın (ör. rclone ile nesne depolama). Geri yükleme: bin/restore.php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Modules\Admin\Backup;

$opt = getopt('', ['keep::', 'dir::']);
$keep = isset($opt['keep']) ? max(1, (int)$opt['keep']) : 14;
$dir = isset($opt['dir']) && $opt['dir'] !== '' ? rtrim((string)$opt['dir'], '/') : null;
try {
    echo date('c') . " yedekleme başladı\n";
    $r = Backup::run(null, $keep, $dir, fn($m) => print($m . "\n"));
    echo "tamam: {$r['dir']} (" . count($r['files']) . " veritabanı)" . ($r['removed'] ? '; silinen eski yedekler: ' . implode(', ', $r['removed']) : '') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'HATA: ' . $e->getMessage() . "\n");
    exit(1);
}
