<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;

/** Excel/CSV aktarım API'si (docs/API.md → "Aktarım"). İzin `imports.manage`, özellik `imports` + işleyicinin kendi izin/özelliği. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'imports.manage', 'feature' => 'imports'];

        $r->get('/api/v1/imports/templates/{kind}', function (Request $q) {
            $h = ImportService::handler($q->param('kind'), $q->membership['role'] ?? null);
            $fmt = (string)($q->query['format'] ?? 'xlsx');
            if (!in_array($fmt, ['xlsx', 'csv'], true)) throw HttpError::validation(['format' => 'Biçim xlsx ya da csv olmalı.']);
            return ImportService::template($h, $fmt);
        }, $o);

        $r->post('/api/v1/imports', fn(Request $q) => ImportService::upload($q->files['file'] ?? null, (string)$q->input('kind', ''), $q->input('store_id'), (int)$q->user['id'], $q->membership['role'] ?? null),
            $o + ['rate' => ['import_upload', 30, 3600]]);

        $r->post('/api/v1/imports/{id}/commit', fn(Request $q) => ['job_id' => ImportService::commit($q->intParam('id'), $q->input('mapping'), $q->input('options', []), (int)$q->user['id'], $q->membership['role'] ?? null)],
            $o + ['rate' => ['import_commit', 60, 3600]]);

        $r->get('/api/v1/imports/{id}', fn(Request $q) => ImportService::present(ImportService::find($q->intParam('id')), true), $o);

        $r->get('/api/v1/imports', function (Request $q) {
            [$page, $per, $off] = $q->paging(100);
            $db = Database::tenant(); $w = '1=1'; $p = [];
            if (!empty($q->query['kind'])) { $w .= ' AND kind=?'; $p[] = (string)$q->query['kind']; }
            $rows = $db->all("SELECT * FROM imports WHERE $w ORDER BY id DESC LIMIT $per OFFSET $off", $p);
            return ['data' => array_map(fn($i) => ImportService::present($i), $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM imports WHERE $w", $p)]];
        }, $o);
    }

    public function boot(): void
    {
        Queue::handle('import.process', fn(array $p) => ImportService::run((int)$p['import_id'], isset($p['user_id']) ? (int)$p['user_id'] : null, (string)($p['role'] ?? 'viewer')));
    }
}
