<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Db\Database;

/** Özellik bayrakları: genel açık/kapalı + firma veya paket bazlı kural. Super Admin panelinden yönetilir. */
final class FeatureFlags
{
    private static ?array $cache = null;

    public static function enabled(string $key, ?array $company = null, ?string $planCode = null): bool
    {
        if (self::$cache === null) {
            self::$cache = [];
            try { foreach (Database::platform()->all("SELECT * FROM feature_flags") as $r) self::$cache[$r['k']] = $r; } catch (\Throwable) {}
        }
        $f = self::$cache[$key] ?? null;
        if (!$f) return false;
        $rule = json_decode((string)$f['rule'], true) ?: [];
        $cid = $company['id'] ?? null;
        if ($cid && in_array((int)$cid, $rule['companies'] ?? [], true)) return true;
        if ($planCode && in_array($planCode, $rule['plans'] ?? [], true)) return true;
        return (bool)$f['enabled'];
    }

    public static function reset(): void { self::$cache = null; }

    /** Güncelleme/geri dönüş sırasında bin/update.sh ve bin/rollback.sh'ın koyduğu dosya bayrağı (veritabanı migration'dayken de çalışır). */
    public static function maintenanceFile(): string { return rtrim((string)Config::get('storage'), '/') . '/.maintenance'; }

    public static function maintenance(): bool
    {
        if (is_file(self::maintenanceFile())) return true;
        try { return Database::platform()->val("SELECT v FROM system_settings WHERE k='maintenance_mode'") === '1'; } catch (\Throwable) { return false; }
    }
}
