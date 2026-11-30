<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Db;
use Profit360\Modules\Expenses\ExpenseService;
use Profit360\Modules\ProfitEngine\ProfitService;

/** Genel giderler (KDV hariç, mağaza kapsamı, aylık tekrar), reklam harcaması → ilgili gün yeniden hesap. */
final class ExpensesTest extends ApiTestCase
{
    use SeedsCommerce;

    public function testExpenseCrudStoreScopingAndPlanFeature(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'exp1@test.test', 'Gider 1');
        $sid = $this->inTenant($c['company_id'], fn(Db $db) => $this->seedStore($db));
        [$st, $cats] = $this->call($s, 'GET', '/api/v1/expense-categories');
        $this->assertSame(200, $st);
        $kira = array_column($cats['data'], 'id', 'name')['Kira'];

        [$st, $j] = $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => $kira, 'description' => 'Depo kirası', 'expense_date' => '2026-10-01', 'amount' => '1.234,56', 'vat_pct' => '20', 'store_id' => $sid]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $e = $j['expense'];
        $this->assertSame('1234.56', $e['amount']);
        $this->assertSame('246.91', $e['vat_amount']);
        $this->assertSame('20.00', $e['vat_pct']);
        $this->assertSame('TY Mağaza', $e['store_name']);

        [$st, $err] = $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => $kira, 'description' => 'x', 'expense_date' => '2026-10-01', 'amount' => '10', 'store_id' => 9999]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('store_id', $err['error']['fields']);
        [$st, $err] = $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => 999, 'description' => '', 'expense_date' => '2026-02-30', 'amount' => '0']);
        $this->assertSame(422, $st);
        $this->assertEqualsCanonicalizing(['category_id', 'description', 'expense_date', 'amount'], array_keys($err['error']['fields']));

        $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => $kira, 'description' => 'Genel kira', 'expense_date' => '2026-10-05', 'amount' => '100']);
        [, $l] = $this->call($s, 'GET', '/api/v1/expenses', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']);
        $this->assertSame(2, $l['meta']['total']);
        $this->assertSame('1334.56', $l['meta']['totals']['amount']);
        [, $l] = $this->call($s, 'GET', '/api/v1/expenses', ['store_id' => (string)$sid]);
        $this->assertSame(1, $l['meta']['total']);
        [, $l] = $this->call($s, 'GET', '/api/v1/expenses', ['store_id' => (string)$sid, 'include_company_wide' => '1']);
        $this->assertSame(2, $l['meta']['total']);

        [$st, $u] = $this->call($s, 'PUT', '/api/v1/expenses/' . $e['id'], ['amount' => '1500', 'store_id' => null]);
        $this->assertSame(200, $st);
        $this->assertSame('1500.00', $u['expense']['amount']);
        $this->assertNull($u['expense']['store_id']);
        [$st] = $this->call($s, 'DELETE', '/api/v1/expenses/' . $e['id']);
        $this->assertSame(200, $st);
        [$st] = $this->call($s, 'GET', '/api/v1/expenses');
        [, $l] = $this->call($s, 'GET', '/api/v1/expenses');
        $this->assertSame(1, $l['meta']['total']);
        [$st] = $this->call($s, 'PUT', '/api/v1/expenses/' . $e['id'], ['amount' => '1']);
        $this->assertSame(404, $st, 'silinmiş gider');

        $v = $this->inviteUser($s, 'viewer@exp1.test', 'viewer');
        [$st] = $this->call($v, 'GET', '/api/v1/expenses');
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'POST', '/api/v1/expenses', ['category_id' => $kira, 'description' => 'x', 'expense_date' => '2026-10-01', 'amount' => '1']);
        $this->assertSame(403, $st);

        $this->setPlan($c['company_id'], 'start');
        [$st, $err] = $this->call($s, 'GET', '/api/v1/expenses');
        $this->assertSame(402, $st);
        $this->assertSame('expenses', $err['error']['feature']);
    }

    public function testMonthlyRecurringIsIdempotentAndClampsMonthEnd(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'exp2@test.test', 'Gider 2');
        $this->inTenant($c['company_id'], function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $pid = $db->insert('expenses', ['category_id' => 1, 'description' => 'Muhasebe', 'expense_date' => '2026-01-31', 'amount' => 500000, 'vat_bp' => 2000, 'recurring' => 'monthly', 'created_at' => $now, 'updated_at' => $now]);
            $this->assertSame(['created' => 3], ExpenseService::generateRecurring(null, '2026-04-30'));
            $this->assertSame(['created' => 0], ExpenseService::generateRecurring(null, '2026-04-30'), 'ikinci çalıştırma mükerrer üretmez');
            $dates = array_column($db->all("SELECT expense_date FROM expenses WHERE recurring_parent_id=? ORDER BY expense_date", [$pid]), 'expense_date');
            $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], $dates);
            // kullanıcı bir ayı silerse yeniden üretilmez
            $db->q("UPDATE expenses SET deleted_at=NOW() WHERE recurring_parent_id=? AND expense_date='2026-03-31'", [$pid]);
            $this->assertSame(['created' => 1], ExpenseService::generateRecurring(null, '2026-05-31'));
            // ana kayıt silinince durur
            $db->q("UPDATE expenses SET deleted_at=NOW() WHERE id=?", [$pid]);
            $this->assertSame(['created' => 0], ExpenseService::generateRecurring(null, '2026-09-30'));
        });
        // API: iki ay önce başlayan aylık gider → geçen ay + bu ay kopyaları hemen oluşur
        $start = date('Y-m-01', strtotime('first day of -2 months'));
        [$st, $j] = $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => 1, 'description' => 'Personel', 'expense_date' => $start, 'amount' => '30000', 'recurring' => 'monthly']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        [, $l] = $this->call($s, 'GET', '/api/v1/expenses', ['q' => 'Personel', 'recurring' => '1']);
        $this->assertSame(3, $l['meta']['total']);
        [$st] = $this->call($s, 'POST', '/api/v1/expenses', ['category_id' => 1, 'description' => 'x', 'expense_date' => $start, 'amount' => '1', 'recurring' => 'weekly']);
        $this->assertSame(422, $st);
    }

    public function testAdSpendTriggersRecalculationOfThatDay(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'exp3@test.test', 'Gider 3');
        [$sid, $oid, $pid] = $this->inTenant($c['company_id'], function (Db $db) {
            $sid = $this->seedStore($db);
            $pid = $this->seedProduct($db, 'AD-1', 10000);
            $oid = $this->seedOrder($db, $sid, 'AD-O1', '2026-11-20 14:00:00', [[$pid, 1, 30000]]);
            (new ProfitService($db))->recalculateOrders([$oid]);
            return [$sid, $oid, $pid];
        });
        [$st, $j] = $this->call($s, 'POST', '/api/v1/ad-spends', ['store_id' => $sid, 'product_id' => $pid, 'spend_date' => '2026-11-20', 'amount' => '15', 'channel' => 'marketplace', 'note' => 'Ürün reklamı']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertSame('queued', $j['recalculation']);
        $this->assertSame('Pazaryeri reklamı', $j['ad_spend']['channel_label']);
        $this->drainQueue();
        $profit = fn() => $this->inTenant($c['company_id'], fn(Db $db) => $db->one("SELECT ad_cost, contribution_profit FROM order_profit WHERE order_id=? AND is_current=1", [$oid]));
        $this->assertSame(1500, (int)$profit()['ad_cost']);
        $this->assertSame(7000 - 1500, (int)$profit()['contribution_profit']);

        [$st] = $this->call($s, 'PUT', '/api/v1/ad-spends/' . $j['ad_spend']['id'], ['amount' => '20']);
        $this->assertSame(200, $st);
        $this->drainQueue();
        $this->assertSame(2000, (int)$profit()['ad_cost']);

        [$st, $j2] = $this->call($s, 'POST', '/api/v1/ad-spends', ['spend_date' => '2026-11-20', 'amount' => '99', 'channel' => 'google']);
        $this->assertSame('not_needed', $j2['recalculation'], 'mağazasız reklam faaliyet giderine kalır');
        [, $l] = $this->call($s, 'GET', '/api/v1/ad-spends', ['date_from' => '2026-11-20', 'date_to' => '2026-11-20']);
        $this->assertSame('119.00', $l['meta']['totals']['amount']);
        [$st] = $this->call($s, 'POST', '/api/v1/ad-spends', ['spend_date' => '2026-11-20', 'amount' => '1', 'channel' => 'tiktok']);
        $this->assertSame(422, $st);

        [$st] = $this->call($s, 'DELETE', '/api/v1/ad-spends/' . $j['ad_spend']['id']);
        $this->assertSame(200, $st);
        $this->drainQueue();
        $this->assertSame(0, (int)$profit()['ad_cost']);
        $this->assertSame(7000, (int)$profit()['contribution_profit']);
    }
}
