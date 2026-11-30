<?php
declare(strict_types=1);

namespace Profit360\Core\Jobs;

use Profit360\Core\Db\Database;
use Profit360\Core\Log;
use Profit360\Core\Tenant;

/**
 * Veritabanı tabanlı iş kuyruğu (platform DB `jobs`). cPanel cron ile çalışır: `php bin/worker.php` her dakika.
 *  - unique_key: aynı iş kuyrukta iki kez bulunamaz (ör. "sync:store:12").
 *  - Yeniden deneme: üstel bekleme (1 dk, 5 dk, 30 dk, 2 sa), max_attempts sonra 'dead'.
 *  - Kilit: SELECT ... FOR UPDATE SKIP LOCKED (MySQL 8 / MariaDB 10.6+) ile birden çok worker güvenle çalışır.
 */
final class Queue
{
    /** @var array<string, callable(array $payload, array $job): mixed> */
    private static array $handlers = [];
    private static bool $skipLocked = true;

    public static function handle(string $type, callable $fn): void { self::$handlers[$type] = $fn; }
    public static function handlers(): array { return array_keys(self::$handlers); }

    public static function push(string $type, array $payload = [], ?int $companyId = null, ?string $uniqueKey = null, int $delaySeconds = 0, int $maxAttempts = 5): ?int
    {
        $companyId ??= Tenant::id();
        $db = Database::platform();
        $db->q("INSERT IGNORE INTO jobs(company_id, type, payload, status, attempts, max_attempts, run_at, unique_key, created_at)
                VALUES(?,?,?, 'queued', 0, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?, NOW())",
            [$companyId, $type, json_encode($payload, JSON_UNESCAPED_UNICODE), $maxAttempts, $delaySeconds, $uniqueKey]);
        $id = $db->id();
        return $id ?: null;
    }

    /** Bir işi alıp çalıştırır. Çalıştırılacak iş yoksa false. */
    public static function work(string $workerId): bool
    {
        $db = Database::platform();
        $job = $db->tx(function ($db) use ($workerId) {
            $sql = "SELECT * FROM jobs WHERE status='queued' AND run_at <= NOW() ORDER BY run_at, id LIMIT 1 FOR UPDATE";
            try { $j = $db->one($sql . (self::$skipLocked ? ' SKIP LOCKED' : '')); }
            catch (\PDOException $e) {
                // MySQL 5.7 / MariaDB < 10.6: SKIP LOCKED yok → düz FOR UPDATE (worker.php dosya kilidiyle tek worker çalışır)
                if (!self::$skipLocked || !str_contains($e->getMessage(), 'SKIP')) throw $e;
                self::$skipLocked = false; $j = $db->one($sql);
            }
            if (!$j) return null;
            $db->q("UPDATE jobs SET status='running', locked_at=NOW(), locked_by=?, attempts=attempts+1 WHERE id=?", [$workerId, $j['id']]);
            return $j;
        });
        if (!$job) return false;
        $fn = self::$handlers[$job['type']] ?? null;
        $prev = Tenant::current();
        try {
            if (!$fn) throw new \RuntimeException("İş türü tanımsız: {$job['type']}");
            if ($job['company_id']) Tenant::switchTo((int)$job['company_id']);
            $res = $fn(json_decode((string)$job['payload'], true) ?: [], $job);
            $db->q("UPDATE jobs SET status='done', finished_at=NOW(), result=?, unique_key=NULL WHERE id=?", [json_encode($res, JSON_UNESCAPED_UNICODE), $job['id']]);
        } catch (\Throwable $e) {
            $att = (int)$job['attempts'] + 1;
            $dead = $att >= (int)$job['max_attempts'];
            $delay = [60, 300, 1800, 7200][min($att - 1, 3)];
            $db->q("UPDATE jobs SET status=?, last_error=?, run_at=DATE_ADD(NOW(), INTERVAL ? SECOND), locked_at=NULL, locked_by=NULL" . ($dead ? ', unique_key=NULL, finished_at=NOW()' : '') . " WHERE id=?",
                [$dead ? 'dead' : 'queued', mb_substr(Log::redact($e->getMessage()), 0, 1000), $delay, $job['id']]);
            Log::error('job_failed', ['job' => $job['id'], 'type' => $job['type'], 'err' => $e->getMessage()]);
        } finally {
            Tenant::set($prev);
        }
        return true;
    }

    /** Takılı kalan işleri (worker öldü) kuyruğa geri al. */
    public static function recoverStale(int $minutes = 15): int
    {
        return Database::platform()->q("UPDATE jobs SET status='queued', locked_at=NULL, locked_by=NULL WHERE status='running' AND locked_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)", [$minutes])->rowCount();
    }

    /** Testler/CLI için: kuyruğu boşalana kadar çalıştır. */
    public static function drain(int $max = 1000): int { $n = 0; while ($n < $max && self::work('drain')) $n++; return $n; }
}
