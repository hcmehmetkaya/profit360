<?php
declare(strict_types=1);

namespace Profit360\Modules\Dashboard;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Modules\Reports\Filters;
use Profit360\Modules\Reports\ReportEngine;

/** Genel bakış (docs/API.md "Genel bakış"). Ortak filtreler: date_from/date_to (varsayılan son 30 gün), store_id, marketplace, category, brand, product_id. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'dashboard.view', 'feature' => 'profit'];

        $r->get('/api/v1/dashboard/summary', function (Request $q) {
            $res = DashboardService::summary(Filters::fromInput($q->query));
            ReportEngine::markViewed();
            return $res;
        }, $o);

        $r->get('/api/v1/dashboard/timeseries', fn(Request $q) => DashboardService::timeseries(Filters::fromInput($q->query), (string)($q->query['metric'] ?? 'sales_profit'),
            (string)($q->query['granularity'] ?? 'day')), $o);

        $r->get('/api/v1/dashboard/breakdown', fn(Request $q) => DashboardService::breakdown(Filters::fromInput($q->query), (string)($q->query['by'] ?? 'marketplace')), $o);

        $r->get('/api/v1/dashboard/top-products', fn(Request $q) => DashboardService::topProducts(Filters::fromInput($q->query), (string)($q->query['type'] ?? 'profit'),
            (int)($q->query['limit'] ?? 10)), $o);

        $r->get('/api/v1/dashboard/coverage', fn(Request $q) => DashboardService::coverage(Filters::fromInput($q->query)), $o);

        $r->get('/api/v1/dashboard/monthly', fn(Request $q) => DashboardService::monthly(Filters::fromInput($q->query)), $o);

        $r->get('/api/v1/dashboard/payout-calendar', function (Request $q) {
            $in = $q->query;
            $in['date_from'] = $in['from'] ?? $in['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
            $in['date_to'] = $in['to'] ?? $in['date_to'] ?? date('Y-m-d', strtotime('+30 days'));
            return DashboardService::payoutCalendar(Filters::fromInput($in));
        }, $o);

        $r->get('/api/v1/dashboard/actions', fn() => DashboardService::actions(), $o);
    }
}
