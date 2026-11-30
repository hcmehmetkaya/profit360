<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use RuntimeException;

/**
 * Firma (tenant) bağlamı. Her istek/iş EN FAZLA BİR firmanın veritabanına bağlanır.
 * Firma seçimi yalnız sunucu tarafında yapılır: oturumdaki üyelikten (HTTP) ya da iş kuyruğu kaydındaki company_id'den (worker).
 * İstemciden gelen hiçbir parametre firma seçmez → Firma A, Firma B'nin verisine erişemez.
 */
final class Tenant
{
    private static ?array $current = null;

    public static function current(): ?array { return self::$current; }
    public static function id(): ?int { return self::$current ? (int)self::$current['id'] : null; }
    public static function require(): array { return self::$current ?? throw new RuntimeException('Firma bağlamı yok.'); }

    public static function set(?array $company): void
    {
        if ($company !== null && ($company['status'] ?? '') === 'deleted') throw new RuntimeException('Firma silinmiş.');
        self::$current = $company;
    }

    public static function switchTo(int $companyId): array
    {
        $c = Database::platform()->one("SELECT * FROM companies WHERE id=?", [$companyId]) ?? throw new RuntimeException('Firma bulunamadı.');
        self::set($c);
        return $c;
    }

    /** Yeni firma veritabanı: oluştur + tenant migration'larını çalıştır. Ad sunucu tarafında üretilir (kullanıcı girdisi değil). */
    public static function provision(int $companyId): string
    {
        $db = Config::get('db.tenant_prefix') . $companyId;
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $db)) throw new RuntimeException('Geçersiz veritabanı adı.');
        Database::server()->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        Database::platform()->q("UPDATE companies SET db_name=? WHERE id=?", [$db, $companyId]);
        Migrator::run(Database::forTenantDb($db), 'tenant');
        return $db;
    }

    /** KVKK silme: firma veritabanını tamamen kaldırır. Çağıran taraf denetim kaydı ve dışa aktarma yapmış olmalıdır. */
    public static function dropDatabase(array $company): void
    {
        $db = (string)$company['db_name'];
        if (!str_starts_with($db, (string)Config::get('db.tenant_prefix')) || !preg_match('/^[a-z0-9_]+$/', $db)) throw new RuntimeException('Silinemez veritabanı.');
        Database::server()->exec("DROP DATABASE IF EXISTS `$db`");
        Database::reset();
    }

    /** Bütün aktif firmalar üzerinde çalıştırma (cron, migration). */
    public static function each(callable $fn, bool $includeDemo = true): void
    {
        $prev = self::$current;
        foreach (Database::platform()->all("SELECT * FROM companies WHERE status <> 'deleted' AND db_name IS NOT NULL" . ($includeDemo ? '' : ' AND is_demo=0') . " ORDER BY id") as $c) {
            self::set($c);
            try { $fn($c); } finally { self::set($prev); }
        }
    }

    public static function setting(string $key, mixed $default = null): mixed
    {
        $v = Database::tenant()->val("SELECT v FROM tenant_settings WHERE k=?", [$key]);
        if ($v === null) return $default;
        $d = json_decode((string)$v, true);
        return json_last_error() === JSON_ERROR_NONE ? $d : $v;
    }
    public static function setSetting(string $key, mixed $value): void
    {
        Database::tenant()->q("REPLACE INTO tenant_settings(k, v, updated_at) VALUES(?,?,NOW())", [$key, json_encode($value, JSON_UNESCAPED_UNICODE)]);
    }
}
