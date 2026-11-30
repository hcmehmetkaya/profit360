<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\App;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

/** Hakediş eşleştirme (matched / difference / unmatched), inceleme kuyruğu ve kararı, özet, dil kuralı. */
final class SettlementsTest extends ApiTestCase
{
    private static array $s = [];
    private static int $cid = 0;
    private static int $store = 0;

    private function fixture(): void
    {
        if (self::$cid) return;
        $s = $this->browser();
        $j = $this->register($s, 'settle@test.test', 'Hakediş Firma');
        self::$s = $s; self::$cid = (int)$j['company_id'];
        self::$store = $this->inTenant(self::$cid, function (Db $db) {
            $now = date('Y-m-d H:i:s');
            $sid = $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $sid2 = $db->insert('stores', ['marketplace' => 'hepsiburada', 'name' => 'HB', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $n = 0;
            $tx = function (int $store, string $type, int $amount, ?string $ref, ?string $due = null, int $paid = 0, int $review = 0) use ($db, $now, &$n) {
                return $db->insert('fin_transactions', ['store_id' => $store, 'source' => 'test', 'external_id' => 'x' . (++$n), 'type' => $type, 'amount' => $amount,
                    'tx_date' => '2026-11-01 10:00:00', 'due_date' => $due, 'payment_ref' => $ref, 'is_paid' => $paid, 'needs_review' => $review, 'description' => "Hareket $n",
                    'created_at' => $now, 'updated_at' => $now]);
            };
            // PAY-1: tam eşleşme ; PAY-2: 2,00 fark ; PAY-3: bağlı hareket yok ; PAY-4: 0,50 fark (tolerans içinde) ; aynı ref başka mağazada (karışmamalı)
            $tx($sid, 'SALE', 20000, 'PAY-1', '2026-11-10', 1); $tx($sid, 'COMMISSION', -4000, 'PAY-1', '2026-11-10', 1);
            $tx($sid, 'SALE', 10000, 'PAY-2', '2026-11-12', 1); $tx($sid, 'OTHER_DEDUCTION', -200, 'PAY-2', '2026-11-12', 1);
            $tx($sid, 'SALE', 10000, 'PAY-4', '2026-11-14', 1);
            $tx($sid, 'PAYMENT', 16000, 'PAY-1');
            $tx($sid2, 'SALE', 99900, 'PAY-1', '2026-11-10', 1);
            $future = date('Y-m-d', strtotime('+5 days')); $past = date('Y-m-d', strtotime('-5 days'));
            $tx($sid, 'SALE', 30000, null, $future); $tx($sid, 'COMMISSION', -6000, null, $future);
            $tx($sid, 'SALE', 5000, null, $past);
            $tx($sid, 'OTHER_CREDIT', 700, null, null, 0, 1);
            foreach ([['PAY-1', 16000], ['PAY-2', 10000], ['PAY-3', 5000], ['PAY-4', 10050]] as [$ref, $amt])
                $db->insert('payouts', ['store_id' => $sid, 'payment_ref' => $ref, 'payment_date' => '2026-11-15', 'amount' => $amt, 'created_at' => $now, 'updated_at' => $now]);
            return $sid;
        });
    }

    private function get(string $path, array $q = []): array
    {
        $this->fixture();
        [$st, $j] = $this->call(self::$s, 'GET', $path, $q);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return $j;
    }

    public function testMatchPayoutsJobSetsStatuses(): void
    {
        $this->fixture();
        $this->assertContains('settlements.match_payouts', Queue::handlers());
        $this->assertContains(['5 */2', 'settlements.match_payouts', []], App::get()->modules['Settlements']->schedule());
        Queue::push('settlements.match_payouts', [], self::$cid);
        $this->drainQueue();
        $p = array_column($this->get('/api/v1/settlements/payouts')['data'], null, 'payment_ref');
        $this->assertSame(['matched', '160.00', '0.00'], [$p['PAY-1']['status'], $p['PAY-1']['expected_amount'], $p['PAY-1']['difference']]);
        $this->assertSame(['difference', '98.00', '2.00'], [$p['PAY-2']['status'], $p['PAY-2']['expected_amount'], $p['PAY-2']['difference']]);
        $this->assertSame('Açıklanamayan fark — inceleme gerekli', $p['PAY-2']['status_label']);
        $this->assertSame('estimated', $p['PAY-2']['difference_basis']);
        $this->assertSame(['unmatched', null, null], [$p['PAY-3']['status'], $p['PAY-3']['expected_amount'], $p['PAY-3']['difference']]);
        $this->assertSame(0, $p['PAY-3']['linked_transactions']);
        $this->assertSame(['matched', '0.50'], [$p['PAY-4']['status'], $p['PAY-4']['difference']]);
        $this->assertSame(2, $p['PAY-1']['linked_transactions'], 'PAYMENT ve başka mağazanın hareketi bağlanmaz');

        $f = $this->get('/api/v1/settlements/payouts', ['status' => 'difference']);
        $this->assertSame(['PAY-2'], array_column($f['data'], 'payment_ref'));

        // olay sonrası eşleştirme: order.imported.v1 → kuyruğa iş
        $this->inTenant(self::$cid, function () {
            Database::tenant()->q("UPDATE payouts SET status='unmatched', expected_amount=NULL WHERE payment_ref='PAY-1'");
            Outbox::publish('order.imported.v1', ['orders' => 1]);
            Outbox::dispatch();
        });
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM jobs WHERE type='settlements.match_payouts' AND status='queued' AND company_id=?", [self::$cid]));
        Database::platform()->q("UPDATE jobs SET run_at=NOW() WHERE type='settlements.match_payouts' AND status='queued'");
        $this->drainQueue();
        $p = array_column($this->get('/api/v1/settlements/payouts')['data'], null, 'payment_ref');
        $this->assertSame('matched', $p['PAY-1']['status']);
    }

    public function testSummaryAndTransactions(): void
    {
        $this->fixture();
        $this->inTenant(self::$cid, fn() => \Profit360\Modules\Settlements\SettlementService::matchPayouts());
        $s = $this->get('/api/v1/settlements/summary', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
        $this->assertSame('240.00', $s['expected_total'], 'vadesi gelmemiş, ödenmemiş: 300 − 60');
        $this->assertSame('confirmed', $s['expected_basis']);
        $this->assertSame('50.00', $s['overdue_total']);
        $this->assertSame('410.50', $s['received_total'], 'payouts 160+100+50+100,50; PAYMENT hareketi payouts ile aynı ödeme → tekrar sayılmaz');
        $this->assertSame('2.00', $s['difference_total']);
        $this->assertSame('estimated', $s['expected_estimated_basis']);
        $this->assertGreaterThanOrEqual(2, $s['review_count']);
        $this->assertSame('240.00', $s['upcoming'][0]['amount']);
        $this->assertCount(1, $s['by_store']);

        $t = $this->get('/api/v1/settlements/transactions', ['type' => 'SALE', 'per_page' => 2]);
        $this->assertSame(6, $t['meta']['total']);
        $this->assertCount(2, $t['data']);
        $this->assertSame('1749.00', $t['meta']['totals']['amount']);
        $t = $this->get('/api/v1/settlements/transactions', ['is_paid' => '0', 'store_id' => (string)self::$store]);
        $this->assertSame(5, $t['meta']['total']);
        $t = $this->get('/api/v1/settlements/transactions', ['due_from' => date('Y-m-d')]);
        $this->assertSame(2, $t['meta']['total']);
        [$st, $e] = $this->call(self::$s, 'GET', '/api/v1/settlements/transactions', ['type' => 'HATALI']);
        $this->assertSame(422, $st);
    }

    public function testReviewQueueAndAction(): void
    {
        $this->fixture();
        $q = $this->get('/api/v1/settlements/review');
        $types = array_column($q['data'], 'type');
        $this->assertContains('OTHER_DEDUCTION', $types, 'açıklanamayan kesinti kuyruğa alınır');
        $this->assertContains('OTHER_CREDIT', $types);
        $ded = array_values(array_filter($q['data'], fn($r) => $r['type'] === 'OTHER_DEDUCTION'))[0];
        $this->assertSame('Açıklanamayan kesinti — inceleme gerekli', $ded['review_reason']);
        $this->assertStringNotContainsStringIgnoringCase('hatalı', json_encode($q, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsStringIgnoringCase('hatalı', json_encode($this->get('/api/v1/settlements/payouts'), JSON_UNESCAPED_UNICODE));

        [$st, $e] = $this->call(self::$s, 'POST', "/api/v1/settlements/transactions/{$ded['id']}/review", ['resolution' => 'yanlis']);
        $this->assertSame(422, $st);
        [$st, $r] = $this->call(self::$s, 'POST', "/api/v1/settlements/transactions/{$ded['id']}/review", ['resolution' => 'dispute_opened', 'note' => 'Pazaryerine itiraz edildi']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['transaction']['needs_review'], 'itiraz açık: kuyrukta kalır');
        $this->assertSame('İtiraz açıldı', $r['transaction']['review_resolution_label']);
        [$st, $r] = $this->call(self::$s, 'POST', "/api/v1/settlements/transactions/{$ded['id']}/review", ['resolution' => 'explained', 'note' => 'Kampanya katılım bedeli']);
        $this->assertSame(200, $st);
        $this->assertFalse($r['transaction']['needs_review']);
        $this->assertCount(2, $r['history']);
        $this->assertNotContains($ded['id'], array_column($this->get('/api/v1/settlements/review')['data'], 'id'));
        // eşleştirme işi incelenmiş kesintiyi yeniden işaretlemez
        $this->inTenant(self::$cid, fn() => \Profit360\Modules\Settlements\SettlementService::matchPayouts());
        $this->assertNotContains($ded['id'], array_column($this->get('/api/v1/settlements/review')['data'], 'id'));
        $row = $this->inTenant(self::$cid, fn(Db $db) => $db->one("SELECT review_note, reviewed_by, reviewed_at FROM fin_transactions WHERE id=?", [$ded['id']]));
        $this->assertSame('Kampanya katılım bedeli', $row['review_note']);
        $this->assertNotNull($row['reviewed_at']);

        [$st] = $this->call(self::$s, 'POST', '/api/v1/settlements/transactions/999999/review', ['resolution' => 'ignored']);
        $this->assertSame(404, $st);
    }

    public function testViewerCannotDecideReview(): void
    {
        $this->fixture();
        $v = $this->browser();
        $jv = $this->register($v, 'settle-viewer@test.test', 'Kendi Firması');
        Database::platform()->q("INSERT INTO memberships(user_id, company_id, role, created_at) VALUES(?,?,'viewer',NOW())", [$jv['user']['id'], self::$cid]);
        [$st] = $this->call($v, 'POST', '/api/v1/companies/switch', ['company_id' => self::$cid]);
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'GET', '/api/v1/settlements/review');
        $this->assertSame(200, $st);
        $id = $this->inTenant(self::$cid, fn(Db $db) => (int)$db->val("SELECT id FROM fin_transactions WHERE type='OTHER_CREDIT'"));
        [$st] = $this->call($v, 'POST', "/api/v1/settlements/transactions/$id/review", ['resolution' => 'ignored']);
        $this->assertSame(403, $st);
        $this->assertNull(Tenant::current());
    }
}
