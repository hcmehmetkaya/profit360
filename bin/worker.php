<?php
// cron: * * * * * php /yol/bin/worker.php   (en fazla ~55 sn çalışır, üst üste binmez)
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Config;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Mailer;
use Profit360\Core\Tenant;

$lock = fopen(Config::get('storage') . '/cache/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // önceki cron çalışması sürüyor: üst üste binme
$max = (int)($argv[1] ?? 55);
$id = gethostname() . ':' . getmypid();
$start = time();
Queue::recoverStale();
while (time() - $start < $max) {
    $did = false;
    for ($i = 0; $i < 20 && Queue::work($id); $i++) $did = true;
    Mailer::flush(20);
    // olay dağıtımı (firma bazlı)
    Tenant::each(function () use (&$did) { if (Outbox::dispatch(100) > 0) $did = true; });
    if (!$did) sleep(2);
}
