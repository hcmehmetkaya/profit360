<?php
declare(strict_types=1);

namespace Profit360\Modules\Support;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;

/**
 * Destek talepleri ve süreli destek erişimi.
 * Super Admin firma finans verisini VARSAYILAN olarak göremez; firma sahibi 24 ya da 72 saatlik, gerekçeli erişim verir ve istediği an geri alır.
 */
final class SupportService
{
    public const GRANT_HOURS = [24, 72];
    public const STATUSES = ['open', 'pending', 'closed'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    /** Etkin (süresi dolmamış, geri alınmamış) destek erişimi. */
    public static function activeGrant(int $companyId): ?array
    {
        return Database::platform()->one("SELECT * FROM support_access_grants WHERE company_id=? AND revoked_at IS NULL AND expires_at > NOW() ORDER BY expires_at DESC LIMIT 1", [$companyId]);
    }

    public static function grant(int $companyId, int $userId, int $hours, string $reason): array
    {
        if (!in_array($hours, self::GRANT_HOURS, true)) throw HttpError::validation(['hours' => 'Süre 24 ya da 72 saat olmalı.']);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) throw HttpError::validation(['reason' => 'Erişim gerekçesini yazın (ör. destek talebi numarası).']);
        $db = Database::platform();
        $id = $db->insert('support_access_grants', ['company_id' => $companyId, 'granted_by' => $userId, 'reason' => mb_substr($reason, 0, 300),
            'expires_at' => date('Y-m-d H:i:s', time() + $hours * 3600), 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('support.access_granted', "grant:$id", ['hours' => $hours, 'reason' => $reason], $companyId);
        return self::presentGrant($db->one("SELECT * FROM support_access_grants WHERE id=?", [$id]));
    }

    public static function revoke(int $companyId, int $grantId): void
    {
        $n = Database::platform()->q("UPDATE support_access_grants SET revoked_at=NOW() WHERE id=? AND company_id=? AND revoked_at IS NULL", [$grantId, $companyId])->rowCount();
        if (!$n) throw HttpError::notFound('Erişim izni');
        Audit::log('support.access_revoked', "grant:$grantId", [], $companyId);
    }

    public static function presentGrant(array $g): array
    {
        $active = $g['revoked_at'] === null && $g['expires_at'] > date('Y-m-d H:i:s');
        return ['id' => (int)$g['id'], 'company_id' => (int)$g['company_id'], 'granted_by' => (int)$g['granted_by'], 'reason' => $g['reason'], 'expires_at' => $g['expires_at'],
            'revoked_at' => $g['revoked_at'], 'created_at' => $g['created_at'], 'active' => $active];
    }

    public static function createTicket(?int $companyId, array $user, array $d): array
    {
        $subject = trim((string)($d['subject'] ?? '')); $body = trim((string)($d['message'] ?? $d['body'] ?? ''));
        $err = [];
        if (mb_strlen($subject) < 3) $err['subject'] = 'Konu en az 3 karakter olmalı.';
        if (mb_strlen($body) < 5) $err['message'] = 'Mesajınızı yazın.';
        $prio = in_array($d['priority'] ?? 'normal', self::PRIORITIES, true) ? (string)($d['priority'] ?? 'normal') : 'normal';
        if ($err) throw HttpError::validation($err);
        $db = Database::platform(); $now = date('Y-m-d H:i:s');
        $id = $db->tx(function ($db) use ($companyId, $user, $subject, $body, $prio, $now) {
            $id = $db->insert('support_tickets', ['company_id' => $companyId, 'user_id' => $user['id'], 'email' => $user['email'], 'subject' => mb_substr($subject, 0, 200),
                'status' => 'open', 'priority' => $prio, 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('support_messages', ['ticket_id' => $id, 'author_type' => 'customer', 'author_id' => $user['id'], 'body' => mb_substr($body, 0, 20000), 'created_at' => $now]);
            return $id;
        });
        Audit::log('support.ticket_created', "ticket:$id", ['subject' => $subject], $companyId);
        return self::ticket($id);
    }

    public static function addMessage(int $ticketId, string $authorType, int $authorId, string $body): array
    {
        $body = trim($body);
        if (mb_strlen($body) < 1) throw HttpError::validation(['body' => 'Mesaj boş olamaz.']);
        $db = Database::platform();
        $db->insert('support_messages', ['ticket_id' => $ticketId, 'author_type' => $authorType, 'author_id' => $authorId, 'body' => mb_substr($body, 0, 20000), 'created_at' => date('Y-m-d H:i:s')]);
        // müşteri yazınca "open", ekip yazınca "pending" (müşteri yanıtı bekleniyor)
        $db->q("UPDATE support_tickets SET status=?, updated_at=NOW() WHERE id=?", [$authorType === 'staff' ? 'pending' : 'open', $ticketId]);
        return self::ticket($ticketId);
    }

    public static function ticket(int $id): array
    {
        $db = Database::platform();
        $t = $db->one("SELECT * FROM support_tickets WHERE id=?", [$id]) ?? throw HttpError::notFound('Destek talebi');
        $t['messages'] = array_map(fn($m) => ['id' => (int)$m['id'], 'author_type' => $m['author_type'], 'author_name' => $m['author_name'] ?? null, 'body' => $m['body'], 'created_at' => $m['created_at']],
            $db->all("SELECT m.*, u.name author_name FROM support_messages m LEFT JOIN users u ON u.id=m.author_id WHERE m.ticket_id=? ORDER BY m.id", [$id]));
        return $t;
    }
}
