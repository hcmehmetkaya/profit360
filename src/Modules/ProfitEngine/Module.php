<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;

/** Kârlılık hesapları her zaman kuyruktan, firma bağlamında çalışır. */
final class Module extends BaseModule
{
    public function boot(): void
    {
        Queue::handle('profit.recalculate_orders', fn(array $p) => (new ProfitService())->recalculateOrders((array)$p['order_ids'], (string)($p['reason'] ?? 'sync')));
        Queue::handle('profit.recalculate_range', fn(array $p) => (new ProfitService())->recalculateRange((string)$p['from'], (string)$p['to'], isset($p['store_id']) ? (int)$p['store_id'] : null, (string)($p['reason'] ?? 'rule_change')));
        Queue::handle('profit.recalculate_product', fn(array $p) => (new ProfitService())->recalculateProduct((int)$p['product_id'], (string)$p['from'], (string)($p['reason'] ?? 'cost_change')));
    }

    public function schedule(): array
    {
        // her gece: tahmini/kesinleşmiş durumların ödeme tarihine göre güncellenmesi (son 60 gün)
        return [['15 3', 'profit.recalculate_range', ['from' => '-60 days', 'to' => 'today', 'reason' => 'nightly']]];
    }
}
