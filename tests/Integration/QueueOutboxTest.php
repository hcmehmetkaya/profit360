<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

final class QueueOutboxTest extends ApiTestCase
{
    public function testUniqueKeyPreventsDuplicateJobs(): void
    {
        Queue::handle('t.noop', fn() => ['ok' => 1]);
        $a = Queue::push('t.noop', [], null, 'uniq:1');
        $b = Queue::push('t.noop', [], null, 'uniq:1');
        $this->assertNotNull($a);
        $this->assertNull($b);
        Queue::drain();
        $this->assertSame('done', Database::platform()->val("SELECT status FROM jobs WHERE id=?", [$a]));
        // tamamlanınca anahtar serbest kalır → aynı iş yeniden kuyruğa girebilir
        $this->assertNotNull(Queue::push('t.noop', [], null, 'uniq:1'));
    }

    public function testFailingJobRetriesWithBackoffThenDies(): void
    {
        Database::platform()->q("DELETE FROM jobs");
        Queue::handle('t.fail', function () { throw new \RuntimeException('api_secret=XYZ boom'); });
        $id = Queue::push('t.fail', [], null, null, 0, 2);
        Queue::work('t');
        $j = Database::platform()->one("SELECT * FROM jobs WHERE id=?", [$id]);
        $this->assertSame('queued', $j['status']);
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 30), $j['run_at'], 'yeniden deneme ileri tarihli');
        Database::platform()->q("UPDATE jobs SET run_at=NOW() WHERE id=?", [$id]);
        Queue::work('t');
        $j = Database::platform()->one("SELECT * FROM jobs WHERE id=?", [$id]);
        $this->assertSame('dead', $j['status']);
        $this->assertSame(2, (int)$j['attempts']);
        $this->assertStringNotContainsString('XYZ', (string)$j['last_error'], 'hata mesajındaki sırlar temizlenir');
    }

    public function testJobRunsInsideItsCompanyContext(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'queue@test.test', 'Kuyruk');
        $seen = null;
        Queue::handle('t.ctx', function () use (&$seen) { $seen = Tenant::id(); Database::tenant()->q("REPLACE INTO tenant_settings(k,v,updated_at) VALUES('job_ran','true',NOW())"); });
        Queue::push('t.ctx', [], $j['company_id']);
        Queue::drain();
        $this->assertSame($j['company_id'], $seen);
        $this->assertNull(Tenant::current(), 'iş bitince bağlam temizlenir');
        $this->inTenant($j['company_id'], fn($db) => $this->assertSame('true', $db->val("SELECT v FROM tenant_settings WHERE k='job_ran'")));
    }

    public function testOutboxDedupeAndRetry(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'outbox@test.test', 'Outbox');
        $this->inTenant($j['company_id'], function ($db) {
            $calls = 0; $fail = true;
            Outbox::listen('t.event.v1', function () use (&$calls, &$fail) { $calls++; if ($fail) throw new \RuntimeException('geçici'); });
            Outbox::publish('t.event.v1', ['a' => 1], 'dedupe-1');
            Outbox::publish('t.event.v1', ['a' => 1], 'dedupe-1');
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM outbox WHERE event='t.event.v1'"));
            Outbox::dispatch();
            $this->assertSame(1, $calls);
            $row = $db->one("SELECT * FROM outbox WHERE dedupe_key='dedupe-1'");
            $this->assertSame('pending', $row['status']);
            $this->assertSame(1, (int)$row['attempts']);
            $fail = false;
            $db->q("UPDATE outbox SET next_attempt_at=NOW() WHERE dedupe_key='dedupe-1'");
            Outbox::dispatch();
            $this->assertSame('done', $db->val("SELECT status FROM outbox WHERE dedupe_key='dedupe-1'"));
            Outbox::dispatch();
            $this->assertSame(2, $calls, 'tamamlanan olay tekrar işlenmez');
        });
    }
}
