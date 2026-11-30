<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Db\Database;

/** Denetim kaydı (platform DB): kim, hangi firmada, ne yaptı. Hassas alanlar maskelenir. */
final class Audit
{
    private static ?array $ctx = null;   // [user_id, actor_type, ip, ua]

    public static function context(?int $userId, string $actorType = 'user', string $ip = 'cli', string $ua = ''): void { self::$ctx = [$userId, $actorType, $ip, $ua]; }

    public static function log(string $action, ?string $target = null, array $detail = [], ?int $companyId = null): void
    {
        [$uid, $type, $ip, $ua] = self::$ctx ?? [null, 'system', 'cli', ''];
        try {
            Database::platform()->insert('audit_log', [
                'company_id' => $companyId ?? Tenant::id(), 'user_id' => $uid, 'actor_type' => $type, 'action' => mb_substr($action, 0, 80),
                'target' => $target === null ? null : mb_substr($target, 0, 190), 'detail' => json_encode(Log::redact($detail), JSON_UNESCAPED_UNICODE),
                'ip' => mb_substr($ip, 0, 64), 'user_agent' => mb_substr($ua, 0, 255), 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) { Log::error('audit_failed', ['action' => $action, 'err' => $e->getMessage()]); }
    }
}
