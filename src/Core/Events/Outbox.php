<?php
declare(strict_types=1);

namespace Profit360\Core\Events;

use Profit360\Core\Db\Database;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

/**
 * Olay çıkış kutusu (KOBIFIX360 ADR-003 ile aynı desen): olay, iş verisiyle AYNI işlemde tenant veritabanındaki outbox'a yazılır;
 * worker olayları dinleyicilere dağıtır. Olay adları ve şemaları sürümlüdür: contracts/events/<ad>.v1.json
 * Örnek: order.imported.v1, cost.changed.v1, profit.recalculated.v1, store.sync_failed.v1
 */
final class Outbox
{
    /** @var array<string, callable[]> */
    private static array $listeners = [];

    public static function listen(string $event, callable $fn): void { self::$listeners[$event][] = $fn; }

    public static function publish(string $event, array $payload, ?string $dedupeKey = null): void
    {
        $id = bin2hex(random_bytes(16));
        Database::tenant()->q("INSERT IGNORE INTO outbox(id, event, payload, dedupe_key, status, created_at) VALUES(?,?,?,?, 'pending', NOW())",
            [$id, $event, json_encode($payload, JSON_UNESCAPED_UNICODE), $dedupeKey]);
    }

    /** Bekleyen olayları dinleyicilere dağıtır (worker çağırır). Her olay en fazla bir kez başarıyla işlenir. */
    public static function dispatch(int $limit = 200): int
    {
        $db = Database::tenant(); $n = 0;
        foreach ($db->all("SELECT * FROM outbox WHERE status='pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY created_at LIMIT $limit") as $e) {
            if ($db->q("UPDATE outbox SET status='processing' WHERE id=? AND status='pending'", [$e['id']])->rowCount() === 0) continue;
            try {
                foreach (self::$listeners[$e['event']] ?? [] as $fn) $fn(json_decode($e['payload'], true), $e);
                $db->q("UPDATE outbox SET status='done', processed_at=NOW() WHERE id=?", [$e['id']]);
            } catch (\Throwable $ex) {
                $att = (int)$e['attempts'] + 1;
                $delay = [60, 300, 1800, 7200][min($att - 1, 3)];
                $db->q("UPDATE outbox SET status=?, attempts=?, last_error=?, next_attempt_at=DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id=?",
                    [$att >= 5 ? 'dead' : 'pending', $att, mb_substr($ex->getMessage(), 0, 500), $delay, $e['id']]);
            }
            $n++;
        }
        return $n;
    }
}
