<?php
declare(strict_types=1);

namespace Profit360\Modules\Alerts;

use Profit360\Core\Audit;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;

/** Uyarılar (okuma `dashboard.view`, kural ayarı `alerts.manage`, özellik `alerts`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $view = ['perm' => 'dashboard.view', 'feature' => 'alerts', 'write_requires_active' => false];   // okundu/kapat: kullanıcı durumu, veri değil

        $r->get('/api/v1/alerts', function (Request $q) { [$p, $n, $o] = $q->paging(); return AlertService::list($q->query, $p, $n, $o); }, $view);
        $r->get('/api/v1/alerts/unread-count', fn() => ['unread' => AlertService::unread()], $view);
        $r->post('/api/v1/alerts/read-all', fn() => ['updated' => AlertService::readAll(), 'unread' => 0], $view);
        $r->get('/api/v1/alerts/settings', fn() => ['settings' => AlertSettings::present(AlertSettings::get())], ['perm' => 'dashboard.view', 'feature' => 'alerts']);
        $r->put('/api/v1/alerts/settings', function (Request $q) {
            $s = AlertSettings::update($q->json());
            Audit::log('alerts.settings_updated', null, $s);
            Queue::push('alerts.evaluate', [], null, 'alerts.evaluate.settings:' . Tenant::id());
            return ['settings' => AlertSettings::present($s)];
        }, ['perm' => 'alerts.manage', 'feature' => 'alerts']);
        $r->post('/api/v1/alerts/{id}/read', fn(Request $q) => ['alert' => AlertService::setStatus($q->intParam('id'), 'read'), 'unread' => AlertService::unread()], $view);
        $r->post('/api/v1/alerts/{id}/dismiss', fn(Request $q) => ['alert' => AlertService::setStatus($q->intParam('id'), 'dismissed'), 'unread' => AlertService::unread()], $view);
    }

    public function boot(): void
    {
        Queue::handle('alerts.evaluate', fn() => (new AlertRules())->evaluate());
        Outbox::listen('store.sync_failed.v1', fn(array $p) => AlertRules::onSyncFailed($p));
        // kâr yeniden hesaplandığında uyarıları (tekilleştirilmiş, 2 dk gecikmeli) yeniden değerlendir
        Outbox::listen('profit.recalculated.v1', fn() => Queue::push('alerts.evaluate', [], null, 'alerts.evaluate:' . Tenant::id(), 120));
    }

    public function schedule(): array
    {
        return [['7 *', 'alerts.evaluate', []]];
    }
}
