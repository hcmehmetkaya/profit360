<?php
// Super admin oluşturma / yetkilendirme: php bin/create-superadmin.php <e-posta> "<Ad Soyad>" [şifre]
// Şifre verilmezse terminalden gizli olarak sorulur. Kullanıcı varsa şifresi DEĞİŞTİRİLMEZ, yalnız is_superadmin=1 yapılır.
// Super admin bir kullanıcı bayrağıdır (users.is_superadmin); firma üyeliği gerektirmez.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Modules\Platform\IdentityService;

[$email, $name, $pass] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? null];
$email = IdentityService::normalizeEmail($email);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen(trim($name)) < 2) { fwrite(STDERR, "Kullanım: php bin/create-superadmin.php <e-posta> \"<Ad Soyad>\" [şifre]\n"); exit(2); }
$db = Database::platform();
$u = $db->one("SELECT * FROM users WHERE email=?", [$email]);
Audit::context(null, 'system', 'cli', 'create-superadmin');
if ($u) {
    $db->q("UPDATE users SET is_superadmin=1, status='active', updated_at=NOW() WHERE id=?", [$u['id']]);
    Audit::log('admin.superadmin_granted', 'user:' . $u['id'], ['via' => 'cli'], null);
    echo "Mevcut kullanıcı super admin yapıldı: $email (şifre değiştirilmedi)\n";
    exit(0);
}
if ($pass === null) {
    if (!stream_isatty(STDIN)) { fwrite(STDERR, "Şifreyi argüman olarak verin ya da etkileşimli terminalde çalıştırın.\n"); exit(2); }
    echo 'Şifre: '; @system('stty -echo'); $pass = trim((string)fgets(STDIN)); @system('stty echo'); echo "\n";
    echo 'Şifre (tekrar): '; @system('stty -echo'); $again = trim((string)fgets(STDIN)); @system('stty echo'); echo "\n";
    if ($pass !== $again) { fwrite(STDERR, "Şifreler eşleşmiyor.\n"); exit(1); }
}
if ($m = IdentityService::validatePassword($pass, $email)) { fwrite(STDERR, $m . "\n"); exit(1); }
$now = date('Y-m-d H:i:s');
$id = $db->insert('users', ['email' => $email, 'name' => mb_substr(trim($name), 0, 160), 'password_hash' => IdentityService::hash($pass), 'email_verified_at' => $now,
    'is_superadmin' => 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
Audit::log('admin.superadmin_created', "user:$id", ['via' => 'cli'], null);
echo "Super admin oluşturuldu: $email (#$id)\n";
