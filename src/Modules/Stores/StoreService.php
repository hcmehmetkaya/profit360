<?php
declare(strict_types=1);

namespace Profit360\Modules\Stores;

use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceRegistry;
use Profit360\Modules\Marketplace\SyncService;
use Profit360\Modules\Platform\RulesValidator;

/**
 * Mağaza bağlantıları. Kimlik bilgileri Crypto::encryptJson ile şifreli saklanır, API yanıtlarında ASLA dönmez
 * (yalnız maskeli credentials_hint). Bağlantı testi başarısızsa mağaza kaydedilmez (422 fields.credentials).
 */
final class StoreService
{
    public static function present(array $s): array
    {
        return [
            'id' => (int)$s['id'], 'marketplace' => $s['marketplace'], 'name' => $s['name'], 'status' => $s['status'],
            'external_seller_id' => $s['external_seller_id'], 'credentials_hint' => $s['credentials_hint'],
            'last_sync_at' => $s['last_sync_at'], 'last_success_at' => $s['last_success_at'], 'last_error' => $s['last_error'],
            'sync_from' => $s['sync_from'], 'rules' => RulesValidator::present(json_decode((string)$s['rules'], true) ?: []),
            'is_test_env' => (bool)$s['is_test_env'], 'consecutive_failures' => (int)$s['consecutive_failures'], 'created_at' => $s['created_at'],
        ];
    }

    public static function find(int $id): array
    {
        return Database::tenant()->one("SELECT * FROM stores WHERE id=? AND deleted_at IS NULL", [$id]) ?? throw HttpError::notFound('Mağaza');
    }

    /** Girdi kimlik bilgileri → temiz dizi (yalnız tanımlı alanlar). $existing verilirse kısmi güncelleme birleştirilir. */
    public static function validateCredentials(string $marketplace, mixed $in, array $existing = []): array
    {
        $fields = MarketplaceRegistry::credentialFields($marketplace);
        if (!$fields) return [];
        if (!is_array($in)) throw HttpError::validation(['credentials' => 'Bağlantı bilgilerini girin.']);
        $out = []; $err = [];
        foreach ($fields as $f) {
            $v = array_key_exists($f['key'], $in) ? trim((string)(is_scalar($in[$f['key']]) ? $in[$f['key']] : '')) : (string)($existing[$f['key']] ?? '');
            if ($v === '' && $f['required']) { $err['credentials.' . $f['key']] = $f['label'] . ' zorunlu.'; continue; }
            if (mb_strlen($v) > 500) { $err['credentials.' . $f['key']] = $f['label'] . ' çok uzun.'; continue; }
            $out[$f['key']] = $v;
        }
        if ($err) throw HttpError::validation(['credentials' => 'Bağlantı bilgilerini eksiksiz girin.'] + $err);
        return $out;
    }

    /** Bağlantı testi; başarısızsa 422 fields.credentials. */
    public static function assertConnection(string $marketplace, array $creds, bool $testEnv): array
    {
        $r = self::test($marketplace, $creds, $testEnv, 'test:' . Tenant::id());
        if (!$r['ok']) throw HttpError::validation(['credentials' => $r['message']], 'Pazaryeri bağlantısı doğrulanamadı.');
        return $r;
    }

    public static function test(string $marketplace, array $creds, bool $testEnv, string $pacing): array
    {
        $a = MarketplaceRegistry::adapter($marketplace, $creds, [], $pacing, $testEnv);
        if (!$a) return ['ok' => true, 'message' => 'Bu mağaza dosya aktarımıyla beslenir; bağlantı testi gerekmez.'];
        try { return $a->testConnection(); }
        catch (MarketplaceError $e) { return ['ok' => false, 'message' => $e->kind === MarketplaceError::HTTP ? $e->getMessage() : $e->getMessage()]; }
    }

    private static function hint(string $marketplace, array $creds): ?string
    {
        $k = MarketplaceRegistry::get($marketplace)['hint_key'] ?? null;
        return $k && ($creds[$k] ?? '') !== '' ? Crypto::mask($creds[$k]) : null;
    }

    private static function syncFrom(mixed $v): string
    {
        if ($v === null || $v === '') return date('Y-m-d', strtotime('-90 days'));
        $d = is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : null;
        if (!$d || $d > date('Y-m-d')) throw HttpError::validation(['sync_from' => 'Geçerli bir başlangıç tarihi girin (bugün ya da öncesi, YYYY-AA-GG).']);
        if ($d < date('Y-m-d', strtotime('-3 years'))) throw HttpError::validation(['sync_from' => 'Başlangıç tarihi en fazla 3 yıl öncesi olabilir.']);
        return $d;
    }

    public static function create(array $d, int $userId): array
    {
        $db = Database::tenant();
        $mp = (string)($d['marketplace'] ?? '');
        $def = MarketplaceRegistry::get($mp) ?? throw HttpError::validation(['marketplace' => 'Geçersiz pazaryeri.']);
        if ($def['status'] !== 'available') throw HttpError::validation(['marketplace' => $def['name'] . ' entegrasyonu yakında. Şimdilik verilerinizi Excel/CSV ile aktarabilirsiniz.']);
        $name = trim((string)($d['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 160) throw HttpError::validation(['name' => 'Mağaza adı 2-160 karakter olmalı.']);
        Entitlements::assertCanAddStore(Tenant::require(), (int)$db->val("SELECT COUNT(*) FROM stores WHERE deleted_at IS NULL"));
        $creds = self::validateCredentials($mp, $d['credentials'] ?? null);
        $syncFrom = self::syncFrom($d['sync_from'] ?? null);
        $rules = isset($d['rules']) && is_array($d['rules']) ? RulesValidator::validate($d['rules']) : [];
        $testEnv = !empty($d['is_test_env']) && !empty($def['supports_test_env']);
        $seller = ($k = $def['seller_key'] ?? null) ? mb_substr((string)($creds[$k] ?? ''), 0, 80) : null;
        if ($seller && $db->val("SELECT 1 FROM stores WHERE marketplace=? AND external_seller_id=? AND deleted_at IS NULL", [$mp, $seller]))
            throw HttpError::validation(['credentials' => 'Bu pazaryeri mağazası zaten bağlı.']);
        if ($creds) self::assertConnection($mp, $creds, $testEnv);
        $now = date('Y-m-d H:i:s');
        $id = $db->insert('stores', ['marketplace' => $mp, 'name' => $name, 'external_seller_id' => $seller ?: null, 'credentials_enc' => $creds ? Crypto::encryptJson($creds) : null,
            'credentials_hint' => self::hint($mp, $creds), 'rules' => $rules ?: null, 'status' => 'active', 'is_test_env' => (int)$testEnv, 'sync_from' => $syncFrom,
            'created_at' => $now, 'updated_at' => $now]);
        Audit::log('store.created', "store:$id", ['marketplace' => $mp, 'name' => $name]);
        if ($creds) SyncService::enqueue($id, 'full', 'manual');
        return self::present(self::find($id));
    }

    public static function update(int $id, array $d): array
    {
        $db = Database::tenant(); $s = self::find($id); $set = [];
        if (array_key_exists('name', $d)) {
            $name = trim((string)$d['name']);
            if (mb_strlen($name) < 2 || mb_strlen($name) > 160) throw HttpError::validation(['name' => 'Mağaza adı 2-160 karakter olmalı.']);
            $set['name'] = $name;
        }
        if (array_key_exists('credentials', $d) && $d['credentials'] !== null && MarketplaceRegistry::credentialFields($s['marketplace'])) {
            $creds = self::validateCredentials($s['marketplace'], $d['credentials'], Crypto::decryptJson($s['credentials_enc']));
            self::assertConnection($s['marketplace'], $creds, (bool)$s['is_test_env']);
            $set += ['credentials_enc' => Crypto::encryptJson($creds), 'credentials_hint' => self::hint($s['marketplace'], $creds), 'last_error' => null, 'consecutive_failures' => 0];
            if ($s['status'] === 'auth_failed') $set['status'] = 'active';
        }
        $rulesChanged = false;
        if (array_key_exists('rules', $d)) {
            $rules = is_array($d['rules']) ? RulesValidator::validate($d['rules']) : [];
            $set['rules'] = $rules ?: null; $rulesChanged = true;
        }
        if (array_key_exists('status', $d)) {
            if (!in_array($d['status'], ['active', 'paused'], true)) throw HttpError::validation(['status' => 'Durum "active" ya da "paused" olmalı.']);
            if ($d['status'] === 'active' && ($set['status'] ?? $s['status']) === 'auth_failed') throw HttpError::validation(['status' => 'Önce bağlantı bilgilerini güncelleyin.']);
            $set['status'] = $d['status'];
        }
        if ($set) {
            $set['updated_at'] = date('Y-m-d H:i:s');
            $db->update('stores', $set, 'id=?', [$id]);
            Audit::log('store.updated', "store:$id", ['fields' => array_values(array_diff(array_keys($set), ['credentials_enc', 'credentials_hint', 'updated_at'])), 'credentials_changed' => isset($set['credentials_enc'])]);
            if ($rulesChanged) {
                $db->insert('change_log', ['entity' => 'store_rules', 'entity_id' => (string)$id, 'action' => 'update', 'before_data' => $s['rules'] ?: null, 'after_data' => $set['rules'] ?? null, 'created_at' => date('Y-m-d H:i:s')]);
                Queue::push('profit.recalculate_range', ['from' => date('Y-m-d', strtotime('-400 days')), 'to' => date('Y-m-d'), 'store_id' => $id, 'reason' => 'rule_change'], null, 'recalc:store_rules:' . Tenant::id() . ':' . $id, 5);
            }
        }
        return self::present(self::find($id));
    }

    public static function delete(int $id): void
    {
        $s = self::find($id);
        Database::tenant()->q("UPDATE stores SET deleted_at=NOW(), status='disconnected', credentials_enc=NULL, credentials_hint=NULL, sync_cursor=NULL, updated_at=NOW() WHERE id=?", [$id]);
        Audit::log('store.deleted', "store:$id", ['marketplace' => $s['marketplace'], 'name' => $s['name']]);
    }
}
