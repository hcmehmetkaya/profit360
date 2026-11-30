<?php
declare(strict_types=1);

namespace Profit360\Core\Db;

/**
 * Modül bazlı numaralı migration'lar (KOBIFIX360 ADR-002 ile aynı düzen):
 *   src/Modules/<Modül>/migrations/platform/NNN_ad.sql  → merkezi veritabanı
 *   src/Modules/<Modül>/migrations/tenant/NNN_ad.sql    → her firmanın veritabanı
 * Her dosya bir kez çalışır; schema_migrations tablosunda (modül, dosya) olarak kaydedilir.
 * Dosyadaki ifadeler ";\n" ile ayrılır. Geri alma: docs/DEPLOYMENT.md → yedekten dönüş (DDL MySQL'de transaction dışıdır).
 */
final class Migrator
{
    public static function files(string $scope): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . "/Modules/*/migrations/$scope/*.sql") ?: [] as $f) {
            $module = basename(dirname($f, 3));
            $out[] = ['module' => $module, 'file' => basename($f), 'path' => $f];
        }
        // modül sırası: Core önce, sonra alfabetik; dosyalar numara sırasıyla
        usort($out, fn($a, $b) => [$a['module'] !== 'Platform', $a['module'], $a['file']] <=> [$b['module'] !== 'Platform', $b['module'], $b['file']]);
        return $out;
    }

    /** @return string[] çalıştırılan migration'lar */
    public static function run(Db $db, string $scope): array
    {
        $db->exec("CREATE TABLE IF NOT EXISTS schema_migrations (module VARCHAR(64) NOT NULL, file VARCHAR(128) NOT NULL, applied_at DATETIME NOT NULL, PRIMARY KEY(module, file)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = [];
        foreach ($db->all("SELECT module, file FROM schema_migrations") as $r) $done[$r['module'] . '/' . $r['file']] = true;
        $ran = [];
        foreach (self::files($scope) as $m) {
            $key = $m['module'] . '/' . $m['file'];
            if (isset($done[$key])) continue;
            $sql = (string)file_get_contents($m['path']);
            foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
                $stmt = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
                if ($stmt !== '') $db->exec($stmt);
            }
            $db->q("INSERT INTO schema_migrations(module, file, applied_at) VALUES(?,?,NOW())", [$m['module'], $m['file']]);
            $ran[] = $key;
        }
        return $ran;
    }

    public static function pending(Db $db, string $scope): array
    {
        try { $done = array_map(fn($r) => $r['module'] . '/' . $r['file'], $db->all("SELECT module, file FROM schema_migrations")); }
        catch (\Throwable) { $done = []; }
        return array_values(array_filter(array_map(fn($m) => $m['module'] . '/' . $m['file'], self::files($scope)), fn($k) => !in_array($k, $done, true)));
    }
}
