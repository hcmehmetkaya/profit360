<?php
declare(strict_types=1);

namespace Profit360\Modules\Platform;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Permissions;
use Profit360\Core\Auth\Session;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Mailer;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;
use Profit360\Modules\Billing\SubscriptionService;

/** Kullanıcı, firma, üyelik ve davet işlemleri. */
final class IdentityService
{
    public const MAX_FAILED_LOGINS = 5;
    public const LOCK_MINUTES = 15;

    public static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
    }

    public static function validatePassword(string $p, string $email = ''): ?string
    {
        if (mb_strlen($p) < 10) return 'Şifre en az 10 karakter olmalı.';
        if (mb_strlen($p) > 200) return 'Şifre çok uzun.';
        if (!preg_match('/[A-Za-zÇĞİÖŞÜçğıöşü]/u', $p) || !preg_match('/\d/', $p)) return 'Şifre en az bir harf ve bir rakam içermeli.';
        if ($email !== '' && stripos($p, explode('@', $email)[0]) !== false && mb_strlen(explode('@', $email)[0]) >= 4) return 'Şifre e-posta adresinizi içermemeli.';
        return null;
    }

    public static function normalizeEmail(string $e): string { return mb_strtolower(trim($e)); }

    public static function slugify(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'İ' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u']);
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return substr($s ?: 'firma', 0, 40);
    }

    /** Kayıt: kullanıcı + firma + izole veritabanı + 14 gün deneme. */
    public static function register(array $d, string $ip): array
    {
        $email = self::normalizeEmail((string)($d['email'] ?? ''));
        $name = trim((string)($d['name'] ?? ''));
        $company = trim((string)($d['company_name'] ?? ''));
        $pass = (string)($d['password'] ?? '');
        $err = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err['email'] = 'Geçerli bir e-posta adresi girin.';
        if (mb_strlen($name) < 2) $err['name'] = 'Adınızı ve soyadınızı girin.';
        if (mb_strlen($company) < 2) $err['company_name'] = 'Firma adını girin.';
        if ($m = self::validatePassword($pass, $email)) $err['password'] = $m;
        if (empty($d['accept_terms'])) $err['accept_terms'] = 'Kullanım koşullarını ve KVKK aydınlatma metnini onaylamanız gerekir.';
        if ($err) throw HttpError::validation($err);
        $db = Database::platform();
        if ($db->val("SELECT id FROM users WHERE email=?", [$email])) throw HttpError::validation(['email' => 'Bu e-posta adresiyle kayıtlı bir hesap var. Giriş yapın ya da şifrenizi sıfırlayın.']);
        $now = date('Y-m-d H:i:s');
        $uid = $db->insert('users', ['email' => $email, 'name' => mb_substr($name, 0, 160), 'password_hash' => self::hash($pass), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'last_login_ip' => $ip]);
        $cid = self::createCompany($uid, ['name' => $company, 'sector' => $d['sector'] ?? null, 'phone' => $d['phone'] ?? null]);
        self::sendVerification($uid);
        Audit::context($uid, 'user', $ip);
        Audit::log('auth.register', "user:$uid", ['company_id' => $cid], $cid);
        Session::login($uid, $cid);
        return ['user_id' => $uid, 'company_id' => $cid];
    }

    public static function createCompany(int $ownerId, array $d, bool $demo = false): int
    {
        $db = Database::platform(); $now = date('Y-m-d H:i:s');
        $base = self::slugify((string)$d['name']); $slug = $base; $i = 1;
        while ($db->val("SELECT id FROM companies WHERE slug=?", [$slug])) $slug = $base . '-' . (++$i);
        $cid = $db->insert('companies', [
            'slug' => $slug, 'name' => mb_substr((string)$d['name'], 0, 200), 'sector' => in_array($d['sector'] ?? null, ['trade', 'manufacturer', 'mixed'], true) ? $d['sector'] : null,
            'phone' => isset($d['phone']) ? mb_substr((string)$d['phone'], 0, 30) : null, 'status' => 'active', 'is_demo' => $demo ? 1 : 0,
            'onboarding' => json_encode(['started_at' => $now]), 'created_by' => $ownerId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('memberships', ['user_id' => $ownerId, 'company_id' => $cid, 'role' => 'owner', 'created_at' => $now]);
        Tenant::provision($cid);
        if (!$demo) SubscriptionService::startTrial($cid);
        return $cid;
    }

    public static function login(string $email, string $password, string $ip, string $ua): array
    {
        $db = Database::platform();
        $u = $db->one("SELECT * FROM users WHERE email=?", [self::normalizeEmail($email)]);
        $generic = new HttpError(401, 'invalid_credentials', 'E-posta adresi ya da şifre hatalı.');
        // kullanıcı var/yok bilgisi yanıt süresinden anlaşılmasın
        if (!$u || $u['status'] !== 'active') { password_verify($password, self::hash('zamanlama-esitleme')); throw $generic; }
        if ($u['locked_until'] && $u['locked_until'] > date('Y-m-d H:i:s')) throw new HttpError(423, 'account_locked', 'Çok sayıda hatalı deneme nedeniyle hesabınız ' . self::LOCK_MINUTES . ' dakika kilitlendi.');
        if (!password_verify($password, $u['password_hash'])) {
            $f = (int)$u['failed_logins'] + 1;
            $db->q("UPDATE users SET failed_logins=?, locked_until=? WHERE id=?", [$f >= self::MAX_FAILED_LOGINS ? 0 : $f, $f >= self::MAX_FAILED_LOGINS ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null, $u['id']]);
            Audit::context((int)$u['id'], 'user', $ip, $ua); Audit::log('auth.login_failed', 'user:' . $u['id'], ['attempt' => $f], null);
            throw $generic;
        }
        if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) $db->q("UPDATE users SET password_hash=? WHERE id=?", [self::hash($password), $u['id']]);
        $db->q("UPDATE users SET failed_logins=0, locked_until=NULL, last_login_at=NOW(), last_login_ip=? WHERE id=?", [$ip, $u['id']]);
        $cid = $db->val("SELECT m.company_id FROM memberships m JOIN companies c ON c.id=m.company_id WHERE m.user_id=? AND c.status IN ('active','suspended') ORDER BY c.is_demo, m.created_at LIMIT 1", [$u['id']]);
        Session::login((int)$u['id'], $cid ? (int)$cid : null);
        Audit::context((int)$u['id'], 'user', $ip, $ua); Audit::log('auth.login', 'user:' . $u['id'], [], $cid ? (int)$cid : null);
        return $u;
    }

    public static function issueToken(int $userId, string $kind, int $ttlMinutes): string
    {
        $t = Crypto::token(32);
        Database::platform()->q("UPDATE user_tokens SET used_at=NOW() WHERE user_id=? AND kind=? AND used_at IS NULL", [$userId, $kind]);
        Database::platform()->insert('user_tokens', ['user_id' => $userId, 'kind' => $kind, 'token_hash' => Crypto::hashToken($t), 'expires_at' => date('Y-m-d H:i:s', time() + $ttlMinutes * 60), 'created_at' => date('Y-m-d H:i:s')]);
        return $t;
    }

    public static function consumeToken(string $token, string $kind): int
    {
        $db = Database::platform();
        $r = $db->one("SELECT * FROM user_tokens WHERE token_hash=? AND kind=?", [Crypto::hashToken($token), $kind]);
        if (!$r || $r['used_at'] || $r['expires_at'] < date('Y-m-d H:i:s')) throw new HttpError(400, 'invalid_token', 'Bağlantının süresi dolmuş ya da daha önce kullanılmış. Yeni bir bağlantı isteyin.');
        $db->q("UPDATE user_tokens SET used_at=NOW() WHERE id=?", [$r['id']]);
        return (int)$r['user_id'];
    }

    public static function sendVerification(int $uid): void
    {
        $u = Database::platform()->one("SELECT * FROM users WHERE id=?", [$uid]);
        $t = self::issueToken($uid, 'verify', 60 * 48);
        $url = rtrim((string)Config::get('app_url'), '/') . '/app/verify-email?token=' . $t;
        Mailer::queue($u['email'], 'E-posta adresinizi doğrulayın', 'Hoş geldiniz, ' . $u['name'],
            '<p>PROFIT360 hesabınızı etkinleştirmek için e-posta adresinizi doğrulayın. Bağlantı 48 saat geçerlidir.</p>', $url, 'E-postamı doğrula');
    }

    public static function sendReset(string $email): void
    {
        $u = Database::platform()->one("SELECT * FROM users WHERE email=? AND status='active'", [self::normalizeEmail($email)]);
        if (!$u) return;                                     // hesap var/yok bilgisini sızdırma
        $t = self::issueToken((int)$u['id'], 'reset', 60);
        $url = rtrim((string)Config::get('app_url'), '/') . '/app/reset-password?token=' . $t;
        Mailer::queue($u['email'], 'Şifre sıfırlama', 'Şifrenizi sıfırlayın', '<p>Şifre sıfırlama talebinde bulundunuz. Bağlantı 60 dakika geçerlidir. Talebi siz yapmadıysanız bu e-postayı yok sayın.</p>', $url, 'Yeni şifre belirle');
    }

    public static function invite(array $company, int $byUser, string $email, string $role): array
    {
        $email = self::normalizeEmail($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw HttpError::validation(['email' => 'Geçerli bir e-posta girin.']);
        if (!isset(Permissions::ROLES[$role]) || $role === 'owner') throw HttpError::validation(['role' => 'Geçersiz rol.']);
        $db = Database::platform();
        if ($db->val("SELECT 1 FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.company_id=? AND u.email=?", [$company['id'], $email])) throw HttpError::validation(['email' => 'Bu kullanıcı zaten firmada.']);
        Entitlements::assertCanAddUser($company);
        $t = Crypto::token(32);
        $id = $db->insert('invitations', ['company_id' => $company['id'], 'email' => $email, 'role' => $role, 'token_hash' => Crypto::hashToken($t), 'invited_by' => $byUser,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')), 'created_at' => date('Y-m-d H:i:s')]);
        $url = rtrim((string)Config::get('app_url'), '/') . '/app/accept-invite?token=' . $t;
        Mailer::queue($email, $company['name'] . ' sizi PROFIT360\'a davet etti', 'Ekibe katılın',
            '<p><b>' . htmlspecialchars($company['name']) . '</b> firması sizi <b>' . Permissions::ROLES[$role]['label'] . '</b> rolüyle PROFIT360\'a davet etti. Davet 7 gün geçerlidir.</p>', $url, 'Daveti kabul et');
        Audit::log('users.invited', "invitation:$id", ['email' => $email, 'role' => $role]);
        return ['id' => $id, 'token' => Config::get('env') === 'testing' ? $t : null];
    }

    public static function acceptInvite(string $token, ?array $user, array $d, string $ip): array
    {
        $db = Database::platform();
        $inv = $db->one("SELECT * FROM invitations WHERE token_hash=?", [Crypto::hashToken($token)]);
        if (!$inv || $inv['accepted_at'] || $inv['revoked_at'] || $inv['expires_at'] < date('Y-m-d H:i:s')) throw new HttpError(400, 'invalid_token', 'Davet geçersiz ya da süresi dolmuş.');
        if ($user) {
            if (self::normalizeEmail($user['email']) !== $inv['email']) throw HttpError::forbidden('Bu davet başka bir e-posta adresine gönderilmiş.');
            $uid = (int)$user['id'];
        } else {
            $uid = (int)$db->val("SELECT id FROM users WHERE email=?", [$inv['email']]);
            if ($uid) throw new HttpError(409, 'login_required', 'Bu e-posta ile hesabınız var. Daveti kabul etmek için önce giriş yapın.');
            if ($m = self::validatePassword((string)($d['password'] ?? ''), $inv['email'])) throw HttpError::validation(['password' => $m]);
            if (mb_strlen(trim((string)($d['name'] ?? ''))) < 2) throw HttpError::validation(['name' => 'Adınızı girin.']);
            $uid = $db->insert('users', ['email' => $inv['email'], 'name' => trim((string)$d['name']), 'password_hash' => self::hash((string)$d['password']), 'email_verified_at' => date('Y-m-d H:i:s'),
                'status' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $db->q("INSERT IGNORE INTO memberships(user_id, company_id, role, created_at) VALUES(?,?,?,NOW())", [$uid, $inv['company_id'], $inv['role']]);
        $db->q("UPDATE invitations SET accepted_at=NOW() WHERE id=?", [$inv['id']]);
        Audit::context($uid, 'user', $ip); Audit::log('users.invite_accepted', "invitation:{$inv['id']}", [], (int)$inv['company_id']);
        Session::login($uid, (int)$inv['company_id']);
        return ['company_id' => (int)$inv['company_id']];
    }

    /** /auth/me yanıtı: frontend'in tek doğruluk kaynağı. */
    public static function me(array $user): array
    {
        $db = Database::platform();
        $companies = $db->all("SELECT c.id, c.name, c.slug, c.is_demo, c.status, m.role FROM memberships m JOIN companies c ON c.id=m.company_id WHERE m.user_id=? AND c.status IN ('active','suspended') ORDER BY c.is_demo, c.name", [$user['id']]);
        $cid = Session::get('cid'); $active = null;
        foreach ($companies as $c) if ((int)$c['id'] === (int)$cid) $active = $c;
        $out = [
            'user' => ['id' => (int)$user['id'], 'email' => $user['email'], 'name' => $user['name'], 'email_verified' => $user['email_verified_at'] !== null, 'is_superadmin' => (bool)$user['is_superadmin'], 'locale' => $user['locale']],
            'companies' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'is_demo' => (bool)$c['is_demo'], 'role' => $c['role'], 'status' => $c['status']], $companies),
            'company' => null, 'role' => null, 'permissions' => [], 'subscription' => null, 'csrf' => Session::csrf(),
        ];
        if ($active) {
            $full = $db->one("SELECT * FROM companies WHERE id=?", [$active['id']]);
            $out['company'] = ['id' => (int)$full['id'], 'name' => $full['name'], 'slug' => $full['slug'], 'is_demo' => (bool)$full['is_demo'], 'status' => $full['status'],
                'mode' => $full['mode'], 'sector' => $full['sector'], 'currency' => $full['currency']];
            $out['role'] = $active['role'];
            $out['permissions'] = Permissions::forRole($active['role']);
            $out['subscription'] = Entitlements::summary($full);
        }
        return $out;
    }
}
