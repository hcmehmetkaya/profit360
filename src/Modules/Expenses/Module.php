<?php
declare(strict_types=1);

namespace Profit360\Modules\Expenses;

use Profit360\Core\Audit;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Modules\Expenses\Imports\AdSpendImportHandler;
use Profit360\Modules\Expenses\Imports\ExpenseImportHandler;
use Profit360\Modules\Imports\ImportRegistry;

/** Giderler (izin `expenses.manage`, okuma `reports.view`, özellik `expenses`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $read = ['perm' => 'reports.view', 'feature' => 'expenses'];
        $write = ['perm' => 'expenses.manage', 'feature' => 'expenses'];

        $r->get('/api/v1/expense-categories', fn() => ExpenseService::categories(), $read);

        $r->get('/api/v1/expenses', function (Request $q) { [$p, $n, $o] = $q->paging(); return ExpenseService::list($q->query, $p, $n, $o); }, $read);
        $r->post('/api/v1/expenses', function (Request $q) {
            $id = ExpenseService::create($q->json(), (int)$q->user['id']);
            Audit::log('expense.created', "expense:$id");
            return ['expense' => ExpenseService::present(ExpenseService::find($id))];
        }, $write);
        $r->put('/api/v1/expenses/{id}', function (Request $q) {
            $id = $q->intParam('id');
            ExpenseService::update($id, $q->json(), (int)$q->user['id']);
            return ['expense' => ExpenseService::present(ExpenseService::find($id))];
        }, $write);
        $r->delete('/api/v1/expenses/{id}', function (Request $q) {
            $id = $q->intParam('id');
            ExpenseService::delete($id, (int)$q->user['id']);
            Audit::log('expense.deleted', "expense:$id");
            return ['ok' => true];
        }, $write);

        $r->get('/api/v1/ad-spends', function (Request $q) { [$p, $n, $o] = $q->paging(); return ExpenseService::listAds($q->query, $p, $n, $o); }, $read);
        $r->post('/api/v1/ad-spends', function (Request $q) {
            $id = ExpenseService::createAd($q->json());
            Audit::log('ad_spend.created', "ad_spend:$id");
            $a = ExpenseService::findAd($id);
            return ['ad_spend' => ExpenseService::presentAd($a), 'recalculation' => $a['store_id'] === null ? 'not_needed' : 'queued'];
        }, $write);
        $r->put('/api/v1/ad-spends/{id}', function (Request $q) {
            $id = $q->intParam('id');
            ExpenseService::updateAd($id, $q->json(), (int)$q->user['id']);
            return ['ad_spend' => ExpenseService::presentAd(ExpenseService::findAd($id))];
        }, $write);
        $r->delete('/api/v1/ad-spends/{id}', function (Request $q) {
            $id = $q->intParam('id');
            ExpenseService::deleteAd($id, (int)$q->user['id']);
            Audit::log('ad_spend.deleted', "ad_spend:$id");
            return ['ok' => true];
        }, $write);
    }

    public function boot(): void
    {
        ImportRegistry::register(new ExpenseImportHandler());
        ImportRegistry::register(new AdSpendImportHandler());
        Queue::handle('expenses.generate_recurring', fn() => ExpenseService::generateRecurring());
    }

    public function schedule(): array
    {
        return [['5 1', 'expenses.generate_recurring', []]];
    }
}
