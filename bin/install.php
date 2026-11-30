<?php
// PROFIT360 kurulum sihirbazı (sunucuda, cPanel → Terminal ya da SSH ile):
//   php bin/install.php
// Yapılanlar: ortam kontrolü → veritabanı bağlantısı ve CREATE DATABASE yetkisi testi → config/config.php (app_key üretilir)
//            → migration'lar → super admin hesabı → cron satırları.
// Şifreler ekranda gizli girilir, hiçbir yere yazdırılmaz. config.php zaten varsa durur (--reconfigure ile üzerine yazılır).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use Profit360\Core\Tenant;

function say(string $s = ''): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, "\n✗ $s\n"); exit(1); }
function ask(string $q, string $def = '', bool $secret = false): string
{
    fwrite(STDOUT, $q . ($def !== '' ? " [$def]" : '') . ': ');
    $tty = $secret && function_exists('shell_exec') && trim((string)@shell_exec('test -t 0 && echo y')) === 'y';
    if ($tty) @shell_exec('stty -echo');
    $v = fgets(STDIN);
    if ($tty) { @shell_exec('stty echo'); fwrite(STDOUT, PHP_EOL); }
    $v = trim((string)$v);
    return $v === '' ? $def : $v;
}

say('══ KOBIFIX PROFIT360 kurulum ══');
$cfgFile = $root . '/config/config.php';
if (is_file($cfgFile) && !in_array('--reconfigure', $argv, true)) fail('config/config.php zaten var. Güncelleme için: php bin/migrate.php  (yeniden yapılandırma: --reconfigure)');

// 1) ortam
say("\n1) Ortam kontrolü");
if (PHP_VERSION_ID < 80100) fail('PHP 8.1 veya üstü gerekli. Şu an: ' . PHP_VERSION . ' (cPanel → MultiPHP Manager).');
$missing = array_filter(['pdo_mysql', 'sodium', 'mbstring', 'zip', 'curl', 'json', 'openssl'], fn($e) => !extension_loaded($e));
if ($missing) fail('Eksik PHP eklentileri: ' . implode(', ', $missing) . ' (WHM → EasyApache 4 → PHP Extensions).');
if (!is_file($root . '/public/app/index.html')) say('  ! Panel derlemesi (public/app) bulunamadı — kurulum paketini kullandığınızdan emin olun.');
foreach (['storage/logs', 'storage/cache', 'storage/exports', 'storage/uploads', 'storage/backups'] as $d) { @mkdir("$root/$d", 0750, true); if (!is_writable("$root/$d")) fail("$d yazılabilir değil."); }
say('  ✓ PHP ' . PHP_VERSION . ', eklentiler ve storage tamam');

// 2) ayarlar
say("\n2) Ayarlar (Enter = köşeli parantez içindeki varsayılan)");
$env = ask('Ortam (staging / production)', 'staging');
if (!in_array($env, ['staging', 'production'], true)) fail('Ortam staging ya da production olmalı.');
$url = rtrim(ask('Uygulama adresi', $env === 'production' ? 'https://profit.kobifix360.com' : 'https://profit-staging.kobifix360.com'), '/');
if (!preg_match('#^https://[a-z0-9.-]+$#', $url)) fail('Adres https:// ile başlamalı, sonda yol olmamalı.');
$prefix = ask('Veritabanı öneki (yalnız küçük harf, rakam, _ ; sonu _ ile biter)', $env === 'production' ? 'p360_' : 'p360s_');
if (!preg_match('/^[a-z][a-z0-9_]{1,20}_$/', $prefix)) fail('Geçersiz önek.');
$db = ['host' => ask('MySQL sunucusu', 'localhost'), 'port' => (int)ask('MySQL portu', '3306'), 'user' => ask('MySQL kullanıcısı', rtrim($prefix, '_') . 'app')];
$db['pass'] = ask('MySQL şifresi (görünmez)', '', true);
$db['platform'] = $prefix . 'platform';
$db['tenant_prefix'] = $prefix . 't_';

// 3) veritabanı testi
say("\n3) Veritabanı testi");
Config::load(['env' => $env, 'app_url' => $url, 'app_key' => base64_encode(random_bytes(32)), 'db' => $db]);
try { $srv = Database::server(); } catch (Throwable $e) { fail('Bağlanılamadı: ' . preg_replace('/using password.*$/', '', $e->getMessage())); }
$ver = (string)$srv->query('SELECT VERSION()')->fetchColumn();
say("  ✓ Bağlantı: $ver");
$isMaria = stripos($ver, 'mariadb') !== false; preg_match('/^(\d+)\.(\d+)/', $ver, $m); $mv = (int)$m[1] * 100 + (int)$m[2];
if (($isMaria && $mv < 1006) || (!$isMaria && $mv < 800)) say('  ! Önerilen: MySQL 8.0+ / MariaDB 10.6+. Bu sürümde iş kuyruğu tek worker ile güvenli modda çalışır.');
try { $srv->exec("CREATE DATABASE `{$prefix}kurulum_testi`"); $srv->exec("DROP DATABASE `{$prefix}kurulum_testi`"); }
catch (Throwable $e) { fail("Kullanıcının '{$prefix}' önekli veritabanı oluşturma yetkisi yok. WHM → phpMyAdmin'de rehberdeki GRANT komutunu çalıştırın."); }
say("  ✓ '{$prefix}*' veritabanı oluşturma yetkisi var");

// 4) e-posta
say("\n4) E-posta");
$mail = ['driver' => 'log', 'from' => ask('Gönderen adres', 'bildirim@kobifix360.com'), 'from_name' => 'KOBIFIX PROFIT360', 'smtp' => []];
if (strtolower(ask('SMTP ile gerçek e-posta gönderilsin mi? (e/h)', 'e')) === 'e') {
    $mail['driver'] = 'smtp';
    $mail['smtp'] = ['host' => ask('SMTP sunucusu', 'mail.kobifix360.com'), 'port' => (int)ask('SMTP portu', '465')];
    $mail['smtp']['encryption'] = $mail['smtp']['port'] === 465 ? 'ssl' : 'tls';
    $mail['smtp']['username'] = ask('SMTP kullanıcısı', $mail['from']);
    $mail['smtp']['password'] = ask('SMTP şifresi (görünmez)', '', true);
}
$support = ask('Destek e-postası (sitede görünür)', 'destek@kobifix360.com');

// 5) config yaz
$appKey = base64_encode(random_bytes(32));
$cfg = ['env' => $env, 'app_url' => $url, 'app_key' => $appKey, 'db' => $db, 'session' => ['secure' => true], 'mail' => $mail, 'support_email' => $support,
    'billing' => ['trial_days' => 14, 'providers' => ['manual'], 'bank_info' => '', 'paytr' => ['test_mode' => true]], 'trusted_proxies' => []];
$php = "<?php\n// Kurulum sihirbazıyla üretildi: " . date('Y-m-d H:i') . ". Bu dosya gizlidir; yedeğini güvenli bir yerde saklayın.\n"
     . "// app_key KAYBEDİLİRSE pazaryeri API anahtarları çözülemez.\nreturn " . var_export($cfg, true) . ";\n";
if (file_put_contents($cfgFile, $php, LOCK_EX) === false) fail('config/config.php yazılamadı.');
@chmod($cfgFile, 0640);
say("\n  ✓ config/config.php yazıldı (izin 640)");

// 6) migration
say("\n5) Veritabanı tabloları");
Config::load();
Database::reset();
$srv = Database::server();
$srv->exec("CREATE DATABASE IF NOT EXISTS `{$db['platform']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$ran = Migrator::run(Database::platform(), 'platform');
\Profit360\Core\App::get();
Tenant::each(fn($c) => Migrator::run(Database::forTenantDb($c['db_name']), 'tenant'));
say('  ✓ ' . count($ran) . ' migration uygulandı');

// 7) super admin
say("\n6) Super Admin hesabı (SaaS yönetimi için)");
$email = mb_strtolower(ask('E-posta'));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Geçersiz e-posta.');
$name = ask('Ad soyad');
do {
    $p1 = ask('Şifre (en az 10 karakter, harf + rakam; görünmez)', '', true);
    $err = \Profit360\Modules\Platform\IdentityService::validatePassword($p1, $email);
    if (!$err && $p1 !== ask('Şifre tekrar', '', true)) $err = 'Şifreler eşleşmedi.';
    if ($err) say("  ! $err");
} while ($err);
$pdb = Database::platform(); $now = date('Y-m-d H:i:s');
if ($uid = $pdb->val("SELECT id FROM users WHERE email=?", [$email])) $pdb->q("UPDATE users SET is_superadmin=1, password_hash=?, updated_at=? WHERE id=?", [\Profit360\Modules\Platform\IdentityService::hash($p1), $now, $uid]);
else $pdb->insert('users', ['email' => $email, 'name' => $name ?: $email, 'password_hash' => \Profit360\Modules\Platform\IdentityService::hash($p1), 'is_superadmin' => 1,
    'email_verified_at' => $now, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
say('  ✓ Super admin hazır');

$php = PHP_BINARY && str_contains(PHP_BINARY, 'php') ? PHP_BINARY : '/usr/local/bin/php';
say("\n══ Kurulum tamamlandı ══");
say("\ncPanel → Cron Jobs → şu üç satırı ekleyin (\"Common Settings\" boş bırakıp alanlara elle):");
say("  * * * * *   $php $root/bin/cron.php >/dev/null 2>&1");
say("  * * * * *   $php $root/bin/worker.php >/dev/null 2>&1");
say("  15 2 * * *  $php $root/bin/backup.php >/dev/null 2>&1");
say("\nSonra tarayıcıda: $url/api/v1/health  →  {\"ok\":true}");
say("Panel: $url/app  ·  Super Admin: $url/app/admin");
say("\nÖNEMLİ: config/config.php dosyasını bilgisayarınıza indirip güvenli bir yerde saklayın (app_key içinde).");
