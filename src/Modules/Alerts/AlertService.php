<?php
declare(strict_types=1);

namespace Profit360\Modules\Alerts;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;

/**
 * Uyarı deposu. Her sorun tek satırdır (dedupe_key benzersiz):
 *  - raise(): yoksa açar; açık/okunmuş ise içeriği günceller; çözülmüşse YENİDEN AÇAR; kullanıcı kapattıysa (dismissed) kapalı bırakır.
 *  - resolve(): koşul ortadan kalkınca açık/okunmuş/kapatılmış uyarıyı 'resolved' yapar (sorun tekrar ederse yeniden açılır).
 *
 * Genişleme noktası (PROFIT AI): kural dışı kaynaklar aynı raise() kapısını source='ai' ile kullanır; dedupe_key 'ai:<konu>:<varlık>'
 * biçiminde olmalıdır. AI kaynağı kendi değerlendirmesinde reconcile('ai_<kural>', ...) ile kendi uyarılarını çözer —
 * kural tabanlı uyarılara (source='rule') dokunmaz. Bkz. AlertRules::evaluate().
 */
final class AlertService
{
    public const SEVERITIES = ['critical' => 'Kritik', 'warning' => 'Uyarı', 'info' => 'Bilgi'];
    public const RULE_LABELS = [
        'loss_product' => 'Zarar eden ürünler', 'missing_cost' => 'Maliyeti eksik ürünler', 'margin_below_target' => 'Hedef marjın altında',
        'commission_changed' => 'Komisyon oranı değişti', 'shipping_increase' => 'Kargo maliyeti arttı', 'return_rate_high' => 'İade oranı yüksek',
        'payout_difference' => 'Hakediş ödeme farkı', 'store_disconnected' => 'Mağaza bağlantısı koptu', 'sync_failed' => 'Senkronizasyon başarısız',
        'subscription_expiring' => 'Abonelik sona eriyor',
        'promo_tariff_expired' => 'Komisyon tarifesinin süresi doldu',
    ];

    private static function db(): Db { return Database::tenant(); }

    public static function raise(string $rule, string $severity, string $title, ?string $body, string $dedupeKey, ?string $actionUrl = null,
                                 ?string $entity = null, ?string $entityId = null, array $data = [], string $source = 'rule'): int
    {
        if (!isset(self::SEVERITIES[$severity])) throw new \InvalidArgumentException("Geçersiz önem: $severity");
        $db = self::db(); $now = date('Y-m-d H:i:s');
        $row = ['rule' => mb_substr($rule, 0, 40), 'severity' => $severity, 'title' => mb_substr($title, 0, 200), 'body' => $body === null ? null : mb_substr($body, 0, 1000),
            'entity' => $entity, 'entity_id' => $entityId, 'action_url' => $actionUrl === null ? null : mb_substr($actionUrl, 0, 300), 'data' => $data, 'source' => $source];
        return $db->tx(function (Db $db) use ($row, $dedupeKey, $now) {
            $cur = $db->one("SELECT id, status FROM alerts WHERE dedupe_key=? FOR UPDATE", [$dedupeKey]);
            if (!$cur) return $db->insert('alerts', $row + ['dedupe_key' => mb_substr($dedupeKey, 0, 160), 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
            $set = $row + ['updated_at' => $now];
            if ($cur['status'] === 'resolved') $set += ['status' => 'open', 'resolved_at' => null, 'created_at' => $now];
            $db->update('alerts', $set, 'id=?', [$cur['id']]);
            return (int)$cur['id'];
        });
    }

    public static function resolve(string $dedupeKey): bool
    {
        return self::db()->q("UPDATE alerts SET status='resolved', resolved_at=NOW(), updated_at=NOW() WHERE dedupe_key=? AND status<>'resolved'", [$dedupeKey])->rowCount() > 0;
    }

    /** Bir kuralın şu an geçerli dedupe anahtarları dışındaki açık uyarılarını çözer. */
    public static function reconcile(string $rule, array $activeKeys, string $source = 'rule'): int
    {
        $n = 0;
        foreach (self::db()->all("SELECT dedupe_key FROM alerts WHERE rule=? AND source=? AND status<>'resolved'", [$rule, $source]) as $r)
            if (!in_array($r['dedupe_key'], $activeKeys, true) && self::resolve($r['dedupe_key'])) $n++;
        return $n;
    }

    public static function list(array $q, int $page, int $per, int $off): array
    {
        $db = self::db(); $p = [];
        $status = (string)($q['status'] ?? 'open');
        $w = match ($status) {
            'open', 'active' => " WHERE status IN ('open','read')",
            'unread' => " WHERE status='open'",
            'read', 'resolved', 'dismissed' => " WHERE status='$status'",
            'all' => " WHERE 1=1",
            default => throw HttpError::validation(['status' => 'Durum: open, unread, read, resolved, dismissed ya da all.']),
        };
        if (!empty($q['rule']) && isset(self::RULE_LABELS[$q['rule']])) { $w .= " AND rule=?"; $p[] = $q['rule']; }
        if (!empty($q['severity']) && isset(self::SEVERITIES[$q['severity']])) { $w .= " AND severity=?"; $p[] = $q['severity']; }
        $total = (int)$db->val("SELECT COUNT(*) FROM alerts$w", $p);
        $rows = $db->all("SELECT * FROM alerts$w ORDER BY FIELD(severity,'critical','warning','info'), status='read', updated_at DESC, id DESC LIMIT $per OFFSET $off", $p);
        return ['data' => array_map([self::class, 'present'], $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'unread' => self::unread()]];
    }

    public static function unread(): int { return (int)self::db()->val("SELECT COUNT(*) FROM alerts WHERE status='open'"); }

    public static function present(array $a): array
    {
        return [
            'id' => (int)$a['id'], 'rule' => $a['rule'], 'rule_label' => self::RULE_LABELS[$a['rule']] ?? $a['rule'], 'severity' => $a['severity'],
            'severity_label' => self::SEVERITIES[$a['severity']] ?? $a['severity'], 'title' => $a['title'], 'body' => $a['body'], 'action_url' => $a['action_url'],
            'entity' => $a['entity'], 'entity_id' => $a['entity_id'], 'data' => json_decode((string)$a['data'], true) ?: (object)[], 'source' => $a['source'],
            'status' => $a['status'], 'created_at' => $a['created_at'], 'updated_at' => $a['updated_at'], 'resolved_at' => $a['resolved_at'],
        ];
    }

    public static function setStatus(int $id, string $status): array
    {
        $db = self::db();
        $a = $db->one("SELECT * FROM alerts WHERE id=?", [$id]) ?? throw HttpError::notFound('Uyarı');
        if ($status === 'read' && $a['status'] === 'open') $db->q("UPDATE alerts SET status='read', updated_at=NOW() WHERE id=?", [$id]);
        if ($status === 'dismissed' && in_array($a['status'], ['open', 'read'], true)) $db->q("UPDATE alerts SET status='dismissed', updated_at=NOW() WHERE id=?", [$id]);
        return self::present($db->one("SELECT * FROM alerts WHERE id=?", [$id]));
    }

    public static function readAll(): int { return self::db()->q("UPDATE alerts SET status='read', updated_at=NOW() WHERE status='open'")->rowCount(); }
}
