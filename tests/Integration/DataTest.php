<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;
use Profit360\Core\Security\Crypto;
use Profit360\Modules\Data\DataService;

/** KVKK: tam dışa aktarma (sırsız), firma silme (birebir ad onayı, 30 gün sonra veritabanı kaldırma). */
final class DataTest extends ApiTestCase
{
    use CommercialHelpers;

    public function testDeleteCompanyRequiresExactNameAndSchedulesPurge(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'owner@kvkk-del.test', 'Silinecek Firma A.Ş.');
        $cid = $j['company_id'];
        $dbName = Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$cid]);

        // yönetici (admin) rolü silemez
        [, $inv] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'adm@kvkk-del.test', 'role' => 'admin']);
        $a = $this->browser();
        $this->call($a, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'Yönetici', 'password' => 'GucluSifre456']);
        [$st] = $this->call($a, 'POST', '/api/v1/data/delete-company', ['confirm_name' => 'Silinecek Firma A.Ş.']);
        $this->assertSame(403, $st);

        foreach (['', 'silinecek firma a.ş.', 'Silinecek Firma', 'Silinecek Firma A.Ş.x'] as $wrong) {
            [$st, $e] = $this->call($o, 'POST', '/api/v1/data/delete-company', ['confirm_name' => $wrong]);
            $this->assertSame(422, $st, "'$wrong' kabul edilmemeli");
            $this->assertArrayHasKey('confirm_name', $e['error']['fields']);
        }
        $this->assertSame('active', Database::platform()->val("SELECT status FROM companies WHERE id=?", [$cid]));

        [$st, $r] = $this->call($o, 'POST', '/api/v1/data/delete-company', ['confirm_name' => 'Silinecek Firma A.Ş.']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $c = Database::platform()->one("SELECT * FROM companies WHERE id=?", [$cid]);
        $this->assertSame('deleted', $c['status']);
        $this->assertNotNull($c['deleted_at']);
        $this->assertSame(2, (int)Database::platform()->val("SELECT COUNT(*) FROM memberships WHERE company_id=?", [$cid]), 'üyelikler denetim için kalır');
        $this->assertSame('expired', $this->sub($cid)['status']);
        // firma artık erişilemez
        [$st] = $this->call($o, 'GET', '/api/v1/company');
        $this->assertSame(409, $st);
        [$st] = $this->call($a, 'GET', '/api/v1/company');
        $this->assertSame(409, $st);
        // 30 gün sonrası için iş kuyrukta
        $job = Database::platform()->one("SELECT * FROM jobs WHERE type='data.purge_company' AND status='queued' AND JSON_EXTRACT(payload, '$.company_id')=?", [$cid]);
        $this->assertNotNull($job);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime((string)$job['run_at']), 300);
        $this->assertNull($job['company_id']);

        // süre dolmadan kaldırma yapılmaz; veritabanı duruyor
        $this->assertSame(['skipped' => 'not_due'], DataService::purgeCompany($cid));
        $this->assertNotEmpty(Database::server()->query("SHOW DATABASES LIKE '$dbName'")->fetchAll());

        // 30 gün geçmiş gibi: kaldırılır, denetim kaydı önce yazılır
        Database::platform()->q("UPDATE companies SET deleted_at=DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE id=?", [$cid]);
        Database::platform()->q("UPDATE jobs SET run_at=NOW() WHERE id=?", [$job['id']]);
        $this->drainQueue();
        $this->assertSame('done', Database::platform()->val("SELECT status FROM jobs WHERE id=?", [$job['id']]));
        $this->assertEmpty(Database::server()->query("SHOW DATABASES LIKE '$dbName'")->fetchAll(), 'firma veritabanı kaldırıldı');
        $this->assertNull(Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$cid]));
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM audit_log WHERE action='data.tenant_db_dropped' AND company_id=?", [$cid]));
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM audit_log WHERE action='data.company_deleted' AND company_id=?", [$cid]));
    }

    public function testRestoreWithin30DaysCancelsPurge(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'owner@kvkk-restore.test', 'Geri Al');
        $this->call($o, 'POST', '/api/v1/data/delete-company', ['confirm_name' => 'Geri Al']);
        $sa = $this->superadmin('sa@kvkk-restore.test');
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/companies/' . $j['company_id'] . '/restore', ['reason' => 'Yanlışlıkla silindi']);
        $this->assertSame(200, $st);
        Database::platform()->q("UPDATE jobs SET run_at=NOW() WHERE type='data.purge_company'");
        $this->drainQueue();
        $this->assertNotNull(Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$j['company_id']]), 'geri alınan firma kaldırılmaz');
        $this->assertSame('active', Database::platform()->val("SELECT status FROM companies WHERE id=?", [$j['company_id']]));
    }

    public function testFullExportExcludesSecretsAndExpires(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'owner@kvkk-exp.test', 'Dışa Aktar');
        $cid = $j['company_id'];
        $this->inTenant($cid, function ($db) {
            $db->insert('stores', ['marketplace' => 'trendyol', 'name' => 'TY Mağaza', 'credentials_enc' => Crypto::encryptJson(['api_secret' => 'COK-GIZLI-SIR']), 'credentials_hint' => 'abcd••••wxyz',
                'status' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            $db->insert('products', ['sku' => 'EXP-1', 'name' => 'Dışa aktarılan ürün', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        });
        [$st, $r] = $this->call($o, 'POST', '/api/v1/data/export');
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('queued', $r['status']);
        [$st] = $this->call($o, 'POST', '/api/v1/data/export');
        $this->assertSame(409, $st, 'devam eden dışa aktarma');
        $this->drainQueue();
        [$st, $e] = $this->call($o, 'GET', '/api/v1/data/exports/' . $r['export_id']);
        $this->assertSame('done', $e['status'], json_encode($e, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($e['download_url']);
        $this->assertEqualsWithDelta(time() + 86400, strtotime((string)$e['expires_at']), 120);

        $path = Database::platform()->val("SELECT file_path FROM data_exports WHERE id=?", [$r['export_id']]);
        $zip = new \ZipArchive(); $this->assertTrue($zip->open($path) === true);
        $names = []; for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
        foreach (['firma/stores.csv', 'firma/products.csv', 'firma/orders.csv', 'firma/order_profit.csv', 'hesap/firma.csv', 'hesap/kullanicilar.csv', 'hesap/odemeler.csv', 'BENIOKU.txt'] as $n) $this->assertContains($n, $names, $n);
        $this->assertNotContains('firma/schema_migrations.csv', $names);
        $stores = $zip->getFromName('firma/stores.csv');
        $this->assertStringContainsString('TY Mağaza', $stores);
        $this->assertStringNotContainsString('credentials', $stores);
        $all = ''; for ($i = 0; $i < $zip->numFiles; $i++) $all .= $zip->getFromIndex($i);
        $this->assertStringNotContainsString('v1:', $all, 'şifreli veri yok');
        $this->assertStringNotContainsString('COK-GIZLI-SIR', $all);
        $this->assertStringNotContainsString('password_hash', $all);
        $this->assertStringContainsString('EXP-1', $zip->getFromName('firma/products.csv'));
        $zip->close();

        // indirme (yalnız sahibi; başka firma göremez)
        Database::platform()->q("UPDATE data_exports SET created_at=created_at WHERE id=?", [$r['export_id']]);
        $x = $this->browser(); $this->register($x, 'other@kvkk-exp.test', 'Başka');
        [$st] = $this->call($x, 'GET', '/api/v1/data/exports/' . $r['export_id'] . '/download');
        $this->assertSame(404, $st);

        // 24 saat sonra: bağlantı geçersiz, dosya temizlenir
        Database::platform()->q("UPDATE data_exports SET expires_at=DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id=?", [$r['export_id']]);
        [$st] = $this->call($o, 'GET', '/api/v1/data/exports/' . $r['export_id'] . '/download');
        $this->assertSame(410, $st);
        $this->assertSame(1, DataService::cleanupExports($cid));
        $this->assertFileDoesNotExist($path);
    }
}
