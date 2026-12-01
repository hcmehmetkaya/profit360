<?php
// SALT-OKUNUR sağlık ve sürüm raporu. Hiçbir şey yazmaz/değiştirmez; sır yazdırmaz.
//   php bin/doctor.php            → insan okunur rapor (çıkış kodu: 0 sorun yok, 1 uyarı, 2 kritik)
//   php bin/doctor.php --json     → makine okunur
//   php bin/doctor.php --preflight → yalnız güncelleme öncesi kontroller (PHP, eklentiler, veritabanı, disk, yazma izinleri)
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use Profit360\Core\FeatureFlags;

$json = in_array('--json', $argv, true);
$pre = in_array('--preflight', $argv, true);
$root = dirname(__DIR__);
$res = [];   // [bölüm, durum ok|warn|crit|info, mesaj]
$add = function (string $sec, string $st, string $msg) use (&$res) { $res[] = [$sec, $st, $msg]; };
$age = fn(?int $ts) => $ts === null ? 'hiç' : (time() - $ts < 120 ? (time() - $ts) . ' sn önce' : (time() - $ts < 7200 ? intdiv(time() - $ts, 60) . ' dk önce' : intdiv(time() - $ts, 3600) . ' sa önce'));

// --- sürüm
$ver = is_file("$root/VERSION") ? trim((string)file_get_contents("$root/VERSION")) : null;
$man = is_file("$root/MANIFEST.json") ? json_decode((string)file_get_contents("$root/MANIFEST.json"), true) : null;
$add('Sürüm', $ver ? 'info' : 'warn', 'Kurulu sürüm: ' . ($ver ?? 'VERSION dosyası yok') . ($man ? " · commit {$man['commit']} · paket {$man['built_at']}" : ''));

// --- PHP ve eklentiler
$add('PHP', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'crit', 'PHP ' . PHP_VERSION . ' (en az 8.1)');
foreach (['pdo_mysql', 'sodium', 'mbstring', 'zip', 'curl', 'json', 'openssl', 'zlib'] as $ext)
    if (!extension_loaded($ext)) $add('PHP', 'crit', "Eksik eklenti: $ext");
if (!array_filter($res, fn($r) => $r[0] === 'PHP' && $r[1] === 'crit')) $add('PHP', 'ok', 'Gerekli eklentiler yüklü (pdo_mysql, sodium, mbstring, zip, curl, json, openssl, zlib)');
if (!is_file("$root/vendor/autoload.php")) $add('PHP', 'crit', 'vendor/autoload.php yok (paket eksik)');
if (!is_file("$root/public/app/index.html")) $add('PHP', 'crit', 'public/app/index.html yok (panel derlemesi eksik)');

// --- yapılandırma ve dosya izinleri
$cfg = "$root/config/config.php";
if (!is_file($cfg)) $add('Yapılandırma', 'crit', 'config/config.php yok');
else {
    $perm = fileperms($cfg) & 0777;
    $add('Yapılandırma', ($perm & 0077) ? 'warn' : 'ok', sprintf('config/config.php izinleri %o%s', $perm, ($perm & 0077) ? ' — 600 olmalı' : ''));
    $key = (string)Config::get('app_key');
    $add('Yapılandırma', $key !== '' && !str_starts_with($key, 'BURAYA') ? 'ok' : 'crit', 'Uygulama anahtarı (app_key) ' . ($key !== '' && !str_starts_with($key, 'BURAYA') ? 'tanımlı' : 'TANIMSIZ / örnek değer'));
    $add('Yapılandırma', 'info', 'Ortam: ' . Config::get('env', '?') . ' · adres: ' . Config::get('app_url', '?'));
    $add('Yapılandırma', Config::get('session.secure') === false ? 'warn' : 'ok', 'Oturum çerezi secure: ' . (Config::get('session.secure') === false ? 'KAPALI (HTTPS ortamında açın)' : 'açık'));
}
$storage = rtrim((string)Config::get('storage', "$root/storage"), '/');
foreach (['logs', 'cache', 'exports', 'uploads', 'backups'] as $d)
    if (!is_dir("$storage/$d") || !is_writable("$storage/$d")) $add('Dosyalar', 'crit', "Yazılamıyor: storage/$d");
$free = @disk_free_space($storage);
if ($free !== false) $add('Dosyalar', $free < 1024 ** 3 ? 'crit' : ($free < 5 * 1024 ** 3 ? 'warn' : 'ok'), 'Boş disk: ' . round($free / 1024 ** 3, 1) . ' GB');
$add('Dosyalar', FeatureFlags::maintenance() ? 'warn' : 'ok', 'Bakım modu ' . (FeatureFlags::maintenance() ? 'AÇIK' . (is_file(FeatureFlags::maintenanceFile()) ? ' (dosya bayrağı: güncelleme yarıda kalmış olabilir)' : ' (panelden)') : 'kapalı'));

// --- veritabanı ve migration
try {
    $pdb = Database::platform();
    $add('Veritabanı', 'ok', 'Platform veritabanına bağlanıldı (' . $pdb->val("SELECT VERSION()") . ')');
    $pend = Migrator::pending($pdb, 'platform');
    $add('Veritabanı', $pend ? 'warn' : 'ok', 'Platform bekleyen migration: ' . ($pend ? implode(', ', $pend) : 'yok'));
    $companies = $pdb->all("SELECT id, slug, db_name, is_demo FROM companies WHERE status<>'deleted' AND db_name IS NOT NULL ORDER BY id");
    $tp = 0; $bad = [];
    foreach ($companies as $c) {
        try {
            $tdb = Database::forTenantDb((string)$c['db_name']);
            $p = Migrator::pending($tdb, 'tenant');
            if ($p) { $tp++; $bad[] = $c['slug'] . ' (' . count($p) . ')'; }
        } catch (Throwable $e) { $bad[] = $c['slug'] . ' (bağlanılamadı)'; $tp++; }
    }
    $add('Veritabanı', $tp ? 'warn' : 'ok', count($companies) . ' firma veritabanı; bekleyen migration olan: ' . ($bad ? implode(', ', array_slice($bad, 0, 10)) : 'yok'));
} catch (Throwable $e) {
    $add('Veritabanı', 'crit', 'Veritabanına bağlanılamadı: ' . mb_substr($e->getMessage(), 0, 160));
    $pdb = null; $companies = [];
}

if (!$pre && $pdb) {
    // --- arka plan süreçleri
    $hb = fn(string $n) => is_file("$storage/cache/$n.heartbeat") ? (int)file_get_contents("$storage/cache/$n.heartbeat") : null;
    $w = $hb('worker'); $c = $hb('cron');
    $add('Arka plan', $w !== null && time() - $w < 300 ? 'ok' : 'crit', 'Worker son çalışma: ' . $age($w) . ($w === null ? ' (cron satırı: * * * * * php bin/worker.php)' : ''));
    $add('Arka plan', $c !== null && time() - $c < 300 ? 'ok' : 'crit', 'Zamanlayıcı (cron.php) son çalışma: ' . $age($c) . ($c === null ? ' (cron satırı: * * * * * php bin/cron.php)' : ''));
    $q = $pdb->one("SELECT SUM(status='queued' AND run_at<=NOW()) due, SUM(status='running') running, SUM(status='dead' AND finished_at > NOW() - INTERVAL 1 DAY) dead24,
        MIN(IF(status='queued' AND run_at<=NOW(), run_at, NULL)) oldest, SUM(status='running' AND locked_at < NOW() - INTERVAL 15 MINUTE) stale FROM jobs");
    $oldest = $q['oldest'] ? strtotime((string)$q['oldest']) : null;
    $add('Arka plan', $oldest !== null && time() - $oldest > 900 ? 'warn' : 'ok', "Kuyruk: bekleyen {$q['due']}, çalışan {$q['running']}" . ($oldest ? ', en eski bekleyen ' . $age($oldest) : ''));
    if ((int)$q['stale']) $add('Arka plan', 'warn', "15 dakikadan uzun süredir 'running' iş: {$q['stale']} (worker çökmüş olabilir)");
    $add('Arka plan', (int)$q['dead24'] ? 'warn' : 'ok', "Son 24 saatte kalıcı başarısız iş: " . (int)$q['dead24']);
    foreach ($pdb->all("SELECT type, COUNT(*) n, MAX(LEFT(last_error, 160)) err FROM jobs WHERE status='dead' AND finished_at > NOW() - INTERVAL 1 DAY GROUP BY type ORDER BY n DESC LIMIT 5") as $r)
        $add('Arka plan', 'warn', "  {$r['type']}: {$r['n']} × " . preg_replace('/\s+/', ' ', (string)$r['err']));

    // --- mağaza senkronizasyonu
    foreach ($companies as $co) {
        if ((int)$co['is_demo']) continue;
        try {
            $tdb = Database::forTenantDb((string)$co['db_name']);
            foreach ($tdb->all("SELECT id, name, marketplace, status FROM stores WHERE deleted_at IS NULL") as $s) {
                $last = $tdb->one("SELECT status, started_at, finished_at, LEFT(COALESCE(error,''),160) error FROM sync_runs WHERE store_id=? ORDER BY id DESC LIMIT 1", [$s['id']]);
                $ok = $tdb->val("SELECT MAX(finished_at) FROM sync_runs WHERE store_id=? AND status IN ('success','partial')", [$s['id']]);
                $okTs = $ok ? strtotime((string)$ok) : null;
                $st = $s['status'] !== 'active' ? 'crit' : ($okTs === null || time() - $okTs > 3 * 3600 ? 'warn' : 'ok');
                $add('Senkronizasyon', $st, "{$co['slug']} / {$s['name']} ({$s['marketplace']}, {$s['status']}): son başarılı " . $age($okTs)
                    . ($last && in_array($last['status'], ['failed', 'partial'], true) && $last['error'] !== '' ? " · son hata: {$last['error']}" : ''));
            }
            if ($tdb->val("SHOW TABLES LIKE 'buybox_status'")) {
                $b = $tdb->one("SELECT COUNT(*) n, MAX(checked_at) t FROM buybox_status");
                if ((int)$b['n']) $add('Senkronizasyon', 'info', "{$co['slug']}: buybox {$b['n']} barkod, son kontrol " . $age(strtotime((string)$b['t'])));
            }
        } catch (Throwable $e) { $add('Senkronizasyon', 'warn', "{$co['slug']}: okunamadı (" . mb_substr($e->getMessage(), 0, 100) . ')'); }
    }

    // --- yedek
    $dirs = glob("$storage/backups/*", GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    $lastB = $dirs ? filemtime($dirs[0]) : null;
    $add('Yedek', $lastB !== null && time() - $lastB < 36 * 3600 ? 'ok' : 'warn', 'Son yedek: ' . ($dirs ? basename($dirs[0]) . ' (' . $age($lastB) . ')' : 'yok') . ' · gece yedeği cron: 30 2 * * * php bin/backup.php --keep=14');
    $rel = glob("$storage/releases/*.tar.gz") ?: [];
    $add('Yedek', 'info', 'Kod geri dönüş arşivi: ' . ($rel ? count($rel) . ' adet, en yenisi ' . basename(max($rel)) : 'yok (ilk güvenli güncellemeden sonra oluşur)'));
}

$worst = 0;
foreach ($res as $r) $worst = max($worst, ['ok' => 0, 'info' => 0, 'warn' => 1, 'crit' => 2][$r[1]]);
if ($json) { echo json_encode(['status' => ['ok', 'warn', 'crit'][$worst], 'checks' => array_map(fn($r) => ['section' => $r[0], 'status' => $r[1], 'message' => $r[2]], $res)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n"; exit($worst); }
$icon = ['ok' => '✓', 'info' => '•', 'warn' => '!', 'crit' => '✗'];
$sec = '';
echo "PROFIT360 sağlık raporu — " . date('d.m.Y H:i') . ($pre ? ' (güncelleme öncesi kontrol)' : '') . "\n";
foreach ($res as [$s, $st, $m]) {
    if ($s !== $sec) { echo "\n[$s]\n"; $sec = $s; }
    echo "  {$icon[$st]} $m\n";
}
echo "\nSonuç: " . ['✓ sorun yok', '! uyarılar var', '✗ KRİTİK sorun var'][$worst] . "\n";
exit($worst);
