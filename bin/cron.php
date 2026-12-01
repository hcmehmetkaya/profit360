<?php
// cron: * * * * * php /yol/bin/cron.php   — zamanlanmış işleri kuyruğa koyar (işleri worker çalıştırır).
// Modül schedule() biçimi: ['dakika saat', 'iş türü', payload] ; '*' joker; '*/15' adım.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\App;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

if (is_file(\Profit360\Core\FeatureFlags::maintenanceFile())) exit(0);   // güncelleme sürüyor
@file_put_contents(\Profit360\Core\Config::get('storage') . '/cache/cron.heartbeat', (string)time());
$now = time(); [$min, $hour] = [(int)date('i', $now), (int)date('G', $now)];
$match = function (string $expr, int $v): bool {
    if ($expr === '*') return true;
    if (str_starts_with($expr, '*/')) return $v % max(1, (int)substr($expr, 2)) === 0;
    return in_array($v, array_map('intval', explode(',', $expr)), true);
};
$resolve = fn($v) => is_string($v) && preg_match('/^(today|[+-]\d+ (days?|hours?))$/', $v) ? date('Y-m-d', strtotime($v)) : $v;
$jobs = [];
foreach (App::get()->modules as $m) foreach ($m->schedule() as [$cron, $type, $payload]) {
    [$cm, $ch] = explode(' ', $cron);
    if ($match($cm, $min) && $match($ch, $hour)) $jobs[] = [$type, array_map($resolve, $payload)];
}
// platform geneli işler
if ($min % 10 === 0) Queue::push('billing.housekeeping', [], null, 'billing.housekeeping');
Queue::push('mail.flush', [], null, 'mail.flush');
if (!$jobs) exit;
Tenant::each(function ($c) use ($jobs) {
    foreach ($jobs as [$type, $payload]) Queue::push($type, $payload, (int)$c['id'], $type . ':' . $c['id'] . ':' . date('YmdHi'));
});
