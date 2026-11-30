<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Modules\Imports\ImportRegistry;
use Profit360\Modules\Marketplace\Import\OrdersImportHandler;
use Profit360\Modules\Marketplace\Import\TransactionsImportHandler;

/** Pazaryeri adaptörleri, normalize veri aktarımı (IngestService) ve senkronizasyon işleri. Mağaza API'si: Stores modülü. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $r->get('/api/v1/marketplaces', fn() => ['data' => MarketplaceRegistry::list()], ['perm' => 'dashboard.view', 'feature' => null]);
    }

    public function boot(): void
    {
        Queue::handle('marketplace.sync', fn(array $p) => (new SyncService())->run((int)$p['store_id'], (string)($p['kind'] ?? 'full'), (string)($p['trigger'] ?? 'schedule'),
            isset($p['run_id']) ? (int)$p['run_id'] : null));
        Queue::handle('marketplace.sync_all', fn() => (new SyncService())->scheduleAll());
        ImportRegistry::register(new OrdersImportHandler());
        ImportRegistry::register(new TransactionsImportHandler());
    }

    public function schedule(): array
    {
        // aktif mağazalar 30 dakikada bir (firma başına tek iş; mağaza işleri ayrı ayrı kuyruğa girer)
        return [['*/30 *', 'marketplace.sync_all', ['trigger' => 'schedule']]];
    }
}
