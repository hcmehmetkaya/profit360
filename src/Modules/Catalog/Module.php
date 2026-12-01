<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Permissions;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Modules\Catalog\Imports\CostImportHandler;
use Profit360\Modules\Catalog\Imports\ProductImportHandler;
use Profit360\Modules\Imports\ImportRegistry;

/** Ürünler ve maliyet (okuma `products.view`, yazma `costs.manage`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $view = ['perm' => 'products.view', 'feature' => 'products'];
        $costView = ['perm' => 'products.view', 'feature' => 'costs'];
        $write = ['perm' => 'costs.manage', 'feature' => 'products'];
        $costWrite = ['perm' => 'costs.manage', 'feature' => 'costs'];
        $perms = fn(Request $q) => Permissions::forRole((string)($q->membership['role'] ?? ''));

        $r->get('/api/v1/products', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            return ProductService::list($q->query, $page, $per, $off);
        }, $view);

        $r->post('/api/v1/products', function (Request $q) {
            $id = ProductService::create($q->json());
            Audit::log('product.created', "product:$id");
            return ProductService::detail($id);
        }, $write);

        $r->get('/api/v1/products/{id}', fn(Request $q) => ProductService::detail($q->intParam('id')), $view);

        $r->put('/api/v1/products/{id}', function (Request $q) {
            $id = $q->intParam('id');
            ProductService::update($id, $q->json(), (int)$q->user['id']);
            return ProductService::detail($id);
        }, $write);

        $r->get('/api/v1/products/{id}/costs', fn(Request $q) => CostApi::history($q->intParam('id')), $costView);

        $r->post('/api/v1/products/{id}/costs', fn(Request $q) => CostApi::add($q->intParam('id'), $q->json(), (int)$q->user['id'], $perms($q)), $costWrite);

        $r->post('/api/v1/costs/bulk', fn(Request $q) => CostApi::bulk($q->json(), (int)$q->user['id'], $perms($q)), $costWrite);

        $r->post('/api/v1/costs/percent', fn(Request $q) => CostApi::percent($q->json(), (int)$q->user['id'], $perms($q)), $costWrite);

        $r->get('/api/v1/costs/missing', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            return CostApi::missing($q->query, $page, $per, $off);
        }, $costView);

        $r->get('/api/v1/costs/missing/template', fn(Request $q) => CostApi::missingTemplate(($q->query['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx'), $costView);

        $r->get('/api/v1/costs/changes', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            return CostApi::changes($q->query, $page, $per, $off);
        }, $costView);
    }

    public function boot(): void
    {
        ImportRegistry::register(new CostImportHandler());
        ImportRegistry::register(new ProductImportHandler());
        Queue::handle('catalog.refresh_current_cost', fn() => CostService::refreshAllCurrentCosts());
    }

    public function schedule(): array
    {
        // gelecek tarihli maliyet sürümleri: günün başında current_cost'a yansıt
        return [['2 0', 'catalog.refresh_current_cost', []]];
    }
}
