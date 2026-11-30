<?php
declare(strict_types=1);

namespace Profit360\Modules\Stores;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Security\RateLimiter;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\SyncService;

/** Mağazalar ve senkronizasyon API'si (docs/API.md → "Mağazalar ve senkronizasyon"). Okuma `dashboard.view`, yazma `stores.manage`. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $read = ['perm' => 'dashboard.view', 'feature' => null];
        $write = ['perm' => 'stores.manage', 'feature' => null];

        $r->get('/api/v1/stores', fn() => ['data' => array_map([StoreService::class, 'present'],
            Database::tenant()->all("SELECT * FROM stores WHERE deleted_at IS NULL ORDER BY id"))], $read);

        $r->post('/api/v1/stores', fn(Request $q) => ['store' => StoreService::create($q->json(), (int)$q->user['id'])] + ['ok' => true],
            $write + ['rate' => ['store_create', 20, 3600]]);

        $r->put('/api/v1/stores/{id}', fn(Request $q) => ['store' => StoreService::update($q->intParam('id'), $q->json())], $write + ['rate' => ['store_update', 60, 3600]]);

        $r->delete('/api/v1/stores/{id}', function (Request $q) { StoreService::delete($q->intParam('id')); return ['ok' => true]; }, $write);

        $r->post('/api/v1/stores/{id}/test', function (Request $q) {
            $s = StoreService::find($q->intParam('id'));
            $res = StoreService::test($s['marketplace'], Crypto::decryptJson($s['credentials_enc']), (bool)$s['is_test_env'], 'store:' . Tenant::id() . ':' . $s['id']);
            if ($res['ok'] && $s['status'] === 'auth_failed')
                Database::tenant()->q("UPDATE stores SET status='active', last_error=NULL, consecutive_failures=0, updated_at=NOW() WHERE id=?", [$s['id']]);
            return ['ok' => (bool)$res['ok'], 'message' => $res['message']];
        }, $write + ['rate' => ['store_test', 30, 3600]]);

        $r->post('/api/v1/stores/{id}/sync', function (Request $q) {
            $s = StoreService::find($q->intParam('id'));
            $kind = (string)$q->input('kind', 'full');
            if (!in_array($kind, SyncService::KINDS, true)) throw HttpError::validation(['kind' => 'Geçersiz senkronizasyon türü (full, orders, finance).']);
            if ($s['marketplace'] === 'manual') throw HttpError::validation(['store' => 'Bu mağaza yalnız Excel/CSV aktarımıyla beslenir.']);
            if ($s['status'] === 'paused') throw HttpError::validation(['store' => 'Mağaza duraklatılmış. Önce etkinleştirin.']);
            RateLimiter::hit('store_sync|' . Tenant::id() . '|' . $s['id'], 6, 900);   // mağaza başına manuel senkronizasyon sınırı
            $job = SyncService::enqueue((int)$s['id'], $kind, 'manual');
            Audit::log('store.sync_requested', 'store:' . $s['id'], ['kind' => $kind]);
            return ['job_id' => $job];
        }, $write + ['rate' => ['store_sync', 30, 3600]]);

        $r->get('/api/v1/stores/{id}/sync-runs', function (Request $q) {
            $s = StoreService::find($q->intParam('id'));
            $rows = Database::tenant()->all("SELECT id, kind, trigger_type, status, stats, error, window_from, window_to, started_at, finished_at FROM sync_runs WHERE store_id=? ORDER BY id DESC LIMIT 50", [$s['id']]);
            return ['data' => array_map(fn($x) => ['id' => (int)$x['id'], 'kind' => $x['kind'], 'trigger_type' => $x['trigger_type'], 'status' => $x['status'],
                'stats' => json_decode((string)$x['stats'], true) ?: [], 'error' => $x['error'], 'window_from' => $x['window_from'], 'window_to' => $x['window_to'],
                'started_at' => $x['started_at'], 'finished_at' => $x['finished_at']], $rows)];
        }, $read);

        $r->get('/api/v1/sync/status', function () {
            $db = Database::tenant();
            $jobs = Database::platform()->all("SELECT id, type, status, payload, run_at, attempts, created_at FROM jobs WHERE company_id=? AND type IN ('marketplace.sync','marketplace.sync_all') AND status IN ('queued','running') ORDER BY run_at", [Tenant::id()]);
            $queue = array_map(function ($j) { $p = json_decode((string)$j['payload'], true) ?: [];
                return ['id' => (int)$j['id'], 'type' => $j['type'], 'status' => $j['status'], 'store_id' => isset($p['store_id']) ? (int)$p['store_id'] : null, 'kind' => $p['kind'] ?? null,
                    'trigger' => $p['trigger'] ?? null, 'run_at' => $j['run_at'], 'attempts' => (int)$j['attempts']]; }, $jobs);
            $busy = []; foreach ($queue as $j) if ($j['store_id']) $busy[$j['store_id']] = $j['status'];
            $stores = [];
            foreach ($db->all("SELECT s.id, s.name, s.marketplace, s.status, s.last_sync_at, s.last_success_at, s.last_error, s.consecutive_failures,
                    (SELECT COUNT(*) FROM orders o WHERE o.store_id=s.id) orders_count,
                    (SELECT COUNT(*) FROM fin_transactions f WHERE f.store_id=s.id AND f.needs_review=1 AND f.reviewed_at IS NULL) review_count
                    FROM stores s WHERE s.deleted_at IS NULL ORDER BY s.id") as $s) {
                $run = $db->one("SELECT id, kind, status, stats, started_at, finished_at FROM sync_runs WHERE store_id=? ORDER BY id DESC LIMIT 1", [$s['id']]);
                $stores[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'marketplace' => $s['marketplace'], 'status' => $s['status'], 'last_sync_at' => $s['last_sync_at'],
                    'last_success_at' => $s['last_success_at'], 'last_error' => $s['last_error'], 'consecutive_failures' => (int)$s['consecutive_failures'],
                    'orders_count' => (int)$s['orders_count'], 'needs_review_count' => (int)$s['review_count'], 'queued' => $busy[(int)$s['id']] ?? null,
                    'last_run' => $run ? ['id' => (int)$run['id'], 'kind' => $run['kind'], 'status' => $run['status'], 'stats' => json_decode((string)$run['stats'], true) ?: [],
                        'started_at' => $run['started_at'], 'finished_at' => $run['finished_at']] : null];
            }
            return ['stores' => $stores, 'queue' => $queue];
        }, $read);
    }
}
