<?php
declare(strict_types=1);

namespace Profit360\Core\Db;

use PDO;
use PDOStatement;
use Profit360\Core\Config;
use Profit360\Core\Tenant;
use RuntimeException;

/**
 * İki bağlantı türü:
 *  - platform(): merkezi veritabanı (kullanıcılar, firmalar, abonelikler, iş kuyruğu, denetim).
 *  - tenant():   etkin firmanın KENDİ veritabanı (finansal veriler). KOBIFIX360 ile aynı model: database-per-tenant.
 * Bütün sorgular hazırlanmış ifadeyle (prepared statement) çalışır; emulate_prepares kapalı.
 */
final class Database
{
    /** @var array<string,Db> */
    private static array $pool = [];

    public static function platform(): Db { return self::conn(Config::get('db.platform')); }

    public static function tenant(): Db
    {
        $t = Tenant::current() ?? throw new RuntimeException('Etkin firma yok (tenant context).');
        return self::conn($t['db_name']);
    }

    public static function forTenantDb(string $dbName): Db { return self::conn($dbName); }

    public static function server(): PDO { return self::pdo(null); }

    public static function conn(string $dbName): Db
    {
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $dbName)) throw new RuntimeException('Geçersiz veritabanı adı.');
        return self::$pool[$dbName] ??= new Db(self::pdo($dbName));
    }

    public static function reset(): void { self::$pool = []; }

    private static function pdo(?string $db): PDO
    {
        $c = Config::get('db');
        $dsn = "mysql:host={$c['host']};port={$c['port']};charset=utf8mb4" . ($db ? ";dbname=$db" : '');
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET time_zone = '+03:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        return $pdo;
    }
}
