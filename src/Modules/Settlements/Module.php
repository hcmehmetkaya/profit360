<?php
declare(strict_types=1);

namespace Profit360\Modules\Settlements;

use Profit360\Core\Auth\Permissions;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;
use Profit360\Modules\Reports\Filters;

/** Hakediş ve mutabakat merkezi (özellik `settlements`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'settlements.view', 'feature' => 'settlements'];

        $r->get('/api/v1/settlements/summary', fn(Request $q) => SettlementService::summary(Filters::fromInput($q->query)), $o);

        $r->get('/api/v1/settlements/transactions', function (Request $q) {
            [$page, $per] = $q->paging();
            return SettlementService::transactions($q->query, $page, $per);
        }, $o);

        $r->get('/api/v1/settlements/payouts', function (Request $q) {
            [$page, $per] = $q->paging();
            return SettlementService::payouts($q->query, $page, $per);
        }, $o);

        $r->get('/api/v1/settlements/desi-check', fn(Request $q) => DesiCheckService::run(Filters::fromInput($q->query)), $o);

        $r->get('/api/v1/settlements/review', function (Request $q) {
            [$page, $per] = $q->paging();
            return SettlementService::reviewQueue($q->query, $page, $per);
        }, $o);

        // inceleme kararı veri değiştirir: hakediş görüntüleme + maliyet/finans düzenleme yetkisi (izleyici rolü karar veremez)
        $r->post('/api/v1/settlements/transactions/{id}/review', function (Request $q) {
            if (!Permissions::has($q->membership['role'] ?? null, 'settlements.review')) throw HttpError::forbidden('İnceleme kararı için hakediş inceleme yetkisi gerekir.');
            return SettlementService::review($q->intParam('id'), $q->json(), isset($q->user['id']) ? (int)$q->user['id'] : null);
        }, $o);
    }

    public function boot(): void
    {
        Queue::handle('settlements.match_payouts', fn() => SettlementService::matchPayouts());
        // yeni veri geldikten sonra eşleştirme (aynı firma için kuyrukta tek iş)
        Outbox::listen('order.imported.v1', function () {
            Queue::push('settlements.match_payouts', [], null, 'settlements.match:' . Tenant::id(), 60);
        });
    }

    public function schedule(): array
    {
        return [['5 */2', 'settlements.match_payouts', []]];
    }
}
