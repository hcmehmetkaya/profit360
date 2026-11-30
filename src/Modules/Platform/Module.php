<?php
declare(strict_types=1);

namespace Profit360\Modules\Platform;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Permissions;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Mailer;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;

/** Platform Core: kimlik doğrulama, firmalar, üyelikler, davetler, firma ayarları. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $none = ['auth' => 'none'];
        $r->get('/api/v1/health', fn() => ['ok' => true, 'time' => date('c')], $none);
        $r->get('/api/v1/auth/csrf', fn() => ['csrf' => Session::csrf()], $none);

        $r->post('/api/v1/auth/register', function (Request $q) {
            $res = IdentityService::register($q->json(), $q->ip);
            return ['ok' => true] + $res + IdentityService::me(Database::platform()->one("SELECT * FROM users WHERE id=?", [$res['user_id']]));
        }, ['auth' => 'none', 'rate' => ['register', 5, 3600]]);

        $r->post('/api/v1/auth/login', function (Request $q) {
            $u = IdentityService::login((string)$q->input('email', ''), (string)$q->input('password', ''), $q->ip, $q->userAgent());
            return IdentityService::me($u);
        }, ['auth' => 'none', 'rate' => ['login', 10, 60]]);

        $r->post('/api/v1/auth/logout', function (Request $q) {
            Audit::log('auth.logout', 'user:' . $q->user['id']);
            Session::destroy();
            return ['ok' => true];
        }, ['auth' => 'user']);

        $r->get('/api/v1/auth/me', fn(Request $q) => IdentityService::me($q->user), ['auth' => 'user']);

        $r->post('/api/v1/auth/verify-email', function (Request $q) {
            $uid = IdentityService::consumeToken((string)$q->input('token', ''), 'verify');
            Database::platform()->q("UPDATE users SET email_verified_at=COALESCE(email_verified_at, NOW()) WHERE id=?", [$uid]);
            return ['ok' => true];
        }, ['auth' => 'none', 'rate' => ['verify', 20, 600]]);

        $r->post('/api/v1/auth/resend-verification', function (Request $q) {
            if ($q->user['email_verified_at']) return ['ok' => true, 'already' => true];
            IdentityService::sendVerification((int)$q->user['id']);
            return ['ok' => true];
        }, ['auth' => 'user', 'rate' => ['resend', 3, 3600]]);

        $r->post('/api/v1/auth/forgot-password', function (Request $q) {
            IdentityService::sendReset((string)$q->input('email', ''));
            return ['ok' => true, 'message' => 'Bu e-posta ile kayıtlı bir hesap varsa şifre sıfırlama bağlantısı gönderildi.'];
        }, ['auth' => 'none', 'rate' => ['forgot', 5, 3600]]);

        $r->post('/api/v1/auth/reset-password', function (Request $q) {
            $pass = (string)$q->input('password', '');
            $uid = IdentityService::consumeToken((string)$q->input('token', ''), 'reset');
            $u = Database::platform()->one("SELECT * FROM users WHERE id=?", [$uid]);
            if ($m = IdentityService::validatePassword($pass, $u['email'])) throw HttpError::validation(['password' => $m]);
            Database::platform()->q("UPDATE users SET password_hash=?, failed_logins=0, locked_until=NULL, updated_at=NOW() WHERE id=?", [IdentityService::hash($pass), $uid]);
            Audit::context($uid, 'user', $q->ip); Audit::log('auth.password_reset', "user:$uid");
            return ['ok' => true];
        }, ['auth' => 'none', 'rate' => ['reset', 10, 3600]]);

        $r->post('/api/v1/auth/change-password', function (Request $q) {
            $u = $q->user;
            if (!password_verify((string)$q->input('current_password', ''), $u['password_hash'])) throw HttpError::validation(['current_password' => 'Mevcut şifre hatalı.']);
            $new = (string)$q->input('password', '');
            if ($m = IdentityService::validatePassword($new, $u['email'])) throw HttpError::validation(['password' => $m]);
            Database::platform()->q("UPDATE users SET password_hash=?, updated_at=NOW() WHERE id=?", [IdentityService::hash($new), $u['id']]);
            Session::login((int)$u['id'], Session::get('cid'));
            Audit::log('auth.password_changed', 'user:' . $u['id']);
            return ['ok' => true, 'csrf' => Session::csrf()];
        }, ['auth' => 'user', 'rate' => ['chpass', 10, 3600]]);

        // ---------------- firmalar
        $r->post('/api/v1/companies', function (Request $q) {
            $name = trim((string)$q->input('name', ''));
            if (mb_strlen($name) < 2) throw HttpError::validation(['name' => 'Firma adını girin.']);
            $owned = (int)Database::platform()->val("SELECT COUNT(*) FROM memberships m JOIN companies c ON c.id=m.company_id WHERE m.user_id=? AND m.role='owner' AND c.is_demo=0 AND c.status<>'deleted'", [$q->user['id']]);
            if ($owned >= 10) throw HttpError::planLimit('Kendi adınıza en fazla 10 firma açabilirsiniz. Daha fazlası için ENTERPRISE paketi için bizimle iletişime geçin.');
            $cid = IdentityService::createCompany((int)$q->user['id'], ['name' => $name, 'sector' => $q->input('sector')]);
            Session::set('cid', $cid);
            Audit::log('company.created', "company:$cid", [], $cid);
            return IdentityService::me($q->user);
        }, ['auth' => 'user', 'rate' => ['company_create', 5, 3600]]);

        $r->post('/api/v1/companies/switch', function (Request $q) {
            $cid = (int)$q->input('company_id', 0);
            $ok = Database::platform()->val("SELECT 1 FROM memberships m JOIN companies c ON c.id=m.company_id WHERE m.user_id=? AND m.company_id=? AND c.status IN ('active','suspended')", [$q->user['id'], $cid]);
            if (!$ok) throw HttpError::forbidden('Bu firmaya erişiminiz yok.');
            Session::set('cid', $cid);
            return IdentityService::me($q->user);
        }, ['auth' => 'user']);

        $r->get('/api/v1/company', fn(Request $q) => self::companyPayload(), ['perm' => 'dashboard.view']);

        $r->put('/api/v1/company', function (Request $q) {
            $d = $q->json(); $c = Tenant::require(); $set = [];
            foreach (['name' => 200, 'legal_name' => 250, 'tax_office' => 120, 'phone' => 30, 'city' => 80] as $k => $len) if (array_key_exists($k, $d)) $set[$k] = mb_substr(trim((string)$d[$k]), 0, $len);
            if (array_key_exists('tax_no', $d)) {
                $t = preg_replace('/\D/', '', (string)$d['tax_no']);
                if ($t !== '' && !in_array(strlen($t), [10, 11], true)) throw HttpError::validation(['tax_no' => 'Vergi numarası 10, T.C. kimlik numarası 11 haneli olmalı.']);
                $set['tax_no'] = $t ?: null;
            }
            if (array_key_exists('sector', $d)) $set['sector'] = in_array($d['sector'], ['trade', 'manufacturer', 'mixed'], true) ? $d['sector'] : null;
            if (isset($set['name']) && mb_strlen($set['name']) < 2) throw HttpError::validation(['name' => 'Firma adı en az 2 karakter olmalı.']);
            if ($set) { $set['updated_at'] = date('Y-m-d H:i:s'); Database::platform()->update('companies', $set, 'id=?', [$c['id']]); Audit::log('company.updated', 'company:' . $c['id'], array_keys($set)); }
            return self::companyPayload();
        }, ['perm' => 'settings.manage']);

        // Kârlılık kuralları (firma geneli): ProfitEngine::DEFAULT_RULES anahtarları
        $r->get('/api/v1/company/profit-rules', fn() => ['rules' => RulesValidator::present((array)Tenant::setting('profit_rules', []))], ['perm' => 'dashboard.view']);
        $r->put('/api/v1/company/profit-rules', function (Request $q) {
            $rules = RulesValidator::validate($q->json());
            $before = Tenant::setting('profit_rules', []);
            Tenant::setSetting('profit_rules', $rules);
            Database::tenant()->insert('change_log', ['entity' => 'profit_rules', 'entity_id' => 'company', 'action' => 'update', 'before_data' => $before, 'after_data' => $rules, 'user_id' => $q->user['id'], 'created_at' => date('Y-m-d H:i:s')]);
            Queue::push('profit.recalculate_range', ['from' => date('Y-m-d', strtotime('-400 days')), 'to' => date('Y-m-d'), 'reason' => 'rule_change'], null, 'recalc:rules:' . Tenant::id(), 5);
            Audit::log('profit_rules.updated', 'company:' . Tenant::id(), $rules);
            return ['rules' => RulesValidator::present($rules), 'recalculation' => 'queued'];
        }, ['perm' => 'settings.manage']);

        // ---------------- kullanıcılar ve davetler
        $r->get('/api/v1/users', function () {
            $cid = Tenant::id(); $db = Database::platform();
            return [
                'users' => array_map(fn($u) => $u + ['role_label' => Permissions::ROLES[$u['role']]['label'] ?? $u['role']],
                    $db->all("SELECT u.id, u.name, u.email, u.last_login_at, m.role, m.created_at joined_at FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.company_id=? ORDER BY u.name", [$cid])),
                'invitations' => $db->all("SELECT id, email, role, expires_at, created_at FROM invitations WHERE company_id=? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > NOW() ORDER BY id DESC", [$cid]),
                'roles' => array_map(fn($k, $v) => ['code' => $k, 'label' => $v['label'], 'permissions' => Permissions::forRole($k)], array_keys(Permissions::ROLES), Permissions::ROLES),
            ];
        }, ['perm' => 'users.manage']);

        $r->post('/api/v1/invitations', fn(Request $q) => IdentityService::invite(Tenant::require(), (int)$q->user['id'], (string)$q->input('email', ''), (string)$q->input('role', 'viewer')),
            ['perm' => 'users.manage', 'rate' => ['invite', 30, 3600]]);

        $r->delete('/api/v1/invitations/{id}', function (Request $q) {
            Database::platform()->q("UPDATE invitations SET revoked_at=NOW() WHERE id=? AND company_id=?", [$q->intParam('id'), Tenant::id()]);
            Audit::log('users.invite_revoked', 'invitation:' . $q->param('id'));
            return ['ok' => true];
        }, ['perm' => 'users.manage']);

        $r->post('/api/v1/invitations/accept', function (Request $q) {
            $uid = Session::get('uid');
            $user = $uid ? Database::platform()->one("SELECT * FROM users WHERE id=? AND status='active'", [$uid]) : null;
            $res = IdentityService::acceptInvite((string)$q->input('token', ''), $user, $q->json(), $q->ip);
            return $res + IdentityService::me(Database::platform()->one("SELECT * FROM users WHERE id=?", [Session::get('uid')]));
        }, ['auth' => 'none', 'rate' => ['accept', 20, 3600]]);

        $r->put('/api/v1/users/{id}/role', function (Request $q) {
            $uid = $q->intParam('id'); $role = (string)$q->input('role', '');
            if (!isset(Permissions::ROLES[$role])) throw HttpError::validation(['role' => 'Geçersiz rol.']);
            if ($uid === (int)$q->user['id']) throw HttpError::forbidden('Kendi rolünüzü değiştiremezsiniz.');
            $db = Database::platform(); $cid = Tenant::id();
            $cur = $db->val("SELECT role FROM memberships WHERE user_id=? AND company_id=?", [$uid, $cid]) ?? throw HttpError::notFound('Kullanıcı');
            if (($role === 'owner' || $cur === 'owner') && $q->membership['role'] !== 'owner') throw HttpError::forbidden('Firma sahipliğini yalnız firma sahibi devredebilir.');
            if ($cur === 'owner' && (int)$db->val("SELECT COUNT(*) FROM memberships WHERE company_id=? AND role='owner'", [$cid]) <= 1 && $role !== 'owner') throw HttpError::validation(['role' => 'Firmada en az bir firma sahibi kalmalı.']);
            $db->q("UPDATE memberships SET role=? WHERE user_id=? AND company_id=?", [$role, $uid, $cid]);
            Audit::log('users.role_changed', "user:$uid", ['from' => $cur, 'to' => $role]);
            return ['ok' => true];
        }, ['perm' => 'users.manage']);

        $r->delete('/api/v1/users/{id}', function (Request $q) {
            $uid = $q->intParam('id'); $db = Database::platform(); $cid = Tenant::id();
            if ($uid === (int)$q->user['id']) throw HttpError::forbidden('Kendinizi firmadan çıkaramazsınız.');
            $cur = $db->val("SELECT role FROM memberships WHERE user_id=? AND company_id=?", [$uid, $cid]) ?? throw HttpError::notFound('Kullanıcı');
            if ($cur === 'owner' && $q->membership['role'] !== 'owner') throw HttpError::forbidden();
            if ($cur === 'owner' && (int)$db->val("SELECT COUNT(*) FROM memberships WHERE company_id=? AND role='owner'", [$cid]) <= 1) throw HttpError::validation(['user' => 'Son firma sahibi çıkarılamaz.']);
            $db->q("DELETE FROM memberships WHERE user_id=? AND company_id=?", [$uid, $cid]);
            Audit::log('users.removed', "user:$uid", ['role' => $cur]);
            return ['ok' => true];
        }, ['perm' => 'users.manage']);
    }

    public function boot(): void
    {
        Queue::handle('mail.flush', fn() => ['sent' => Mailer::flush()]);
    }

    private static function companyPayload(): array
    {
        $c = Database::platform()->one("SELECT id, slug, name, legal_name, tax_office, tax_no, phone, city, sector, currency, is_demo, mode, status, created_at FROM companies WHERE id=?", [Tenant::id()]);
        return ['company' => $c];
    }
}
