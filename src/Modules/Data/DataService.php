<?php
declare(strict_types=1);

namespace Profit360\Modules\Data;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\SubscriptionService;
use Profit360\Modules\Integration\IntegrationService;
use ZipArchive;

/**
 * KVKK veri hakları (docs/KVKK.md):
 *  - Tam dışa aktarma: firma veritabanındaki her tablo + platformdaki firma kayıtları → zip (tablo başına CSV). Sırlar (stores.credentials_enc vb.) ÇIKARILIR.
 *    İndirme bağlantısı 24 saat geçerlidir; süre dolunca dosya silinir.
 *  - Firma silme: firma adının birebir yazılmasıyla onay → status='deleted' (30 gün geri alınabilir), sonra firma veritabanı tamamen kaldırılır.
 *    Üyelikler ve denetim kayıtları denetim amacıyla platformda kalır.
 */
final class DataService
{
    public const EXPORT_TTL_HOURS = 24;
    public const PURGE_AFTER_DAYS = 30;
    /** Dışa aktarmada asla yer almayacak sütunlar (sır / şifreli veri). */
    private const SECRET_COLUMN = '/(_enc$|secret|password|^credentials)/i';
    private const SKIP_TABLES = ['schema_migrations'];

    public static function requestExport(int $companyId, int $userId): array
    {
        $db = Database::platform();
        if ($db->val("SELECT 1 FROM data_exports WHERE company_id=? AND status IN ('queued','running') AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)", [$companyId]))
            throw new HttpError(409, 'export_in_progress', 'Devam eden bir dışa aktarma var. Tamamlandığında indirme bağlantısı burada görünecek.');
        $id = $db->insert('data_exports', ['company_id' => $companyId, 'requested_by' => $userId, 'status' => 'queued', 'created_at' => date('Y-m-d H:i:s')]);
        Queue::push('data.export', ['export_id' => $id], $companyId, 'data.export:' . $id);
        Audit::log('data.export_requested', "data_export:$id", [], $companyId);
        return self::present($db->one("SELECT * FROM data_exports WHERE id=?", [$id]));
    }

    public static function present(array $e): array
    {
        $ready = $e['status'] === 'done' && $e['expires_at'] > date('Y-m-d H:i:s');
        return ['id' => (int)$e['id'], 'status' => $e['status'], 'size_bytes' => $e['size_bytes'] === null ? null : (int)$e['size_bytes'], 'tables' => $e['tables_count'] === null ? null : (int)$e['tables_count'],
            'error' => $e['error'], 'created_at' => $e['created_at'], 'finished_at' => $e['finished_at'], 'expires_at' => $e['expires_at'],
            'download_url' => $ready ? '/api/v1/data/exports/' . (int)$e['id'] . '/download' : null];
    }

    private static function dir(int $companyId): string
    {
        $d = Config::get('storage') . '/exports/kvkk/' . $companyId;
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    /** İş: zip üretir. Firma bağlamında (Queue tenant'ı seçer) çalışır. */
    public static function runExport(int $exportId): array
    {
        $pdb = Database::platform();
        $e = $pdb->one("SELECT * FROM data_exports WHERE id=?", [$exportId]);
        if (!$e || !in_array($e['status'], ['queued', 'running'], true)) return ['skipped' => true];
        $cid = (int)$e['company_id'];
        if (Tenant::id() !== $cid) throw new \RuntimeException('Dışa aktarma firma bağlamı uyuşmuyor.');
        $pdb->q("UPDATE data_exports SET status='running' WHERE id=?", [$exportId]);
        $file = self::dir($cid) . '/export-' . $exportId . '-' . bin2hex(random_bytes(8)) . '.zip';
        $tmpFiles = [];
        try {
            $zip = new ZipArchive();
            if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('Zip dosyası oluşturulamadı.');
            $n = 0;
            $tdb = Database::tenant();
            foreach ($tdb->all("SHOW FULL TABLES WHERE Table_type='BASE TABLE'") as $row) {
                $table = (string)array_values($row)[0];
                if (in_array($table, self::SKIP_TABLES, true)) continue;
                $tmpFiles[] = $tmp = self::tableCsv($tdb, $table);
                $zip->addFile($tmp, 'firma/' . $table . '.csv'); $n++;
            }
            // platformdaki firma kayıtları (finans verisi değil; hesap / abonelik / destek kayıtları)
            $platform = [
                'firma' => ["SELECT id, slug, name, legal_name, tax_office, tax_no, phone, city, sector, currency, status, is_demo, mode, kobifix_tenant, created_at, updated_at FROM companies WHERE id=?", [$cid]],
                'kullanicilar' => ["SELECT u.id, u.name, u.email, m.role, m.created_at joined_at, u.last_login_at FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.company_id=?", [$cid]],
                'abonelik' => ["SELECT plan_code, status, billing_period, trial_ends_at, current_period_start, current_period_end, cancel_at_period_end, cancelled_at, pending_plan_code, provider, created_at FROM subscriptions WHERE company_id=?", [$cid]],
                'abonelik_olaylari' => ["SELECT type, from_plan, to_plan, data, created_at FROM subscription_events WHERE company_id=? ORDER BY id", [$cid]],
                'odemeler' => ["SELECT id, plan_code, billing_period, purpose, amount, discount, vat, total, currency, coupon_code, provider, provider_ref, status, is_test, period_start, period_end, paid_at, created_at FROM payments WHERE company_id=? ORDER BY id", [$cid]],
                'destek_talepleri' => ["SELECT id, subject, status, priority, created_at, updated_at FROM support_tickets WHERE company_id=? ORDER BY id", [$cid]],
                'destek_mesajlari' => ["SELECT m.ticket_id, m.author_type, m.body, m.created_at FROM support_messages m JOIN support_tickets t ON t.id=m.ticket_id WHERE t.company_id=? ORDER BY m.id", [$cid]],
                'destek_erisim_izinleri' => ["SELECT id, reason, expires_at, revoked_at, created_at FROM support_access_grants WHERE company_id=? ORDER BY id", [$cid]],
                'denetim_kayitlari' => ["SELECT created_at, actor_type, user_id, action, target, ip FROM audit_log WHERE company_id=? ORDER BY id", [$cid]],
            ];
            foreach ($platform as $name => [$sql, $p]) {
                $tmpFiles[] = $tmp = self::queryCsv($pdb->all($sql, $p));
                $zip->addFile($tmp, 'hesap/' . $name . '.csv'); $n++;
            }
            $zip->addFromString('BENIOKU.txt', self::readme($cid));
            if (!$zip->close()) throw new \RuntimeException('Zip dosyası yazılamadı.');
            $pdb->q("UPDATE data_exports SET status='done', file_path=?, size_bytes=?, tables_count=?, finished_at=NOW(), expires_at=DATE_ADD(NOW(), INTERVAL " . self::EXPORT_TTL_HOURS . " HOUR) WHERE id=?",
                [$file, filesize($file), $n, $exportId]);
            Audit::log('data.export_ready', "data_export:$exportId", ['tables' => $n], $cid);
            return ['export_id' => $exportId, 'tables' => $n];
        } catch (\Throwable $ex) {
            @unlink($file);
            $pdb->q("UPDATE data_exports SET status='failed', error=?, finished_at=NOW() WHERE id=?", [mb_substr($ex->getMessage(), 0, 500), $exportId]);
            throw $ex;
        } finally {
            foreach ($tmpFiles as $t) @unlink($t);
        }
    }

    /** Tabloyu parça parça CSV'ye yazar (bellek dostu). Sır sütunları atlanır. */
    private static function tableCsv(Db $db, string $table): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) throw new \RuntimeException('Geçersiz tablo adı.');
        $cols = array_values(array_filter(array_column($db->all("SHOW COLUMNS FROM `$table`"), 'Field'), fn($c) => !preg_match(self::SECRET_COLUMN, (string)$c)));
        $pk = array_column($db->all("SHOW KEYS FROM `$table` WHERE Key_name='PRIMARY'"), 'Column_name');
        $order = $pk ? ' ORDER BY `' . implode('`,`', $pk) . '`' : '';
        $tmp = tempnam(sys_get_temp_dir(), 'p360x');
        $fh = fopen($tmp, 'w');
        fwrite($fh, "\xEF\xBB\xBF");                                           // Excel için UTF-8 BOM
        fputcsv($fh, $cols);
        $sel = '`' . implode('`,`', $cols) . '`';
        for ($off = 0; ; $off += 5000) {
            $rows = $db->all("SELECT $sel FROM `$table`$order LIMIT 5000 OFFSET $off");
            foreach ($rows as $r) fputcsv($fh, array_map(fn($v) => $v === null ? '' : (string)$v, array_values($r)));
            if (count($rows) < 5000) break;
        }
        fclose($fh);
        return $tmp;
    }

    private static function queryCsv(array $rows): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'p360x');
        $fh = fopen($tmp, 'w');
        fwrite($fh, "\xEF\xBB\xBF");
        if ($rows) {
            fputcsv($fh, array_keys($rows[0]));
            foreach ($rows as $r) fputcsv($fh, array_map(fn($v) => $v === null ? '' : (string)$v, array_values($r)));
        }
        fclose($fh);
        return $tmp;
    }

    private static function readme(int $cid): string
    {
        return "KOBIFIX PROFIT360 - firma verisi dışa aktarımı (KVKK)\r\nFirma no: $cid\r\nOluşturulma: " . date('Y-m-d H:i:s') . " (Europe/Istanbul)\r\n\r\n"
            . "firma/  : firmanın kendi veritabanındaki tablolar (sipariş, ürün, maliyet, finans hareketi, kârlılık...).\r\n"
            . "hesap/  : platformdaki firma kayıtları (kullanıcılar, abonelik, ödemeler, destek, denetim kayıtları).\r\n\r\n"
            . "Tutarlar KURUŞ cinsinden tam sayıdır (12345 = 123,45 TL). Oranlar baz puandır (2000 = %20).\r\n"
            . "Pazaryeri API anahtarları ve diğer sırlar güvenlik nedeniyle dışa aktarıma DAHİL EDİLMEZ.\r\n"
            . "Müşteri (alıcı) kişisel verisi PROFIT360'ta tutulmaz; siparişlerde yalnız il bilgisi bulunur.\r\n";
    }

    public static function download(int $companyId, int $exportId): array
    {
        $e = Database::platform()->one("SELECT * FROM data_exports WHERE id=? AND company_id=?", [$exportId, $companyId]) ?? throw HttpError::notFound('Dışa aktarma');
        if ($e['status'] !== 'done' || !$e['file_path'] || $e['expires_at'] <= date('Y-m-d H:i:s') || !is_file($e['file_path']))
            throw new HttpError(410, 'export_expired', 'İndirme bağlantısının süresi dolmuş ya da dosya hazır değil. Yeni bir dışa aktarma başlatın.');
        Audit::log('data.export_downloaded', "data_export:$exportId", [], $companyId);
        return $e;
    }

    /** Süresi dolan dışa aktarma dosyalarını siler (cron). */
    public static function cleanupExports(?int $companyId = null): int
    {
        $db = Database::platform(); $n = 0;
        $sql = "SELECT * FROM data_exports WHERE status='done' AND expires_at <= NOW()" . ($companyId ? ' AND company_id=' . (int)$companyId : '');
        foreach ($db->all($sql) as $e) {
            if ($e['file_path'] && is_file($e['file_path'])) @unlink($e['file_path']);
            $db->q("UPDATE data_exports SET status='expired', file_path=NULL WHERE id=?", [$e['id']]);
            $n++;
        }
        return $n;
    }

    /**
     * Firma silme. Onay: firma adının BİREBİR yazılması (büyük/küçük harf dahil; yalnız baştaki/sondaki boşluk yok sayılır).
     * Firma 'deleted' olur, oturum firmadan çıkar, entegrasyon anahtarları iptal edilir, abonelik kapanır;
     * firma veritabanı 30 gün sonra kuyruktaki iş tarafından kaldırılır (bu sürede super admin geri alabilir).
     */
    public static function deleteCompany(array $company, int $userId, string $confirmName): array
    {
        $cid = (int)$company['id'];
        if ($confirmName === '' || trim($confirmName) !== (string)$company['name'])
            throw HttpError::validation(['confirm_name' => 'Onay için firma adını birebir yazın: ' . $company['name']], 'Firma adı eşleşmiyor.');
        $db = Database::platform();
        $now = date('Y-m-d H:i:s');
        Audit::log('data.company_deleted', "company:$cid", ['name' => $company['name'], 'db' => $company['db_name'], 'purge_after_days' => self::PURGE_AFTER_DAYS], $cid);
        $db->q("UPDATE companies SET status='deleted', deleted_at=?, updated_at=? WHERE id=?", [$now, $now, $cid]);
        SubscriptionService::cancelForDeletion($cid, $userId);
        IntegrationService::revokeAll($cid);
        self::schedulePurge($cid, $now);
        return ['ok' => true, 'deleted_at' => $now, 'purge_after' => date('Y-m-d H:i:s', strtotime($now . ' +' . self::PURGE_AFTER_DAYS . ' days'))];
    }

    public static function schedulePurge(int $cid, string $deletedAt): void
    {
        // jobs.company_id NULL olmalı: silinmiş firmaya Tenant::switchTo yapılamaz; firma kimliği yükte.
        // (Queue::push null'ı etkin firmayla doldurduğu için bağlam geçici olarak boşaltılır.)
        $prev = Tenant::current();
        Tenant::set(null);
        try { Queue::push('data.purge_company', ['company_id' => $cid], null, 'purge:' . $cid . ':' . strtotime($deletedAt), self::PURGE_AFTER_DAYS * 86400, 10); }
        finally { Tenant::set($prev); }
    }

    /** İş: 30 gün dolduysa ve firma hâlâ silinmiş durumdaysa veritabanını kaldırır. Denetim kaydı ÖNCE yazılır. */
    public static function purgeCompany(int $cid, bool $force = false): array
    {
        $db = Database::platform();
        $c = $db->one("SELECT * FROM companies WHERE id=?", [$cid]);
        if (!$c || $c['status'] !== 'deleted' || !$c['deleted_at']) return ['skipped' => 'not_deleted'];
        if (!$force && strtotime((string)$c['deleted_at']) > time() - self::PURGE_AFTER_DAYS * 86400 + 60) return ['skipped' => 'not_due'];
        if (!$c['db_name']) return ['skipped' => 'already_purged'];
        Audit::context(null, 'system');
        Audit::log('data.tenant_db_dropped', "company:$cid", ['db' => $c['db_name'], 'deleted_at' => $c['deleted_at']], $cid);
        Tenant::dropDatabase($c);
        $db->q("UPDATE companies SET db_name=NULL, updated_at=NOW() WHERE id=?", [$cid]);
        foreach ($db->all("SELECT * FROM data_exports WHERE company_id=? AND file_path IS NOT NULL", [$cid]) as $e) { if (is_file($e['file_path'])) @unlink($e['file_path']); }
        $db->q("UPDATE data_exports SET status='expired', file_path=NULL WHERE company_id=? AND file_path IS NOT NULL", [$cid]);
        Log::info('tenant_purged', ['company' => $cid]);
        return ['purged' => $cid];
    }
}
