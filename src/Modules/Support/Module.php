<?php
declare(strict_types=1);

namespace Profit360\Modules\Support;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;

/** Firma tarafı destek talepleri + süreli destek erişimi (yalnız firma sahibi: data.manage). Abonelik süresi dolmuş olsa da çalışır. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $t = ['perm' => 'dashboard.view', 'write_requires_active' => false];

        $r->get('/api/v1/support/tickets', fn() => ['data' => Database::platform()->all(
            "SELECT t.id, t.subject, t.status, t.priority, t.created_at, t.updated_at, u.name created_by_name,
                    (SELECT COUNT(*) FROM support_messages m WHERE m.ticket_id=t.id) messages
             FROM support_tickets t LEFT JOIN users u ON u.id=t.user_id WHERE t.company_id=? ORDER BY t.updated_at DESC LIMIT 200", [Tenant::id()])], $t);

        $r->post('/api/v1/support/tickets', fn(Request $q) => SupportService::createTicket(Tenant::id(), $q->user, $q->json()), $t + ['rate' => ['ticket', 20, 3600]]);

        $r->get('/api/v1/support/tickets/{id}', fn(Request $q) => self::own($q->intParam('id')), $t);
        $r->get('/api/v1/support/tickets/{id}/messages', fn(Request $q) => ['data' => self::own($q->intParam('id'))['messages']], $t);
        $r->post('/api/v1/support/tickets/{id}/messages', function (Request $q) {
            $tk = self::own($q->intParam('id'));
            if ($tk['status'] === 'closed') Database::platform()->q("UPDATE support_tickets SET status='open' WHERE id=?", [$tk['id']]);   // kapalı talebe yazmak yeniden açar
            return SupportService::addMessage((int)$tk['id'], 'customer', (int)$q->user['id'], (string)$q->input('body', $q->input('message', '')));
        }, $t + ['rate' => ['ticket_msg', 60, 3600]]);
        $r->post('/api/v1/support/tickets/{id}/close', function (Request $q) {
            $tk = self::own($q->intParam('id'));
            Database::platform()->q("UPDATE support_tickets SET status='closed', updated_at=NOW() WHERE id=?", [$tk['id']]);
            return ['ok' => true];
        }, $t);

        // Destek erişimi (finans verisi özetine süreli izin): yalnız firma sahibi
        $o = ['perm' => 'data.manage', 'write_requires_active' => false];
        $r->get('/api/v1/support/access-grants', fn() => ['data' => array_map([SupportService::class, 'presentGrant'],
            Database::platform()->all("SELECT * FROM support_access_grants WHERE company_id=? ORDER BY id DESC LIMIT 50", [Tenant::id()]))], $o);
        $r->post('/api/v1/support/access-grants', fn(Request $q) => SupportService::grant((int)Tenant::id(), (int)$q->user['id'], (int)$q->input('hours', 0), (string)$q->input('reason', '')), $o);
        $r->delete('/api/v1/support/access-grants/{id}', function (Request $q) { SupportService::revoke((int)Tenant::id(), $q->intParam('id')); return ['ok' => true]; }, $o);
    }

    private static function own(int $id): array
    {
        $tk = SupportService::ticket($id);
        if ((int)$tk['company_id'] !== (int)Tenant::id()) throw HttpError::notFound('Destek talebi');
        return $tk;
    }
}
