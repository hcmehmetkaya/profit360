<?php
declare(strict_types=1);

namespace Profit360\Modules\Buybox;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;

/** Buybox takibi (izin `pricing.use`, özellik `pricing`). Trendyol'dan yalnız okur. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'pricing.use', 'feature' => 'pricing'];
        $r->get('/api/v1/buybox', fn(Request $q) => BuyboxService::list($q->query['store_id'] ?? null), $o + ['write_requires_active' => false]);
        $r->post('/api/v1/buybox/refresh', fn(Request $q) => BuyboxService::enqueue(($s = $q->input('store_id')) !== null && $s !== '' ? (int)$s : null), $o);
        $r->get('/api/v1/buybox/quote', fn(Request $q) => BuyboxService::quote($q->query['store_id'] ?? null, (string)($q->query['barcode'] ?? ''), $q->query['price'] ?? null),
            $o + ['write_requires_active' => false]);
    }

    public function boot(): void
    {
        Queue::handle('buybox.refresh', fn(array $p) => BuyboxService::refresh((int)$p['store_id']));
        Queue::handle('buybox.refresh_all', function () {
            foreach (\Profit360\Core\Db\Database::tenant()->all("SELECT id FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL AND status='active'") as $s)
                Queue::push('buybox.refresh', ['store_id' => (int)$s['id']], \Profit360\Core\Tenant::id(), 'buybox:' . \Profit360\Core\Tenant::id() . ':' . $s['id']);
        });
    }

    public function schedule(): array
    {
        return [['20 */3', 'buybox.refresh_all', []]];
    }
}
