<?php
declare(strict_types=1);

namespace Profit360\Modules\Data;

use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;

/** KVKK / veri hakları — yalnız firma sahibi (izin data.manage). Abonelik süresi dolmuş olsa da çalışır (veri hakkı abonelikten bağımsızdır). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'data.manage', 'write_requires_active' => false];
        $r->post('/api/v1/data/export', fn(Request $q) => ['export_id' => ($e = DataService::requestExport((int)Tenant::id(), (int)$q->user['id']))['id']] + $e, $o + ['rate' => ['data_export', 5, 3600]]);
        $r->get('/api/v1/data/exports', fn() => ['data' => array_map([DataService::class, 'present'],
            Database::platform()->all("SELECT * FROM data_exports WHERE company_id=? ORDER BY id DESC LIMIT 20", [Tenant::id()]))], $o);
        $r->get('/api/v1/data/exports/{id}', function (Request $q) {
            $e = Database::platform()->one("SELECT * FROM data_exports WHERE id=? AND company_id=?", [$q->intParam('id'), Tenant::id()]);
            if (!$e) throw \Profit360\Core\Http\HttpError::notFound('Dışa aktarma');
            return DataService::present($e);
        }, $o);
        $r->get('/api/v1/data/exports/{id}/download', function (Request $q) {
            $e = DataService::download((int)Tenant::id(), $q->intParam('id'));
            return Response::download((string)file_get_contents($e['file_path']), 'profit360-veri-' . Tenant::id() . '-' . date('Ymd', strtotime((string)$e['finished_at'])) . '.zip', 'application/zip');
        }, $o);

        $r->post('/api/v1/data/delete-company', function (Request $q) {
            $res = DataService::deleteCompany(Tenant::require(), (int)$q->user['id'], (string)$q->input('confirm_name', ''));
            Session::set('cid', null);
            return $res;
        }, $o + ['rate' => ['delete_company', 5, 3600]]);
    }

    public function boot(): void
    {
        Queue::handle('data.export', fn(array $p) => DataService::runExport((int)$p['export_id']));
        Queue::handle('data.purge_company', fn(array $p) => DataService::purgeCompany((int)$p['company_id']));
        Queue::handle('data.cleanup_exports', fn() => ['removed' => DataService::cleanupExports(Tenant::id())]);
    }

    public function schedule(): array
    {
        return [['40 4', 'data.cleanup_exports', []]];
    }
}
