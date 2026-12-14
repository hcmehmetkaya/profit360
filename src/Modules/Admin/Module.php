<?php
declare(strict_types=1);

namespace Profit360\Modules\Admin;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\FeatureFlags;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Modules\Billing\BillingService;
use Profit360\Modules\Billing\CouponService;
use Profit360\Modules\Billing\SubscriptionService;
use Profit360\Modules\Support\SupportService;

/**
 * Super Admin API: /api/v1/admin/* — auth 'superadmin' (users.is_superadmin=1), oturum + CSRF.
 * Her değişiklik Audit::log ile actor_type='superadmin' olarak kaydedilir (App::authenticate bağlamı ayarlar).
 * Firma finans verisi YALNIZ firma sahibinin verdiği süreli destek erişimi varken ve özet olarak gösterilir.
 */
final class Module extends BaseModule
{
    private const A = '/api/v1/admin';

    public function routes(Router $r): void
    {
        $sa = ['auth' => 'superadmin'];
        $r->get(self::A . '/metrics', fn() => AdminService::metrics(), $sa);
        $r->get(self::A . '/health', fn() => AdminService::health(), $sa);

        // ---------------- firmalar
        $r->get(self::A . '/companies', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $res = AdminService::companies($q->query, $per, $off);
            $res['meta'] += ['page' => $page, 'per_page' => $per];
            return $res;
        }, $sa);
        $r->get(self::A . '/companies/{id}', fn(Request $q) => AdminService::company($q->intParam('id')), $sa);
        $r->post(self::A . '/companies/{id}/suspend', fn(Request $q) => self::companyStatus($q, 'active', 'suspended'), $sa);
        $r->post(self::A . '/companies/{id}/activate', fn(Request $q) => self::companyStatus($q, 'suspended', 'active'), $sa);
        $r->post(self::A . '/companies/{id}/restore', function (Request $q) {
            $id = $q->intParam('id'); $db = Database::platform();
            $c = $db->one("SELECT * FROM companies WHERE id=?", [$id]) ?? throw HttpError::notFound('Firma');
            if ($c['status'] !== 'deleted' || !$c['db_name']) throw HttpError::validation(['status' => 'Yalnız silinmiş ve veritabanı henüz kaldırılmamış firma geri alınabilir.']);
            $db->q("UPDATE companies SET status='active', deleted_at=NULL, updated_at=NOW() WHERE id=?", [$id]);
            Audit::log('admin.company_restored', "company:$id", ['reason' => (string)$q->input('reason', '')], $id);
            return ['ok' => true, 'note' => 'Abonelik kapalı durumda; gerekirse abonelik düzenleme ile açın.'];
        }, $sa);
        $r->put(self::A . '/companies/{id}/subscription', function (Request $q) {
            $id = $q->intParam('id'); $d = $q->json();
            if (!Database::platform()->val("SELECT 1 FROM companies WHERE id=?", [$id])) throw HttpError::notFound('Firma');
            $err = [];
            if (mb_strlen(trim((string)($d['reason'] ?? ''))) < 3) $err['reason'] = 'Değişiklik gerekçesi zorunlu.';
            if (isset($d['plan_code']) && !Database::platform()->val("SELECT 1 FROM plans WHERE code=?", [(string)$d['plan_code']])) $err['plan_code'] = 'Paket bulunamadı.';
            if (isset($d['status']) && !in_array($d['status'], ['trialing', 'active', 'past_due', 'cancelled', 'expired'], true)) $err['status'] = 'Geçersiz durum.';
            if (isset($d['billing_period']) && !in_array($d['billing_period'], BillingService::PERIODS, true)) $err['billing_period'] = 'Geçersiz dönem.';
            if (isset($d['extend_days']) && (!is_numeric($d['extend_days']) || (int)$d['extend_days'] < 1 || (int)$d['extend_days'] > 3660)) $err['extend_days'] = '1-3660 gün.';
            foreach (['current_period_end', 'trial_ends_at'] as $k) if (isset($d[$k]) && !strtotime((string)$d[$k])) $err[$k] = 'Geçersiz tarih.';
            if (array_key_exists('custom_limits', $d) && $d['custom_limits'] !== null) {
                if (!is_array($d['custom_limits'])) $err['custom_limits'] = 'Nesne ya da null olmalı.';
                else foreach ($d['custom_limits'] as $k => $v) if (!in_array($k, AdminService::LIMIT_KEYS, true) || !is_numeric($v) || (int)$v < 0) $err["custom_limits.$k"] = 'Geçersiz limit.';
                if (is_array($d['custom_limits'])) $d['custom_limits'] = array_map('intval', $d['custom_limits']);
            }
            foreach (['current_period_end', 'trial_ends_at'] as $k) if (isset($d[$k]) && !isset($err[$k])) $d[$k] = date('Y-m-d H:i:s', strtotime((string)$d[$k]));
            if ($err) throw HttpError::validation($err);
            try { $s = SubscriptionService::adminUpdate($id, $d, (int)$q->user['id']); }
            catch (\DomainException $e) { throw HttpError::validation(['subscription' => $e->getMessage()], $e->getMessage()); }
            return ['subscription' => $s];
        }, $sa);

        // ---------------- paketler
        $r->get(self::A . '/plans', fn() => ['data' => array_map(fn($p) => $p + ['subscriptions' => (int)Database::platform()->val("SELECT COUNT(*) FROM subscriptions WHERE plan_code=?", [$p['code']])],
            Database::platform()->all("SELECT * FROM plans ORDER BY sort"))], $sa);
        $r->post(self::A . '/plans', function (Request $q) {
            $set = AdminService::planInput($q->json(), true);
            if (Database::platform()->val("SELECT 1 FROM plans WHERE code=?", [$set['code']])) throw HttpError::validation(['code' => 'Bu kodla bir paket var.']);
            Database::platform()->insert('plans', $set);
            Audit::log('admin.plan_created', 'plan:' . $set['code'], $set, null);
            return ['plan' => Database::platform()->one("SELECT * FROM plans WHERE code=?", [$set['code']])];
        }, $sa);
        $r->put(self::A . '/plans/{code}', function (Request $q) {
            $code = $q->param('code'); $db = Database::platform();
            $before = $db->one("SELECT * FROM plans WHERE code=?", [$code]) ?? throw HttpError::notFound('Paket');
            $set = AdminService::planInput($q->json(), false);
            $db->update('plans', $set, 'code=?', [$code]);
            Audit::log('admin.plan_updated', "plan:$code", ['before' => array_intersect_key($before, $set), 'after' => $set], null);
            return ['plan' => $db->one("SELECT * FROM plans WHERE code=?", [$code]), 'note' => 'Fiyat değişikliği mevcut ödemeleri etkilemez; yeni ödemelerde geçerlidir.'];
        }, $sa);
        $r->delete(self::A . '/plans/{code}', function (Request $q) {
            $code = $q->param('code'); $db = Database::platform();
            if (!$db->val("SELECT 1 FROM plans WHERE code=?", [$code])) throw HttpError::notFound('Paket');
            if ($db->val("SELECT 1 FROM subscriptions WHERE plan_code=? OR pending_plan_code=? LIMIT 1", [$code, $code]) || $db->val("SELECT 1 FROM payments WHERE plan_code=? LIMIT 1", [$code])) {
                $db->q("UPDATE plans SET active=0, is_public=0, updated_at=NOW() WHERE code=?", [$code]);
                Audit::log('admin.plan_deactivated', "plan:$code", [], null);
                return ['ok' => true, 'deactivated' => true, 'note' => 'Pakete bağlı abonelik/ödeme olduğu için silinmedi, pasifleştirildi.'];
            }
            $db->q("DELETE FROM plans WHERE code=?", [$code]);
            Audit::log('admin.plan_deleted', "plan:$code", [], null);
            return ['ok' => true, 'deleted' => true];
        }, $sa);

        // ---------------- kuponlar
        $r->get(self::A . '/coupons', fn() => ['data' => array_map([CouponService::class, 'present'], Database::platform()->all("SELECT * FROM coupons ORDER BY created_at DESC"))], $sa);
        $r->post(self::A . '/coupons', function (Request $q) {
            $set = AdminService::couponInput($q->json(), true);
            if (Database::platform()->val("SELECT 1 FROM coupons WHERE code=?", [$set['code']])) throw HttpError::validation(['code' => 'Bu kodla bir kupon var.']);
            Database::platform()->insert('coupons', $set + ['redeemed' => 0]);
            Audit::log('admin.coupon_created', 'coupon:' . $set['code'], $set, null);
            return ['coupon' => CouponService::present(Database::platform()->one("SELECT * FROM coupons WHERE code=?", [$set['code']]))];
        }, $sa);
        $r->put(self::A . '/coupons/{code}', function (Request $q) {
            $code = strtoupper($q->param('code')); $db = Database::platform();
            $cur = $db->one("SELECT * FROM coupons WHERE code=?", [$code]) ?? throw HttpError::notFound('Kupon');
            $set = AdminService::couponInput($q->json() + ['_current_kind' => $cur['kind']], false);
            if ($set) $db->update('coupons', $set, 'code=?', [$code]);
            Audit::log('admin.coupon_updated', "coupon:$code", $set, null);
            return ['coupon' => CouponService::present($db->one("SELECT * FROM coupons WHERE code=?", [$code]))];
        }, $sa);
        $r->delete(self::A . '/coupons/{code}', function (Request $q) {
            $code = strtoupper($q->param('code'));
            if (!Database::platform()->q("UPDATE coupons SET active=0 WHERE code=?", [$code])->rowCount() && !Database::platform()->val("SELECT 1 FROM coupons WHERE code=?", [$code])) throw HttpError::notFound('Kupon');
            Audit::log('admin.coupon_deactivated', "coupon:$code", [], null);
            return ['ok' => true];
        }, $sa);

        // ---------------- ödemeler
        $r->get(self::A . '/payments', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            foreach (['status', 'provider'] as $k) if (!empty($q->query[$k])) { $w[] = "p.$k=?"; $p[] = (string)$q->query[$k]; }
            if (!empty($q->query['company_id'])) { $w[] = 'p.company_id=?'; $p[] = (int)$q->query['company_id']; }
            if (!empty($q->query['q'])) { $w[] = '(p.provider_ref LIKE ? OR c.name LIKE ?)'; $like = '%' . addcslashes((string)$q->query['q'], '%_\\') . '%'; array_push($p, $like, $like); }
            $where = implode(' AND ', $w); $db = Database::platform();
            $rows = $db->all("SELECT p.*, c.name company_name FROM payments p JOIN companies c ON c.id=p.company_id WHERE $where ORDER BY p.id DESC LIMIT $per OFFSET $off", $p);
            return ['data' => array_map(fn($x) => BillingService::presentPayment($x) + ['company_id' => (int)$x['company_id'], 'company_name' => $x['company_name'], 'approved_by' => $x['approved_by'], 'user_ip' => $x['user_ip']], $rows),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM payments p JOIN companies c ON c.id=p.company_id WHERE $where", $p)]];
        }, $sa);
        $r->post(self::A . '/payments/{id}/approve', function (Request $q) {
            $id = $q->intParam('id'); $db = Database::platform();
            $p = $db->one("SELECT * FROM payments WHERE id=?", [$id]) ?? throw HttpError::notFound('Ödeme');
            if ($p['provider'] !== 'manual') throw HttpError::validation(['provider' => 'Yalnız havale / EFT ödemeleri elle onaylanabilir. Kartlı ödemeler sağlayıcı bildirimiyle onaylanır.']);
            if ($p['status'] !== 'pending') throw HttpError::validation(['status' => 'Ödeme onay bekliyor durumunda değil.']);
            $note = mb_substr(trim((string)$q->input('note', '')), 0, 300);
            Audit::log('admin.payment_approved', "payment:$id", ['reference' => $p['provider_ref'], 'total' => $p['total'], 'note' => $note], (int)$p['company_id']);
            $res = BillingService::markPaid($id, ['actor' => (int)$q->user['id'], 'raw' => ['approved_note' => $note, 'bank_reference' => mb_substr((string)$q->input('bank_reference', ''), 0, 120)]]);
            return ['result' => $res, 'payment' => BillingService::presentPayment($db->one("SELECT * FROM payments WHERE id=?", [$id]))];
        }, $sa);
        $r->post(self::A . '/payments/{id}/reject', function (Request $q) {
            $id = $q->intParam('id'); $db = Database::platform();
            $p = $db->one("SELECT * FROM payments WHERE id=?", [$id]) ?? throw HttpError::notFound('Ödeme');
            $reason = trim((string)$q->input('reason', ''));
            if (mb_strlen($reason) < 3) throw HttpError::validation(['reason' => 'Ret gerekçesi zorunlu.']);
            if ($p['provider'] !== 'manual' || !BillingService::failPayment($id, $reason, 'failed')) throw HttpError::validation(['status' => 'Yalnız onay bekleyen havale ödemeleri reddedilebilir.']);
            Audit::log('admin.payment_rejected', "payment:$id", ['reason' => $reason], (int)$p['company_id']);
            return ['payment' => BillingService::presentPayment($db->one("SELECT * FROM payments WHERE id=?", [$id]))];
        }, $sa);

        // ---------------- kullanıcılar
        $r->get(self::A . '/users', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            if (!empty($q->query['q'])) { $w[] = '(u.email LIKE ? OR u.name LIKE ?)'; $like = '%' . addcslashes((string)$q->query['q'], '%_\\') . '%'; array_push($p, $like, $like); }
            if (!empty($q->query['status'])) { $w[] = 'u.status=?'; $p[] = (string)$q->query['status']; }
            $where = implode(' AND ', $w); $db = Database::platform();
            return ['data' => $db->all("SELECT u.id, u.email, u.name, u.status, u.is_superadmin, u.email_verified_at, u.last_login_at, u.created_at, u.kobifix_ref,
                    (SELECT COUNT(*) FROM memberships m WHERE m.user_id=u.id) companies FROM users u WHERE $where ORDER BY u.id DESC LIMIT $per OFFSET $off", $p),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM users u WHERE $where", $p)]];
        }, $sa);
        $r->post(self::A . '/users/{id}/disable', fn(Request $q) => self::userStatus($q, 'disabled'), $sa);
        $r->post(self::A . '/users/{id}/enable', fn(Request $q) => self::userStatus($q, 'active'), $sa);

        // ---------------- destek
        $r->get(self::A . '/tickets', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            if (!empty($q->query['status'])) { $w[] = 't.status=?'; $p[] = (string)$q->query['status']; }
            if (!empty($q->query['company_id'])) { $w[] = 't.company_id=?'; $p[] = (int)$q->query['company_id']; }
            $where = implode(' AND ', $w); $db = Database::platform();
            return ['data' => $db->all("SELECT t.*, c.name company_name FROM support_tickets t LEFT JOIN companies c ON c.id=t.company_id WHERE $where ORDER BY t.updated_at DESC LIMIT $per OFFSET $off", $p),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM support_tickets t WHERE $where", $p)]];
        }, $sa);
        $r->get(self::A . '/tickets/{id}', fn(Request $q) => SupportService::ticket($q->intParam('id')), $sa);
        $r->post(self::A . '/tickets/{id}/messages', function (Request $q) {
            $id = $q->intParam('id'); $t = SupportService::ticket($id);
            $res = SupportService::addMessage($id, 'staff', (int)$q->user['id'], (string)$q->input('body', ''));
            if (in_array($q->input('status'), SupportService::STATUSES, true)) Database::platform()->q("UPDATE support_tickets SET status=? WHERE id=?", [$q->input('status'), $id]);
            Audit::log('admin.ticket_replied', "ticket:$id", [], $t['company_id'] ? (int)$t['company_id'] : null);
            return SupportService::ticket($id);
        }, $sa);
        $r->put(self::A . '/tickets/{id}', function (Request $q) {
            $id = $q->intParam('id'); $t = SupportService::ticket($id); $set = [];
            if (in_array($q->input('status'), SupportService::STATUSES, true)) $set['status'] = $q->input('status');
            if (in_array($q->input('priority'), SupportService::PRIORITIES, true)) $set['priority'] = $q->input('priority');
            if (!$set) throw HttpError::validation(['status' => 'Değişiklik yok.']);
            Database::platform()->update('support_tickets', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
            Audit::log('admin.ticket_updated', "ticket:$id", $set, $t['company_id'] ? (int)$t['company_id'] : null);
            return SupportService::ticket($id);
        }, $sa);
        $r->get(self::A . '/support-access-grants', fn() => ['data' => Database::platform()->all("SELECT g.*, c.name company_name, (g.revoked_at IS NULL AND g.expires_at > NOW()) active
            FROM support_access_grants g JOIN companies c ON c.id=g.company_id ORDER BY g.id DESC LIMIT 200")], $sa);

        // ---------------- entegrasyon olayları, işler
        $integration = function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            $lv = $q->query['level'] ?? 'error,warning';
            $levels = array_values(array_intersect(explode(',', (string)$lv), ['info', 'warning', 'error']));
            if ($levels) { $w[] = 'e.level IN (' . implode(',', array_fill(0, count($levels), '?')) . ')'; array_push($p, ...$levels); }
            if (!empty($q->query['company_id'])) { $w[] = 'e.company_id=?'; $p[] = (int)$q->query['company_id']; }
            if (!empty($q->query['code'])) { $w[] = 'e.code=?'; $p[] = (string)$q->query['code']; }
            $where = implode(' AND ', $w); $db = Database::platform();
            return ['data' => $db->all("SELECT e.*, c.name company_name FROM integration_events e LEFT JOIN companies c ON c.id=e.company_id WHERE $where ORDER BY e.id DESC LIMIT $per OFFSET $off", $p),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM integration_events e WHERE $where", $p)]];
        };
        $r->get(self::A . '/integration-errors', $integration, $sa);
        $r->get(self::A . '/integration-events', $integration, $sa);

        $r->get(self::A . '/jobs', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            if (!empty($q->query['status'])) { $w[] = 'status=?'; $p[] = (string)$q->query['status']; }
            if (!empty($q->query['type'])) { $w[] = 'type=?'; $p[] = (string)$q->query['type']; }
            if (!empty($q->query['company_id'])) { $w[] = 'company_id=?'; $p[] = (int)$q->query['company_id']; }
            $where = implode(' AND ', $w); $db = Database::platform();
            return ['data' => $db->all("SELECT id, company_id, type, status, attempts, max_attempts, run_at, locked_at, locked_by, last_error, created_at, finished_at FROM jobs WHERE $where ORDER BY id DESC LIMIT $per OFFSET $off", $p),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM jobs WHERE $where", $p),
                    'by_status' => $db->all("SELECT status, COUNT(*) n FROM jobs GROUP BY status")]];
        }, $sa);
        $r->post(self::A . '/jobs/{id}/retry', function (Request $q) {
            $id = $q->intParam('id'); $db = Database::platform();
            $j = $db->one("SELECT * FROM jobs WHERE id=?", [$id]) ?? throw HttpError::notFound('İş');
            if (!$db->q("UPDATE jobs SET status='queued', attempts=0, run_at=NOW(), locked_at=NULL, locked_by=NULL, finished_at=NULL WHERE id=? AND status='dead'", [$id])->rowCount())
                throw HttpError::validation(['status' => 'Yalnız başarısız (dead) işler yeniden denenebilir.']);
            Audit::log('admin.job_retried', "job:$id", ['type' => $j['type']], $j['company_id'] ? (int)$j['company_id'] : null);
            return ['ok' => true];
        }, $sa);

        // ---------------- bakım modu, özellik bayrakları, denetim kaydı
        // --- Sistem güncellemesi (panelden; KOBIFIX360 updater akışı). Yalnız süper yönetici; uygulama ve geri alma şifre onayı ister.
        $upd = fn() => new Updater();
        $pw = function (Request $q): void {
            $h = Database::platform()->val("SELECT password_hash FROM users WHERE id=?", [(int)($q->user['id'] ?? 0)]);
            if (!$h || !password_verify((string)$q->input('password', ''), (string)$h)) throw HttpError::validation(['password' => 'Şifre hatalı.']);
        };
        $wrap = function (callable $fn) { try { return $fn(); } catch (UpdateError $e) { throw new HttpError(422, 'update_failed', $e->getMessage()); } };
        $r->get(self::A . '/system/update', function () use ($upd) {
            $u = $upd(); $root = $u->root();
            $man = is_file("$root/MANIFEST.json") ? json_decode((string)file_get_contents("$root/MANIFEST.json"), true) : null;
            return ['current' => $u->current(), 'commit' => $man['commit'] ?? null, 'built_at' => $man['built_at'] ?? null, 'staged' => $u->stagedInfo(),
                'last' => $u->last(), 'history' => $u->history(), 'preflight' => $u->preflight(), 'limits' => $u->limits(),
                'maintenance_file' => is_file("$root/storage/.maintenance")];
        }, $sa);
        $r->post(self::A . '/system/update/stage', function (Request $q) use ($upd, $wrap) {
            $f = $q->files['file'] ?? null;
            if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw HttpError::validation(['file' => 'Güncelleme paketini (.zip) seçin. Dosya sunucu yükleme sınırını aşıyor olabilir.']);
            if (strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION)) !== 'zip') throw HttpError::validation(['file' => 'Yalnız .zip güncelleme paketi yüklenir.']);
            return $wrap(fn() => $upd()->stage((string)$f['tmp_name'], PHP_SAPI !== 'cli'));
        }, $sa);
        $r->delete(self::A . '/system/update/stage', function () use ($upd) { $upd()->discard(); return ['ok' => true]; }, $sa);
        $r->post(self::A . '/system/update/apply', function (Request $q) use ($upd, $pw, $wrap) {
            $pw($q);
            return $wrap(fn() => $upd()->apply((string)($q->user['email'] ?? $q->user['id']), (bool)$q->input('force', false)));
        }, $sa);
        $r->post(self::A . '/system/update/{id}/finalize', fn(Request $q) => $wrap(fn() => $upd()->finalize($q->param('id'), (string)($q->user['email'] ?? $q->user['id']))), $sa);
        $r->post(self::A . '/system/update/{id}/rollback', function (Request $q) use ($upd, $pw, $wrap) {
            $pw($q);
            return $wrap(fn() => $upd()->rollback($q->param('id'), (string)($q->user['email'] ?? $q->user['id']), (bool)$q->input('with_db', false)));
        }, $sa);

        $r->get(self::A . '/maintenance', fn() => ['enabled' => FeatureFlags::maintenance(), 'message' => Database::platform()->val("SELECT v FROM system_settings WHERE k='maintenance_message'")], $sa);
        $r->put(self::A . '/maintenance', function (Request $q) {
            $on = (bool)$q->input('enabled', false); $db = Database::platform();
            $db->q("REPLACE INTO system_settings(k, v, updated_at) VALUES('maintenance_mode', ?, NOW())", [$on ? '1' : '0']);
            if ($q->input('message') !== null) $db->q("REPLACE INTO system_settings(k, v, updated_at) VALUES('maintenance_message', ?, NOW())", [mb_substr((string)$q->input('message'), 0, 500)]);
            Audit::log('admin.maintenance', 'system', ['enabled' => $on], null);
            return ['enabled' => FeatureFlags::maintenance()];
        }, $sa);
        $r->get(self::A . '/feature-flags', fn() => ['data' => array_map(fn($f) => ['key' => $f['k'], 'enabled' => (bool)$f['enabled'], 'rule' => json_decode((string)$f['rule'], true),
            'description' => $f['description'], 'updated_at' => $f['updated_at']], Database::platform()->all("SELECT * FROM feature_flags ORDER BY k"))], $sa);
        $r->put(self::A . '/feature-flags/{key}', function (Request $q) {
            $k = $q->param('key');
            if (!preg_match('/^[a-z0-9_.]{2,64}$/', $k)) throw HttpError::validation(['key' => 'Anahtar: küçük harf, rakam, _ ve .']);
            $rule = $q->input('rule');
            if ($rule !== null) {
                if (!is_array($rule)) throw HttpError::validation(['rule' => 'Kural nesne olmalı: {"companies":[..],"plans":[..]}']);
                $rule = ['companies' => array_values(array_map('intval', (array)($rule['companies'] ?? []))), 'plans' => array_values(array_map('strval', (array)($rule['plans'] ?? [])))];
            }
            $db = Database::platform(); $before = $db->one("SELECT * FROM feature_flags WHERE k=?", [$k]);
            $db->q("INSERT INTO feature_flags(k, enabled, rule, description, updated_at) VALUES(?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled), rule=VALUES(rule), description=COALESCE(VALUES(description), description), updated_at=NOW()",
                [$k, (bool)$q->input('enabled', $before['enabled'] ?? false) ? 1 : 0, $rule === null ? ($before['rule'] ?? null) : json_encode($rule), $q->input('description') === null ? null : mb_substr((string)$q->input('description'), 0, 300)]);
            FeatureFlags::reset();
            Audit::log('admin.feature_flag', "flag:$k", ['before' => $before ? ['enabled' => (bool)$before['enabled'], 'rule' => $before['rule']] : null, 'enabled' => (bool)$q->input('enabled', false), 'rule' => $rule], null);
            return ['ok' => true];
        }, $sa);
        $r->delete(self::A . '/feature-flags/{key}', function (Request $q) {
            $k = $q->param('key');
            if (!Database::platform()->q("DELETE FROM feature_flags WHERE k=?", [$k])->rowCount()) throw HttpError::notFound('Bayrak');
            FeatureFlags::reset();
            Audit::log('admin.feature_flag_deleted', "flag:$k", [], null);
            return ['ok' => true];
        }, $sa);

        $r->get(self::A . '/audit', function (Request $q) {
            [$page, $per, $off] = $q->paging();
            $w = ['1=1']; $p = [];
            foreach (['company_id', 'user_id'] as $k) if (!empty($q->query[$k])) { $w[] = "a.$k=?"; $p[] = (int)$q->query[$k]; }
            if (!empty($q->query['actor_type'])) { $w[] = 'a.actor_type=?'; $p[] = (string)$q->query['actor_type']; }
            if (!empty($q->query['action'])) { $w[] = 'a.action LIKE ?'; $p[] = addcslashes((string)$q->query['action'], '%_\\') . '%'; }
            if (!empty($q->query['date_from'])) { $w[] = 'a.created_at >= ?'; $p[] = (string)$q->query['date_from'] . ' 00:00:00'; }
            if (!empty($q->query['date_to'])) { $w[] = 'a.created_at <= ?'; $p[] = (string)$q->query['date_to'] . ' 23:59:59'; }
            $where = implode(' AND ', $w); $db = Database::platform();
            return ['data' => array_map(fn($a) => ['detail' => json_decode((string)$a['detail'], true)] + $a, $db->all("SELECT a.*, u.email user_email, c.name company_name FROM audit_log a
                    LEFT JOIN users u ON u.id=a.user_id LEFT JOIN companies c ON c.id=a.company_id WHERE $where ORDER BY a.id DESC LIMIT $per OFFSET $off", $p)),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)$db->val("SELECT COUNT(*) FROM audit_log a WHERE $where", $p)]];
        }, $sa);

        $r->get(self::A . '/contact-requests', fn(Request $q) => ['data' => Database::platform()->all("SELECT * FROM contact_requests" . (!empty($q->query['kind']) ? ' WHERE kind=?' : '') . " ORDER BY id DESC LIMIT 200",
            !empty($q->query['kind']) ? [(string)$q->query['kind']] : [])], $sa);
    }

    private static function companyStatus(Request $q, string $from, string $to): array
    {
        $id = $q->intParam('id'); $db = Database::platform();
        $c = $db->one("SELECT * FROM companies WHERE id=?", [$id]) ?? throw HttpError::notFound('Firma');
        if ($c['status'] !== $from) throw HttpError::validation(['status' => $to === 'suspended' ? 'Yalnız aktif firma askıya alınabilir.' : 'Yalnız askıdaki firma aktive edilebilir.']);
        $reason = mb_substr(trim((string)$q->input('reason', '')), 0, 300);
        if ($to === 'suspended' && mb_strlen($reason) < 3) throw HttpError::validation(['reason' => 'Askıya alma gerekçesi zorunlu.']);
        $db->q("UPDATE companies SET status=?, updated_at=NOW() WHERE id=?", [$to, $id]);
        Audit::log($to === 'suspended' ? 'admin.company_suspended' : 'admin.company_activated', "company:$id", ['reason' => $reason], $id);
        return ['ok' => true, 'status' => $to];
    }

    private static function userStatus(Request $q, string $to): array
    {
        $id = $q->intParam('id'); $db = Database::platform();
        if ($id === (int)$q->user['id']) throw HttpError::forbidden('Kendi hesabınızı devre dışı bırakamazsınız.');
        $u = $db->one("SELECT id, status FROM users WHERE id=?", [$id]) ?? throw HttpError::notFound('Kullanıcı');
        if ($u['status'] === 'deleted') throw HttpError::validation(['status' => 'Silinmiş kullanıcı değiştirilemez.']);
        $db->q("UPDATE users SET status=?, updated_at=NOW() WHERE id=?", [$to, $id]);
        Audit::log($to === 'disabled' ? 'admin.user_disabled' : 'admin.user_enabled', "user:$id", ['reason' => mb_substr((string)$q->input('reason', ''), 0, 300)], null);
        return ['ok' => true, 'status' => $to];
    }
}
