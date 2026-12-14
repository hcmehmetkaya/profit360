<?php
declare(strict_types=1);

namespace Profit360\Modules\Admin;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;
use Throwable;
use ZipArchive;

/**
 * Panelden güncelleme (Süper Yönetici → Sistem güncellemesi) — KOBIFIX360 updater.php akışının PROFIT360 uyarlaması.
 * Paket: profit360-guncelleme-<sürüm>.zip, kökünde GUNCELLEME.json {app:"profit360", version, min?, notes, commit, files:{yol: sha256}}.
 *  1) stage   : paket doğrulanır (uygulama, sha256, yasak yollar, sürüm) ve storage/updates/bekleyen.zip olarak saklanır — hiçbir dosyaya dokunulmaz
 *  2) apply   : bakım modu → TÜM veritabanlarının yedeği (alınamazsa durur) → değişen dosyaların yedeği → dosyalar atomik yazılır
 *               (yazım hatasında otomatik geri) → durum "dosyalar_yazildi"
 *  3) finalize: YENİ istekte (yeni kodla) platform + tüm firma migration'ları → kâr yeniden hesabı kuyruğa → bakım kapanır.
 *               Migration hatasında bakım AÇIK kalır; "Geri al" (dosyalar + isteğe bağlı veritabanı) önerilir.
 *  Geri al: değişen dosyalar yedekten döner, yeni eklenenler silinir; istenirse veritabanları güncelleme öncesi yedeğe (--clean) döner.
 * Korunanlar: config/config.php, storage/**. Terminal yöntemi (bin/update.sh, bin/rollback.sh) aynen geçerlidir.
 */
final class Updater
{
    public const APP = 'profit360';
    public const KEEP = 5;
    private const EXT = ['php', 'json', 'js', 'css', 'html', 'md', 'txt', 'sql', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'ico', 'woff', 'woff2', 'ttf', 'map', 'lock', 'sh', 'xml', 'webmanifest', 'example', 'htaccess'];
    private const PROTECTED = ['config/config.php', 'GUNCELLEME.json', '.user.ini', 'php.ini'];

    public function __construct(private ?string $root = null) { $this->root ??= dirname(__DIR__, 3); }

    public function root(): string { return $this->root; }
    public function dir(): string { return $this->root . '/storage/updates'; }
    private function staged(): string { return $this->dir() . '/bekleyen.zip'; }
    public static function core(string $v): string { return preg_replace('/[^0-9.].*$/', '', $v) ?: '0'; }
    public function current(): string { return trim((string)@file_get_contents($this->root . '/VERSION')) ?: 'bilinmiyor'; }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir()) && !@mkdir($this->dir(), 0700, true)) throw new UpdateError('storage/updates klasörü oluşturulamadı (yazma izni).');
    }

    /** Durum kaydı: bağlantı kopsa da ekran sonucu buradan okur. */
    public function log(array $x): void
    {
        $this->ensureDir();
        $cur = $this->last() ?? [];
        if (($x['state'] ?? null) === 'basladi') $cur = [];
        @file_put_contents($this->dir() . '/son-deneme.json', json_encode(array_merge($cur, $x, ['t' => date('Y-m-d H:i:s')]), JSON_UNESCAPED_UNICODE));
    }
    public function last(): ?array { $v = json_decode((string)@file_get_contents($this->dir() . '/son-deneme.json'), true); return is_array($v) ? $v : null; }

    public static function pathError(string $p): ?string
    {
        if ($p === '' || str_contains($p, "\0") || str_contains($p, '\\') || str_starts_with($p, '/') || preg_match('#(^|/)\.\.?(/|$)#', $p) || preg_match('#^[a-z]:#i', $p)) return 'geçersiz yol';
        if (in_array($p, self::PROTECTED, true)) return 'korunan dosya';
        if (str_starts_with($p, 'storage/')) return 'veri klasörü';
        $base = basename($p);
        $ext = str_starts_with($base, '.') ? ltrim($base, '.') : strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($base === 'VERSION') return null;
        if (!in_array($ext, self::EXT, true)) return 'izin verilmeyen dosya türü';
        return null;
    }

    /** @return array{0: array, 1: array<string,string>} [manifest, dosyalar] — hiçbir şey yazmaz */
    public function inspect(string $zipPath): array
    {
        if (!class_exists(ZipArchive::class)) throw new UpdateError('Sunucuda PHP zip eklentisi yok.');
        $z = new ZipArchive();
        if ($z->open($zipPath) !== true) throw new UpdateError('Dosya okunamadı. Gönderilen güncelleme .zip paketini olduğu gibi yükleyin.');
        try {
            $man = json_decode((string)$z->getFromName('GUNCELLEME.json'), true);
            if (!is_array($man) || ($man['app'] ?? '') !== self::APP || empty($man['version']) || !is_array($man['files'] ?? null))
                throw new UpdateError('Bu dosya bir PROFIT360 güncelleme paketi değil (GUNCELLEME.json yok ya da başka bir uygulamaya ait). Tam kurulum paketi buradan yüklenmez.');
            $files = [];
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = (string)$z->getNameIndex($i);
                if ($n === 'GUNCELLEME.json' || str_ends_with($n, '/')) continue;
                if ($e = self::pathError($n)) throw new UpdateError("Pakette izin verilmeyen dosya: $n ($e).");
                if (!isset($man['files'][$n])) throw new UpdateError("Pakette listede olmayan dosya: $n.");
                $data = $z->getFromIndex($i);
                if ($data === false) throw new UpdateError("Paketten okunamadı: $n.");
                if (!hash_equals((string)$man['files'][$n], hash('sha256', $data))) throw new UpdateError("Dosya bozuk ya da değiştirilmiş: $n. Paketi yeniden indirin.");
                $files[$n] = $data;
            }
            foreach (array_keys($man['files']) as $n) if (!isset($files[$n])) throw new UpdateError("Pakette eksik dosya: $n.");
            if (!$files) throw new UpdateError('Paket boş.');
            return [$man, $files];
        } finally { $z->close(); }
    }

    private function versionCheck(array $man, bool $force): void
    {
        $from = $this->current(); $to = (string)$man['version'];
        if (!$force && $from !== 'bilinmiyor' && version_compare(self::core($to), self::core($from), '<'))
            throw new UpdateError("Bu paket ($to) kurulu sürümden ($from) eski. Eski sürüme dönmek için “Geri al”ı kullanın.");
        if (!empty($man['min']) && $from !== 'bilinmiyor' && version_compare(self::core($from), self::core((string)$man['min']), '<'))
            throw new UpdateError("Bu paket en az {$man['min']} sürümüne kurulur; kurulu sürüm $from. Önce ara sürümü yükleyin.");
    }

    /** 1. adım: doğrula ve sakla. */
    public function stage(string $tmp, bool $isUpload = true): array
    {
        [$man, $files] = $this->inspect($tmp);
        $this->versionCheck($man, false);
        $ch = 0; $nw = 0; $same = 0;
        foreach ($files as $n => $data) { $a = $this->root . '/' . $n; if (!is_file($a)) $nw++; elseif ((string)file_get_contents($a) === $data) $same++; else $ch++; }
        $this->ensureDir();
        $ok = $isUpload ? @move_uploaded_file($tmp, $this->staged()) : @copy($tmp, $this->staged());
        if (!$ok && !@copy($tmp, $this->staged())) throw new UpdateError('Paket sunucuya kaydedilemedi (storage/updates yazma izni).');
        return ['from' => $this->current(), 'to' => (string)$man['version'], 'commit' => $man['commit'] ?? null, 'changed' => $ch, 'new' => $nw, 'same' => $same,
            'notes' => mb_substr((string)($man['notes'] ?? ''), 0, 4000), 'preflight' => $this->preflight()];
    }

    public function stagedInfo(): ?array
    {
        if (!is_file($this->staged())) return null;
        try { [$man] = $this->inspect($this->staged()); return ['to' => (string)$man['version'], 'at' => date('Y-m-d H:i:s', (int)filemtime($this->staged())), 'notes' => mb_substr((string)($man['notes'] ?? ''), 0, 4000)]; }
        catch (Throwable) { @unlink($this->staged()); return null; }
    }
    public function discard(): void { @unlink($this->staged()); }

    /** Sunucu koşulları: yedek için mysqldump çalıştırılabilmeli, dosyalar yazılabilmeli. */
    public function preflight(): array
    {
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        $proc = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
        $free = @disk_free_space($this->root);
        return ['proc_open' => $proc, 'zip' => class_exists(ZipArchive::class), 'disk_free_gb' => $free === false ? null : round($free / 1024 ** 3, 1),
            'ok' => $proc && class_exists(ZipArchive::class) && ($free === false || $free > 512 * 1024 ** 2),
            'message' => !$proc ? 'Sunucuda proc_open kapalı: veritabanı yedeği panelden alınamaz. Terminal yöntemini (bin/update.sh) kullanın.' : null];
    }

    /** 2. adım: bakım → veritabanı yedeği → dosya yedeği → yazım. */
    public function apply(string $user, bool $force = false): array
    {
        if (!is_file($this->staged())) throw new UpdateError('Bekleyen paket yok. Dosyayı yeniden seçin.');
        @set_time_limit(0); ignore_user_abort(true);
        $this->log(['state' => 'basladi', 'step' => 'dogrula', 'by' => $user, 'from' => $this->current(), 'error' => '']);
        try {
            [$man, $files] = $this->inspect($this->staged());
            $this->versionCheck($man, $force);
            $pf = $this->preflight();
            if (!$pf['ok']) throw new UpdateError($pf['message'] ?? 'Sunucu ön kontrolü başarısız (disk / zip).');
            $from = $this->current(); $to = (string)$man['version'];
            $bad = [];
            foreach (array_keys($files) as $n) { $a = $this->root . '/' . $n; $d = dirname($a); while (!is_dir($d)) $d = dirname($d);
                if ((is_file($a) && !is_writable($a)) || !is_writable($d)) $bad[] = $n; }
            if ($bad) throw new UpdateError('Şu dosyalara yazılamıyor (izinleri 644 / klasörleri 755 yapın): ' . implode(', ', array_slice($bad, 0, 8)) . (count($bad) > 8 ? ' …' : ''));

            $mflag = $this->root . '/storage/.maintenance';
            @file_put_contents($mflag, "panel-update $from -> $to " . date('c'));
            $this->log(['to' => $to, 'step' => 'veritabani-yedegi']);
            try { $b = Backup::run(null, 14); }
            catch (Throwable $e) { @unlink($mflag); throw new UpdateError('Veritabanı yedeği ALINAMADI; güncelleme durduruldu, hiçbir dosya değiştirilmedi: ' . $e->getMessage()); }

            $id = date('Ymd-His') . '-' . preg_replace('/[^0-9a-z.]/i', '', $to);
            $bk = $this->dir() . '/' . $id;
            if (!@mkdir($bk . '/dosyalar', 0700, true)) { @unlink($mflag); throw new UpdateError('Yedek klasörü oluşturulamadı.'); }
            $changed = []; $new = []; $same = 0;
            foreach ($files as $n => $data) {
                $a = $this->root . '/' . $n;
                if (is_file($a)) { $old = (string)file_get_contents($a); if ($old === $data) { $same++; continue; }
                    $this->log(['step' => 'dosya-yedegi', 'file' => $n]); $this->write($bk . '/dosyalar/' . $n . '.yedek', $old); $changed[] = $n; }
                else $new[] = $n;
            }
            $meta = ['id' => $id, 'from' => $from, 'to' => $to, 'at' => date('Y-m-d H:i:s'), 'by' => $user, 'changed' => $changed, 'new' => $new, 'same' => $same,
                'db_backup' => $b['dir'] ?? null, 'notes' => mb_substr((string)($man['notes'] ?? ''), 0, 4000), 'state' => 'dosyalar_yaziliyor', 'rolled_back' => null, 'migrations' => []];
            $this->saveMeta($bk, $meta);
            $done = [];
            try { foreach (array_merge($changed, $new) as $n) { $this->log(['step' => 'yaz', 'file' => $n]); $this->write($this->root . '/' . $n, $files[$n]); $done[] = $n; } }
            catch (Throwable $e) {
                foreach ($done as $n) { $bf = $bk . '/dosyalar/' . $n . '.yedek'; is_file($bf) ? @$this->write($this->root . '/' . $n, (string)file_get_contents($bf)) : @unlink($this->root . '/' . $n); }
                $meta['state'] = 'geri_alindi'; $meta['rolled_back'] = date('Y-m-d H:i:s') . ' (otomatik: ' . $e->getMessage() . ')'; $this->saveMeta($bk, $meta);
                @unlink($mflag);
                throw new UpdateError('Dosya yazımı yarıda kaldı ve geri alındı: ' . $e->getMessage());
            }
            $meta['state'] = 'dosyalar_yazildi'; $this->saveMeta($bk, $meta);
            @unlink($this->staged());
            $this->log(['state' => 'dosyalar_yazildi', 'step' => 'migration-bekliyor', 'id' => $id, 'file' => '']);
            Audit::log('system.update.files_written', "update:$id", ['from' => $from, 'to' => $to, 'changed' => count($changed), 'new' => count($new), 'db_backup' => $meta['db_backup']]);
            $this->opcacheReset();
            return ['id' => $id, 'from' => $from, 'to' => $to, 'changed' => count($changed), 'new' => count($new), 'same' => $same, 'db_backup' => $meta['db_backup'], 'next' => 'finalize'];
        } catch (Throwable $e) {
            $this->log(['state' => 'hata', 'error' => $e->getMessage()]);
            throw $e instanceof UpdateError ? $e : new UpdateError($e->getMessage());
        }
    }

    /** 3. adım (yeni istek, yeni kod): migration'lar → yeniden hesap → bakım kapanır. */
    public function finalize(string $id, string $user): array
    {
        $bk = $this->bkDir($id); $meta = $this->meta($bk);
        if ($meta['state'] === 'tamam') return $meta;
        if ($meta['state'] !== 'dosyalar_yazildi' && $meta['state'] !== 'migration_hatasi') throw new UpdateError('Bu güncelleme sonlandırılamaz (durum: ' . $meta['state'] . ').');
        @set_time_limit(0); ignore_user_abort(true);
        $this->log(['state' => 'migration', 'step' => 'veritabani-guncellemesi', 'id' => $id]);
        $ran = [];
        try {
            $p = Database::platform();
            foreach (Migrator::run($p, 'platform') as $m) $ran[] = "platform: $m";
            Tenant::each(function ($c) use (&$ran) { foreach (Migrator::run(Database::forTenantDb((string)$c['db_name']), 'tenant') as $m) $ran[] = "firma {$c['id']}: $m"; });
        } catch (Throwable $e) {
            $meta['state'] = 'migration_hatasi'; $meta['migrations'] = $ran; $meta['error'] = mb_substr($e->getMessage(), 0, 1000); $this->saveMeta($bk, $meta);
            $this->log(['state' => 'hata', 'error' => 'Veritabanı güncellemesi başarısız: ' . $meta['error'] . ' — bakım modu AÇIK. “Geri al (veritabanı dahil)” önerilir.']);
            Audit::log('system.update.migration_failed', "update:$id", ['error' => $meta['error']]);
            throw new UpdateError('Veritabanı güncellemesi başarısız; bakım modu açık bırakıldı. “Geri al (veritabanı dahil)” ile güncelleme öncesine dönebilirsiniz. Hata: ' . $meta['error']);
        }
        $n = 0;
        Tenant::each(function ($c) use (&$n) {
            Queue::push('profit.recalculate_range', ['from' => '2000-01-01', 'to' => date('Y-m-d'), 'reason' => 'engine_update'], (int)$c['id'], 'recalc-all:' . $c['id']); $n++;
        });
        @unlink($this->root . '/storage/.maintenance');
        $meta['state'] = 'tamam'; $meta['migrations'] = $ran; $meta['finished_at'] = date('Y-m-d H:i:s'); unset($meta['error']); $this->saveMeta($bk, $meta);
        $this->prune();
        $this->log(['state' => 'tamam', 'step' => 'bitti', 'migrations' => count($ran), 'recalc_companies' => $n]);
        Audit::log('system.update.completed', "update:$id", ['from' => $meta['from'], 'to' => $meta['to'], 'migrations' => $ran, 'by' => $user]);
        return $meta;
    }

    /** Geri al: dosyalar (+ isteğe bağlı veritabanları güncelleme öncesi yedeğe). */
    public function rollback(string $id, string $user, bool $withDb): array
    {
        $bk = $this->bkDir($id); $meta = $this->meta($bk);
        if ($meta['rolled_back']) throw new UpdateError('Bu güncelleme zaten geri alınmış.');
        $later = array_filter($this->history(), fn($m) => $m['id'] > $id && !$m['rolled_back']);
        if ($later) throw new UpdateError('Önce daha sonra yüklenen güncellemeleri geri alın (' . implode(', ', array_column($later, 'to')) . ').');
        if ($withDb && (empty($meta['db_backup']) || !glob($meta['db_backup'] . '/*.sql.gz'))) throw new UpdateError('Bu güncellemenin veritabanı yedeği bulunamadı.');
        @set_time_limit(0); ignore_user_abort(true);
        $mflag = $this->root . '/storage/.maintenance';
        @file_put_contents($mflag, "panel-rollback $id " . date('c'));
        if ($withDb) foreach (glob($meta['db_backup'] . '/*.sql.gz') as $f) Backup::restore($f, basename($f, '.sql.gz'), true, true);
        foreach ($meta['changed'] as $n) { $bf = $bk . '/dosyalar/' . $n . '.yedek'; if (is_file($bf) && !self::pathError($n)) $this->write($this->root . '/' . $n, (string)file_get_contents($bf)); }
        foreach ($meta['new'] as $n) if (!self::pathError($n)) @unlink($this->root . '/' . $n);
        // eski sürümün VERSION dosyası yedekte yoksa (ilk sürümler) metinle yazılır
        if (!in_array('VERSION', $meta['changed'], true)) @file_put_contents($this->root . '/VERSION', $meta['from'] . "\n");
        $meta['rolled_back'] = date('Y-m-d H:i:s') . ' · ' . $user . ($withDb ? ' · veritabanı dahil' : ''); $meta['state'] = 'geri_alindi';
        $this->saveMeta($bk, $meta);
        @unlink($mflag);
        $this->log(['state' => 'geri_alindi', 'id' => $id, 'error' => '']);
        Audit::log('system.update.rolled_back', "update:$id", ['with_db' => $withDb, 'to' => $meta['from']]);
        $this->opcacheReset();
        return $meta;
    }

    public function history(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*/bilgi.json') ?: [] as $f) {
            $m = json_decode((string)file_get_contents($f), true);
            if (!is_array($m)) continue;
            $m['files'] = count($m['changed']) + count($m['new']); unset($m['changed'], $m['new']);
            $out[] = $m;
        }
        usort($out, fn($a, $b) => strcmp($b['id'], $a['id']));
        return $out;
    }

    private function bkDir(string $id): string
    {
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-z.]+$/i', $id) || !is_file($this->dir() . "/$id/bilgi.json")) throw new UpdateError('Güncelleme kaydı bulunamadı.');
        return $this->dir() . "/$id";
    }
    private function meta(string $bk): array { $m = json_decode((string)file_get_contents($bk . '/bilgi.json'), true); if (!is_array($m)) throw new UpdateError('Güncelleme kaydı okunamadı.'); return $m; }
    private function saveMeta(string $bk, array $m): void { file_put_contents($bk . '/bilgi.json', json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }

    private function write(string $abs, string $data): void
    {
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new UpdateError('Klasör oluşturulamadı: ' . $this->rel($dir));
        $tmp = $abs . '.upd-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $data) !== strlen($data)) { @unlink($tmp); throw new UpdateError('Dosya yazılamadı: ' . $this->rel($abs) . ' (yazma izni / disk kotası).'); }
        @chmod($tmp, str_ends_with($abs, '.sh') ? 0755 : 0644);
        if (!@rename($tmp, $abs)) { @unlink($tmp); throw new UpdateError('Dosya değiştirilemedi: ' . $this->rel($abs)); }
        if (str_ends_with($abs, '.php') && function_exists('opcache_invalidate') && !in_array(realpath($abs), get_included_files(), true)) @opcache_invalidate($abs, false);
    }
    private function rel(string $abs): string { return ltrim(substr($abs, strlen($this->root)), '/'); }
    private function opcacheReset(): void
    {
        if (!function_exists('opcache_reset')) return;
        register_shutdown_function(static function () { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); @opcache_reset(); });
    }
    private function prune(): void
    {
        foreach (array_slice($this->history(), self::KEEP) as $m) $this->rrmdir($this->dir() . '/' . $m['id']);
    }
    private function rrmdir(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) ? $this->rrmdir($f) : @unlink($f); @rmdir($d); }

    public function limits(): array
    {
        $b = function (string $v): int { $n = (int)$v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n)); };
        return ['max_upload_mb' => intdiv(min($b((string)ini_get('upload_max_filesize')), $b((string)ini_get('post_max_size'))), 1 << 20)];
    }
}
