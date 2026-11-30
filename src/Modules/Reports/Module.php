<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;

/** Raporlar: tek rapor motoru (ReportEngine) + tanım kaydı (ReportRegistry) + dışa aktarma (ExportService). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $view = ['perm' => 'reports.view', 'feature' => 'reports_basic'];
        $export = ['perm' => 'reports.export', 'feature' => 'reports_basic'];

        $r->get('/api/v1/reports', fn() => ['data' => ReportEngine::catalog()], $view);

        $r->get('/api/v1/reports/{key}', function (Request $q) {
            $def = ReportEngine::definition($q->param('key'));
            ReportEngine::assertAllowed($def);
            $f = Filters::fromInput($q->query);
            $res = ReportEngine::run($def['key'], $f, ReportEngine::options($def, $q->query));
            ReportEngine::markViewed();
            return ReportEngine::present($res);
        }, $view);

        // dışa aktarma okuma işlemidir: abonelik süresi dolmuş (salt okunur) firma da verisini dışa aktarabilir
        $r->post('/api/v1/reports/{key}/export', function (Request $q) {
            $body = $q->json();
            $format = ExportService::validateFormat($body['format'] ?? '');
            $input = (array)($body['filters'] ?? []);
            foreach (['granularity', 'compare_from', 'compare_to', 'sort', 'dir'] as $k) if (isset($body[$k]) && !isset($input[$k])) $input[$k] = $body[$k];
            return ExportService::export($q->param('key'), $format, $input, isset($q->user['id']) ? (int)$q->user['id'] : null);
        }, $export + ['write_requires_active' => false, 'rate' => ['report_export', 60, 3600]]);

        $r->get('/api/v1/exports/{id}', fn(Request $q) => ExportService::status($q->intParam('id')), $export);
        $r->get('/api/v1/exports/{id}/download', fn(Request $q) => ExportService::download($q->intParam('id')), $export);
    }

    public function boot(): void
    {
        Queue::handle('reports.export', fn(array $p) => ExportService::process((int)$p['export_id']));
        Queue::handle('reports.cleanup_exports', fn() => ExportService::cleanup());
    }

    public function schedule(): array
    {
        return [['40 *', 'reports.cleanup_exports', []]];
    }
}
