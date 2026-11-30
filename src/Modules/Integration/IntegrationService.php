<?php
declare(strict_types=1);

namespace Profit360\Modules\Integration;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Permissions;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Security\Crypto;
use Profit360\Modules\Platform\IdentityService;

/**
 * KOBIFIX360 Integrated Mode — kimlik doğrulama ve SSO (docs/INTEGRATION_KOBIFIX360.md).
 *
 * İstek imzası (her /api/integration/v1/* çağrısı):
 *   X-P360-Key-Id, X-P360-Timestamp (unix sn), X-P360-Nonce (16-64 [A-Za-z0-9_-]), X-P360-Signature
 *   signature = hex( HMAC-SHA256( secret, ts + "\n" + nonce + "\n" + METHOD + "\n" + path + "\n" + hex(sha256(body)) ) )
 *   path = istek yolu (+ "?" + anahtarları sıralı RFC3986 sorgu dizesi, varsa)
 * Kurallar: zaman farkı ±300 sn; nonce anahtar başına tek kullanımlık (tekrar → 401); sır şifreli saklanır;
 * rotasyonda önceki sır 24 saat daha kabul edilir (kesintisiz geçiş).
 */
final class IntegrationService
{
    public const WINDOW = 300;
    public const ROTATE_GRACE_HOURS = 24;
    public const SSO_MAX_TTL = 300;
    public const SSO_ROLES = ['admin', 'finance', 'operator', 'viewer'];
    private const PURPOSE = 'integration';

    // ------------------------------------------------ anahtar yönetimi (firma sahibi)
    public static function createKey(int $companyId, int $userId, string $label = ''): array
    {
        $db = Database::platform();
        if ((int)$db->val("SELECT COUNT(*) FROM integration_keys WHERE company_id=? AND status='active'", [$companyId]) >= 3)
            throw HttpError::validation(['key' => 'En fazla 3 etkin anahtar olabilir. Kullanılmayan anahtarı iptal edin.']);
        $keyId = 'p360k_' . bin2hex(random_bytes(8));
        $secret = Crypto::token(32);
        $id = $db->insert('integration_keys', ['company_id' => $companyId, 'key_id' => $keyId, 'secret_enc' => Crypto::encrypt($secret, self::PURPOSE),
            'label' => mb_substr(trim($label), 0, 120) ?: 'KOBIFIX360', 'status' => 'active', 'created_by' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('integration.key_created', "integration_key:$id", ['key_id' => $keyId], $companyId);
        return ['id' => $id, 'key_id' => $keyId, 'secret' => $secret, 'note' => 'Sır yalnız bir kez gösterilir. KOBIFIX360 ayarlarına girip güvenli saklayın.'];
    }

    public static function rotateKey(int $companyId, int $id, int $userId): array
    {
        $db = Database::platform();
        $k = $db->one("SELECT * FROM integration_keys WHERE id=? AND company_id=? AND status='active'", [$id, $companyId]) ?? throw HttpError::notFound('Anahtar');
        $secret = Crypto::token(32);
        $db->q("UPDATE integration_keys SET prev_secret_enc=secret_enc, prev_valid_until=DATE_ADD(NOW(), INTERVAL " . self::ROTATE_GRACE_HOURS . " HOUR), secret_enc=?, rotated_at=NOW() WHERE id=?",
            [Crypto::encrypt($secret, self::PURPOSE), $id]);
        Audit::log('integration.key_rotated', "integration_key:$id", ['key_id' => $k['key_id']], $companyId);
        return ['id' => $id, 'key_id' => $k['key_id'], 'secret' => $secret, 'previous_valid_until' => date('Y-m-d H:i:s', time() + self::ROTATE_GRACE_HOURS * 3600)];
    }

    public static function revokeKey(int $companyId, int $id): void
    {
        $n = Database::platform()->q("UPDATE integration_keys SET status='revoked', revoked_at=NOW(), prev_secret_enc=NULL WHERE id=? AND company_id=? AND status='active'", [$id, $companyId])->rowCount();
        if (!$n) throw HttpError::notFound('Anahtar');
        Audit::log('integration.key_revoked', "integration_key:$id", [], $companyId);
    }

    public static function revokeAll(int $companyId): void
    {
        Database::platform()->q("UPDATE integration_keys SET status='revoked', revoked_at=NOW(), prev_secret_enc=NULL WHERE company_id=? AND status='active'", [$companyId]);
    }

    public static function listKeys(int $companyId): array
    {
        return array_map(fn($k) => ['id' => (int)$k['id'], 'key_id' => $k['key_id'], 'label' => $k['label'], 'status' => $k['status'], 'created_at' => $k['created_at'],
            'rotated_at' => $k['rotated_at'], 'revoked_at' => $k['revoked_at'], 'last_used_at' => $k['last_used_at']],
            Database::platform()->all("SELECT * FROM integration_keys WHERE company_id=? ORDER BY id DESC", [$companyId]));
    }

    // ------------------------------------------------ istek imzası
    public static function canonicalPath(Request $q): string
    {
        if (!$q->query) return $q->path;
        $p = $q->query; ksort($p);
        return $q->path . '?' . http_build_query($p, '', '&', PHP_QUERY_RFC3986);
    }

    public static function stringToSign(string $ts, string $nonce, string $method, string $path, string $body): string
    {
        return $ts . "\n" . $nonce . "\n" . strtoupper($method) . "\n" . $path . "\n" . hash('sha256', $body);
    }

    public static function sign(string $secret, string $ts, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', self::stringToSign($ts, $nonce, $method, $path, $body), $secret);
    }

    /**
     * İmzayı doğrular; başarılıysa anahtar + firma satırını döner. Hata: 401 invalid_signature + makine okunur `reason` (sır içermez).
     * @return array{key:array, company:array, secret:string}
     */
    public static function authenticate(Request $q): array
    {
        $fail = fn(string $why) => new HttpError(401, 'invalid_signature', 'İmza doğrulanamadı.', [], ['reason' => $why]);
        $keyId = (string)$q->header('x-p360-key-id'); $ts = (string)$q->header('x-p360-timestamp');
        $nonce = (string)$q->header('x-p360-nonce'); $sig = strtolower((string)$q->header('x-p360-signature'));
        if ($keyId === '' || $ts === '' || $nonce === '' || $sig === '') throw $fail('missing_headers');
        if (!ctype_digit($ts) || abs(time() - (int)$ts) > self::WINDOW) throw $fail('timestamp_out_of_window');
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce)) throw $fail('bad_nonce');
        if (!preg_match('/^[a-f0-9]{64}$/', $sig)) throw $fail('bad_signature_format');
        $db = Database::platform();
        $k = $db->one("SELECT * FROM integration_keys WHERE key_id=? AND status='active'", [$keyId]);
        if (!$k) throw $fail('unknown_key');
        $secrets = [Crypto::decrypt($k['secret_enc'], self::PURPOSE)];
        if ($k['prev_secret_enc'] && $k['prev_valid_until'] > date('Y-m-d H:i:s')) $secrets[] = Crypto::decrypt($k['prev_secret_enc'], self::PURPOSE);
        $path = self::canonicalPath($q); $ok = null;
        foreach ($secrets as $s) if ($s !== null && hash_equals(self::sign($s, $ts, $nonce, $q->method, $path, $q->rawBody), $sig)) { $ok = $s; break; }
        if ($ok === null) throw $fail('signature_mismatch');
        // tekrar önleme: imza geçerli olduktan sonra nonce kaydedilir (geçersiz isteklerle tablo doldurulamaz)
        if ($db->q("INSERT IGNORE INTO integration_nonces(key_id, nonce, created_at) VALUES(?,?,NOW())", [$keyId, $nonce])->rowCount() !== 1) throw $fail('replayed_nonce');
        if (random_int(1, 50) === 1) $db->q("DELETE FROM integration_nonces WHERE created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)", [self::WINDOW * 3]);
        $c = $db->one("SELECT * FROM companies WHERE id=?", [$k['company_id']]);
        if (!$c || $c['status'] === 'deleted' || !$c['db_name']) throw $fail('company_unavailable');
        if ($c['status'] === 'suspended') throw new HttpError(423, 'company_suspended', 'Firma hesabı askıya alınmış.');
        $db->q("UPDATE integration_keys SET last_used_at=NOW() WHERE id=?", [$k['id']]);
        return ['key' => $k, 'company' => $c, 'secret' => $ok];
    }

    // ------------------------------------------------ SSO
    /** KOBIFIX360 tarafı belirteci: base64url(json) + "." + hex(HMAC-SHA256(secret, base64url(json))) */
    public static function makeSsoToken(string $secret, array $claims): string
    {
        $p = rtrim(strtr(base64_encode(json_encode($claims, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        return $p . '.' . hash_hmac('sha256', $p, $secret);
    }

    public static function verifySsoToken(string $secret, string $token, string $keyId): array
    {
        $bad = fn(string $why) => new HttpError(401, 'invalid_sso_token', 'Giriş belirteci geçersiz ya da süresi dolmuş.', [], ['reason' => $why]);
        if (strlen($token) > 4096 || !preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/', $token, $m)) throw $bad('format');
        if (!hash_equals(hash_hmac('sha256', $m[1], $secret), $m[2])) throw $bad('signature');
        $c = json_decode((string)base64_decode(strtr($m[1], '-_', '+/'), true), true);
        if (!is_array($c)) throw $bad('payload');
        $exp = (int)($c['exp'] ?? 0);
        if ($exp < time()) throw $bad('expired');
        if ($exp > time() + self::SSO_MAX_TTL) throw $bad('ttl_too_long');
        foreach (['kobifix_tenant', 'email', 'name'] as $f) if (!is_string($c[$f] ?? null) || trim($c[$f]) === '') throw $bad("missing_$f");
        if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $c['kobifix_tenant'])) throw $bad('tenant_format');
        if (!filter_var(IdentityService::normalizeEmail($c['email']), FILTER_VALIDATE_EMAIL)) throw $bad('email');
        // belirteç tek kullanımlık
        if (Database::platform()->q("INSERT IGNORE INTO integration_nonces(key_id, nonce, created_at) VALUES(?,?,NOW())", [$keyId, hash('sha256', 'sso|' . $token)])->rowCount() !== 1) throw $bad('replayed');
        return $c;
    }

    /**
     * SSO: kullanıcıyı eşler/oluşturur, firmaya üyelik ekler, companies.kobifix_tenant bağlar ve tek kullanımlık (60 sn) giriş bileti üretir.
     * Tarayıcı redirect_url'i açınca oturum açılır (sunucudan sunucuya çağrıda tarayıcı çerezi oluşturulamaz).
     */
    public static function sso(array $auth, array $body, string $ip): array
    {
        $company = $auth['company']; $cid = (int)$company['id'];
        $claims = self::verifySsoToken($auth['secret'], (string)($body['token'] ?? ''), (string)$auth['key']['key_id']);
        $tenant = $claims['kobifix_tenant'];
        $db = Database::platform();
        if ($company['kobifix_tenant'] === null) {
            if ($db->val("SELECT id FROM companies WHERE kobifix_tenant=? AND id<>?", [$tenant, $cid])) throw new HttpError(409, 'tenant_already_linked', 'Bu KOBIFIX360 firması başka bir PROFIT360 firmasına bağlı.');
            $db->q("UPDATE companies SET kobifix_tenant=?, mode='integrated', updated_at=NOW() WHERE id=?", [$tenant, $cid]);
            Audit::log('integration.company_linked', "company:$cid", ['kobifix_tenant' => $tenant], $cid);
        } elseif ($company['kobifix_tenant'] !== $tenant) {
            throw HttpError::forbidden('Belirteç bu firmaya ait değil.');
        }
        $email = IdentityService::normalizeEmail($claims['email']);
        $ref = $tenant . ':' . $email;
        $role = in_array($claims['role'] ?? 'viewer', self::SSO_ROLES, true) ? (string)($claims['role'] ?? 'viewer') : 'viewer';
        $u = $db->one("SELECT * FROM users WHERE kobifix_ref=?", [$ref]) ?? $db->one("SELECT * FROM users WHERE email=?", [$email]);
        $now = date('Y-m-d H:i:s');
        if ($u && $u['status'] !== 'active') throw HttpError::forbidden('Kullanıcı hesabı devre dışı.');
        if (!$u) {
            $uid = $db->insert('users', ['email' => $email, 'name' => mb_substr(trim($claims['name']), 0, 160), 'password_hash' => IdentityService::hash(Crypto::token(32)),
                'email_verified_at' => $now, 'status' => 'active', 'kobifix_ref' => $ref, 'created_at' => $now, 'updated_at' => $now]);
            $created = true;
        } else {
            $uid = (int)$u['id']; $created = false;
            if ($u['kobifix_ref'] === null && !$db->val("SELECT 1 FROM users WHERE kobifix_ref=?", [$ref])) $db->q("UPDATE users SET kobifix_ref=? WHERE id=?", [$ref, $uid]);
        }
        $member = $db->val("SELECT role FROM memberships WHERE user_id=? AND company_id=?", [$uid, $cid]);
        if (!$member) {
            $db->insert('memberships', ['user_id' => $uid, 'company_id' => $cid, 'role' => $role, 'created_at' => $now]);   // mevcut rol ASLA değiştirilmez
            $member = $role;
        }
        $ticket = Crypto::token(32);
        $db->insert('integration_sso_tickets', ['token_hash' => Crypto::hashToken($ticket), 'user_id' => $uid, 'company_id' => $cid, 'expires_at' => date('Y-m-d H:i:s', time() + 60), 'created_at' => $now]);
        Audit::log('integration.sso_issued', "user:$uid", ['created' => $created, 'role' => $member], $cid);
        return ['redirect_url' => rtrim((string)Config::get('app_url'), '/') . '/api/integration/v1/sso/consume?ticket=' . $ticket, 'expires_in' => 60,
            'user_id' => $uid, 'company_id' => $cid, 'user_created' => $created, 'role' => $member, 'permissions' => Permissions::forRole((string)$member)];
    }

    /** Tarayıcı bileti kullanır → [user_id, company_id]. Tek kullanımlık. */
    public static function consumeTicket(string $ticket): array
    {
        $db = Database::platform();
        $bad = new HttpError(400, 'invalid_token', 'Giriş bağlantısının süresi dolmuş ya da daha önce kullanılmış. KOBIFIX360 üzerinden tekrar deneyin.');
        if ($ticket === '' || strlen($ticket) > 128) throw $bad;
        $t = $db->one("SELECT * FROM integration_sso_tickets WHERE token_hash=?", [Crypto::hashToken($ticket)]);
        if (!$t || $t['used_at'] || $t['expires_at'] < date('Y-m-d H:i:s')) throw $bad;
        if ($db->q("UPDATE integration_sso_tickets SET used_at=NOW() WHERE token_hash=? AND used_at IS NULL", [$t['token_hash']])->rowCount() !== 1) throw $bad;
        $ok = $db->val("SELECT 1 FROM memberships m JOIN companies c ON c.id=m.company_id JOIN users u ON u.id=m.user_id WHERE m.user_id=? AND m.company_id=? AND c.status IN ('active','suspended') AND u.status='active'", [$t['user_id'], $t['company_id']]);
        if (!$ok) throw $bad;
        if (random_int(1, 50) === 1) $db->q("DELETE FROM integration_sso_tickets WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
        return [(int)$t['user_id'], (int)$t['company_id']];
    }
}
