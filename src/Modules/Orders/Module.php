<?php
declare(strict_types=1);

namespace Profit360\Modules\Orders;

use Profit360\Core\Audit;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Spreadsheet;

/** Siparişler (izin `orders.view`; yeniden hesap ve iade düzeltmesi `costs.manage`; dışa aktarma `reports.export`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $view = ['perm' => 'orders.view', 'feature' => 'orders'];
        $manage = ['perm' => 'costs.manage', 'feature' => 'orders'];

        // /orders/export, /orders/{id}'den ÖNCE tanımlanmalı (ilk eşleşen rota kazanır)
        $r->get('/api/v1/orders/export', function (Request $q) {
            $fmt = (string)($q->query['format'] ?? 'xlsx');
            if (!in_array($fmt, ['csv', 'xlsx'], true)) throw HttpError::validation(['format' => 'Biçim csv ya da xlsx olmalı.']);
            $rows = OrderService::exportRows($q->query);
            $name = 'siparisler-' . date('Ymd-His') . '.' . $fmt;
            Audit::log('orders.exported', null, ['format' => $fmt, 'filters' => array_diff_key($q->query, ['format' => 1])]);
            return $fmt === 'csv'
                ? Response::download(Spreadsheet::csv(OrderService::EXPORT_COLUMNS, $rows), $name, 'text/csv; charset=utf-8')
                : Response::download(Spreadsheet::xlsx(OrderService::EXPORT_COLUMNS, $rows, 'Siparişler'), $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }, ['perm' => 'reports.export', 'feature' => 'orders', 'rate' => ['export', 30, 300]]);

        $r->get('/api/v1/orders', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            return OrderService::list($q->query, $page, $per, $off);
        }, $view);

        $r->get('/api/v1/orders/{id}', fn(Request $q) => OrderService::detail($q->intParam('id')), $view);

        $r->post('/api/v1/orders/{id}/recalculate', function (Request $q) {
            $id = $q->intParam('id');
            $res = OrderService::recalculate($id, 'manual');
            Audit::log('order.recalculated', "order:$id", ['calculated' => $res['calculated']]);
            return ['recalculated' => $res['calculated'] > 0] + OrderService::detail($id);
        }, $manage);

        $r->put('/api/v1/orders/{id}/lines/{line_id}', function (Request $q) {
            $id = $q->intParam('id'); $line = $q->intParam('line_id');
            OrderService::correctLine($id, $line, $q->json(), (int)$q->user['id']);
            Audit::log('order.line_corrected', "order_line:$line", array_intersect_key($q->json(), ['returned_qty' => 1, 'return_resellable' => 1, 'reason' => 1]));
            return OrderService::detail($id);
        }, $manage);
    }
}
