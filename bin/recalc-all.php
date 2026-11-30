<?php
// Tüm firmaların tüm siparişlerini kârlılık motorunun güncel sürümüyle yeniden hesaplamak üzere kuyruğa alır (worker işler).
// Girdisi ve motor sürümü değişmeyen siparişler yeniden yazılmaz (input_hash). update.sh her güncellemede çağırır.
//   php bin/recalc-all.php [firma-kodu]
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

$only = $argv[1] ?? null; $n = 0;
Tenant::each(function ($c) use ($only, &$n) {
    if ($only && $c['slug'] !== $only) return;
    Queue::push('profit.recalculate_range', ['from' => '2000-01-01', 'to' => date('Y-m-d'), 'reason' => 'engine_update'], (int)$c['id'], 'recalc-all:' . $c['id']);
    $n++;
});
echo "Yeniden hesap kuyruğa alındı: $n firma (\u{2192} worker birkaç dakika içinde işler)\n";
