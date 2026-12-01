<?php
// cron: * * * * * php /yol/bin/worker.php   (en fazla ~55 sn çalışır, üst üste binmez)
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Config;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Mailer;
use Profit360\Core\Tenant;

if (is_file(\Profit360\Core\FeatureFlags::maintenanceFile())) exit(0);   // güncelleme sürüyor: iş alma
$lock = fopen(Config::get('storage') . '/cache/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // önceki cron çalışması sürüyor: üst üste binme
$max = (int)($argv[1] ?? 55);
$id = gethostname() . ':' . getmypid();
$start = time();
Queue::recoverStale();
$beat = Config::get('storage') . '/cache/worker.heartbeat';
while (time() - $start < $max) {
    @file_put_contents($beat, (string)time());
    if (is_file(\Profit360\Core\FeatureFlags::maintenanceFile())) break;
    $did = false;
    for ($i = 0; $i < 20 && Queue::work($id); $i++) $did = true;
    Mailer::flush(20);
    // olay dağıtımı (firma bazlı)
    Tenant::each(function () use (&$did) { if (Outbox::dispatch(100) > 0) $did = true; });
    if (!$did) sleep(2);
}
