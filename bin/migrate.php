<?php
// Kullanım: php bin/migrate.php [--status]
// Merkezi veritabanını ve TÜM firma veritabanlarını günceller. Çalıştırmadan önce yedek alın (bin/backup.php).
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use Profit360\Core\Tenant;

$status = in_array('--status', $argv, true);
$pdb = Config::get('db.platform');
if (!$status) Database::server()->exec("CREATE DATABASE IF NOT EXISTS `$pdb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$p = Database::platform();
if ($status) { echo "platform bekleyen: " . implode(', ', Migrator::pending($p, 'platform') ?: ['yok']) . "\n"; }
else foreach (Migrator::run($p, 'platform') as $m) echo "platform  + $m\n";
Tenant::each(function ($c) use ($status) {
    $db = Database::forTenantDb($c['db_name']);
    if ($status) { echo "firma {$c['id']} bekleyen: " . implode(', ', Migrator::pending($db, 'tenant') ?: ['yok']) . "\n"; return; }
    foreach (Migrator::run($db, 'tenant') as $m) echo "firma {$c['id']}  + $m\n";
});
echo "tamam\n";
