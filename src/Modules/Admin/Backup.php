<?php
declare(strict_types=1);

namespace Profit360\Modules\Admin;

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use RuntimeException;

/**
 * Yedekleme / geri yükleme (bin/backup.php, bin/restore.php).
 *  - Yedek: platform DB + her firma DB'si → storage/backups/<YYYYmmdd-HHMMSS>/<db>.sql.gz + manifest.json (sha256, boyut).
 *    mysqldump --single-transaction (InnoDB tutarlı anlık görüntü, tablo kilidi yok). Şifre komut satırına YAZILMAZ (geçici 0600 ayar dosyası).
 *  - Saklama: en yeni N yedek klasörü tutulur, eskiler silinir.
 *  - Geri yükleme: HEDEF veritabanı adına yapılır. Hedef üretim adlarından biriyse (platform ya da firma öneki) ya da hedefte tablo varsa --force olmadan REDDEDİLİR.
 */
final class Backup
{
    public static function dir(): string { return Config::get('storage') . '/backups'; }

    /** Yedeklenecek veritabanları: platform + silinmemiş (ve veritabanı kaldırılmamış) tüm firmalar. */
    public static function databases(): array
    {
        $dbs = [(string)Config::get('db.platform')];
        foreach (Database::platform()->all("SELECT db_name FROM companies WHERE db_name IS NOT NULL ORDER BY id") as $r) $dbs[] = (string)$r['db_name'];
        return array_values(array_unique($dbs));
    }

    /** @return array{dir:string, files:array, removed:array} */
    public static function run(?array $databases = null, int $retention = 14, ?string $baseDir = null, ?callable $log = null): array
    {
        $log ??= fn(string $m) => null;
        $base = $baseDir ?? self::dir();
        $ts = date('Ymd-His');
        $dir = "$base/$ts";
        if (is_dir($dir)) $dir .= '-' . bin2hex(random_bytes(2));
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException("Yedek klasörü oluşturulamadı: $dir");
        $files = [];
        $cnf = self::credentialsFile();
        try {
            foreach ($databases ?? self::databases() as $db) {
                self::assertName($db);
                $out = "$dir/$db.sql.gz";
                $cmd = ['mysqldump', '--defaults-extra-file=' . $cnf, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--no-tablespaces',
                    '--default-character-set=utf8mb4', '--databases', $db];
                self::pipeToGzip($cmd, $out);
                $files[] = ['db' => $db, 'file' => basename($out), 'bytes' => filesize($out), 'sha256' => hash_file('sha256', $out)];
                $log("  + $db (" . number_format((int)filesize($out)) . " bayt)");
            }
        } finally { @unlink($cnf); }
        file_put_contents("$dir/manifest.json", json_encode(['created_at' => date('c'), 'host' => gethostname(), 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $removed = self::prune($base, max(1, $retention));
        return ['dir' => $dir, 'files' => $files, 'removed' => $removed];
    }

    /** En yeni $keep yedek klasörü kalır. */
    public static function prune(string $base, int $keep): array
    {
        $dirs = array_filter(glob("$base/*") ?: [], fn($d) => is_dir($d) && preg_match('/^\d{8}-\d{6}(-[a-f0-9]{4})?$/', basename($d)));
        rsort($dirs);
        $removed = [];
        foreach (array_slice($dirs, $keep) as $d) {
            foreach (glob("$d/*") ?: [] as $f) @unlink($f);
            @rmdir($d);
            $removed[] = basename($d);
        }
        return $removed;
    }

    /**
     * .sql.gz dosyasını HEDEF veritabanına yükler. Döküm içindeki CREATE DATABASE / USE satırları hedef adına çevrilir.
     * @return array{target:string, tables:int}
     */
    /** @param bool $clean hedefteki TÜM tabloları önce siler (geri dönüşte, sonraki sürümün eklediği tablolar kalmasın) — yalnız $force ile */
    public static function restore(string $file, string $target, bool $force = false, bool $clean = false): array
    {
        self::assertName($target);
        if (!is_file($file)) throw new RuntimeException("Dosya bulunamadı: $file");
        $manifest = dirname($file) . '/manifest.json';
        if (is_file($manifest)) {
            foreach ((array)(json_decode((string)file_get_contents($manifest), true)['files'] ?? []) as $f)
                if (($f['file'] ?? '') === basename($file) && !hash_equals((string)$f['sha256'], hash_file('sha256', $file))) throw new RuntimeException('Yedek dosyası bozuk: sha256 manifest ile eşleşmiyor.');
        }
        $isProdName = $target === (string)Config::get('db.platform') || str_starts_with($target, (string)Config::get('db.tenant_prefix'));
        $srv = Database::server();
        $exists = (bool)$srv->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=" . $srv->quote($target))->fetchColumn();
        $tables = $exists ? (int)$srv->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=" . $srv->quote($target))->fetchColumn() : 0;
        if (!$force && ($isProdName || $tables > 0))
            throw new RuntimeException("Hedef '$target' " . ($isProdName ? 'üretim veritabanı adı' : "boş değil ($tables tablo)") . '. Üzerine yazmak için --force kullanın (önce yedek alın).');
        $srv->exec("CREATE DATABASE IF NOT EXISTS `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        if ($clean && $force && $tables > 0) {
            $names = $srv->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=" . $srv->quote($target))->fetchAll(\PDO::FETCH_COLUMN);
            $srv->exec('SET FOREIGN_KEY_CHECKS=0');
            try { foreach ($names as $t) $srv->exec("DROP TABLE IF EXISTS `$target`.`" . str_replace('`', '', (string)$t) . '`'); }
            finally { $srv->exec('SET FOREIGN_KEY_CHECKS=1'); }
        }
        $cnf = self::credentialsFile();
        try {
            $proc = proc_open(['mysql', '--defaults-extra-file=' . $cnf, '--default-character-set=utf8mb4', $target], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('mysql istemcisi başlatılamadı.');
            $gz = gzopen($file, 'rb');
            $lineStart = true;
            while (!gzeof($gz)) {
                $line = gzgets($gz, 1 << 20);
                if ($line === false) break;
                // döküm kaynak veritabanını seçer (CREATE DATABASE / USE satırları); bunlar atlanır → hedefe yüklenir
                $skip = $lineStart && (preg_match('/^(CREATE DATABASE|USE `)/i', $line) || preg_match('#^/\*!\d+ CREATE DATABASE#', $line));
                $lineStart = str_ends_with($line, "\n");
                if (!$skip) fwrite($pipes[0], $line);
            }
            gzclose($gz);
            fclose($pipes[0]);
            $err = stream_get_contents($pipes[2]); stream_get_contents($pipes[1]);
            fclose($pipes[1]); fclose($pipes[2]);
            if (($code = proc_close($proc)) !== 0) throw new RuntimeException("Geri yükleme başarısız (mysql çıkış $code): " . mb_substr((string)$err, 0, 500));
        } finally { @unlink($cnf); }
        Database::reset();
        $n = (int)Database::server()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=" . Database::server()->quote($target))->fetchColumn();
        return ['target' => $target, 'tables' => $n];
    }

    private static function pipeToGzip(array $cmd, string $out): void
    {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('mysqldump başlatılamadı.');
        $gz = gzopen($out, 'wb6');
        while (!feof($pipes[1])) { $chunk = fread($pipes[1], 1 << 16); if ($chunk !== false && $chunk !== '') gzwrite($gz, $chunk); }
        gzclose($gz);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) { @unlink($out); throw new RuntimeException("mysqldump başarısız (çıkış $code): " . mb_substr((string)$err, 0, 500)); }
        @chmod($out, 0640);
    }

    /** Şifreyi süreç listesinde göstermemek için geçici [client] dosyası (0600). */
    private static function credentialsFile(): string
    {
        $c = (array)Config::get('db');
        $f = tempnam(sys_get_temp_dir(), 'p360cnf');
        chmod($f, 0600);
        $esc = fn($v) => '"' . addcslashes((string)$v, "\"\\") . '"';
        file_put_contents($f, "[client]\nhost=" . $esc($c['host']) . "\nport=" . (int)$c['port'] . "\nuser=" . $esc($c['user']) . "\npassword=" . $esc($c['pass']) . "\n");
        return $f;
    }

    private static function assertName(string $db): void
    {
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $db)) throw new RuntimeException("Geçersiz veritabanı adı: $db");
    }
}
