<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Auth\Permissions;
use Profit360\Core\Db\Db;
use Profit360\Core\Db\Database;
use Profit360\Modules\Catalog\CostService;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportRegistry;

/** Catalog ve Expenses aktarım işleyicileri — ImportContext ile doğrudan (dosya ayrıştırma Imports modülünde). */
final class ImportHandlersTest extends ApiTestCase
{
    use SeedsCommerce;

    public function testHandlersAreRegisteredWithTurkishSynonyms(): void
    {
        foreach (['costs', 'products', 'expenses', 'ad_spends'] as $k) $this->assertNotNull(ImportRegistry::get($k), $k);
        $costs = ImportRegistry::get('costs');
        $this->assertSame('costs.manage', $costs->permission());
        $this->assertContains('stok kodu', $costs->fields()['sku']['synonyms']);
        $this->assertContains('barkod', $costs->fields()['barcode']['synonyms']);
        $this->assertContains('maliyet', $costs->fields()['total']['synonyms']);
        $this->assertContains('ürün adı', ImportRegistry::get('products')->fields()['name']['synonyms']);
        $this->assertNotEmpty(ImportRegistry::get('expenses')->sampleRows());
    }

    public function testProductAndCostImports(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'imp1@test.test', 'Aktarım 1');
        $uid = $c['user_id'];
        $this->inTenant($c['company_id'], function (Db $db) use ($uid) {
            $owner = Permissions::forRole('owner');
            // ürünler: yeni + maliyet (ilk maliyet → 2000-01-01), barkodla eşleşip güncelleme, hatalar
            $ctx = new ImportContext($uid, null, 'import', $owner);
            ImportRegistry::get('products')->process([
                2 => ['sku' => 'IMP-1', 'barcode' => '8691', 'name' => 'Aktarım Ürün 1', 'brand' => 'Marka', 'vat_pct' => '%10', 'is_manufactured' => 'evet', 'cost' => '12,50'],
                3 => ['sku' => '', 'barcode' => '', 'name' => 'Kimliksiz'],
                4 => ['sku' => 'IMP-2', 'barcode' => '8692', 'name' => ''],
                5 => ['sku' => 'IMP-3', 'barcode' => '8693', 'name' => 'Aktarım Ürün 3', 'cost' => 'abc'],
            ], [], $ctx);
            $this->assertSame(1, $ctx->stats['created']);
            $this->assertSame(3, $ctx->stats['errors']);
            $this->assertSame([3, 4, 5], array_column($ctx->errors, 'row'));
            $this->assertSame(['sku', 'name', 'cost'], array_column($ctx->errors, 'field'));
            $p = $db->one("SELECT * FROM products WHERE sku='IMP-1'");
            $this->assertSame(1000, (int)$p['vat_bp']);
            $this->assertSame(1, (int)$p['is_manufactured']);
            $this->assertSame(1250, (int)$p['current_cost']);
            $this->assertSame(CostService::INITIAL_VALID_FROM, $db->val("SELECT valid_from FROM cost_versions WHERE product_id=?", [$p['id']]));

            $ctx = new ImportContext($uid, null, 'import', $owner);
            ImportRegistry::get('products')->process([2 => ['sku' => '', 'barcode' => '8691', 'name' => 'Yeni Ad', 'category' => 'Kategori X']], [], $ctx);
            $this->assertSame(1, $ctx->stats['updated']);
            $this->assertSame('Yeni Ad', $db->val("SELECT name FROM products WHERE id=?", [$p['id']]));
            $this->assertSame('Marka', $db->val("SELECT brand FROM products WHERE id=?", [$p['id']]), 'boş hücre mevcut değeri silmez');

            // maliyetler
            $this->seedProduct($db, 'C-1', null, ['barcode' => '8000001']);
            $this->seedProduct($db, 'C-2', 1000, ['barcode' => '8000002']);
            $this->seedProduct($db, 'C-3', 1000, ['barcode' => '8000003']);
            $retro = date('d.m.Y', strtotime('-20 days'));
            $operator = Permissions::forRole('operator');   // costs.retroactive YOK
            $ctx = new ImportContext($uid, 77, 'import', $operator);
            ImportRegistry::get('costs')->process([
                2 => ['sku' => 'C-1', 'total' => '25,00'],
                3 => ['sku' => '', 'barcode' => '8000002', 'purchase' => '10', 'packaging' => '1,5', 'total' => '11,50'],
                4 => ['sku' => 'YOK', 'total' => '1'],
                5 => ['sku' => 'C-3', 'total' => '9', 'valid_from' => $retro, 'reason' => 'Düzeltme'],
                6 => ['sku' => 'C-3', 'raw_material' => '5'],
                7 => ['sku' => 'C-3', 'purchase' => '5', 'total' => '6'],
                8 => ['sku' => 'C-3', 'total' => '-1'],
            ], [], $ctx);
            $this->assertSame(2, $ctx->stats['created']);
            $this->assertSame(5, $ctx->stats['errors']);
            $err = array_column($ctx->errors, null, 'row');
            $this->assertStringContainsString('Ürün bulunamadı', $err[4]['message']);
            $this->assertStringContainsString('Geçmişe dönük', $err[5]['message']);
            $this->assertStringContainsString('paketinizde', $err[6]['message']);   // deneme = PRO: üretim maliyeti yok
            $this->assertSame('total', $err[7]['field']);
            $this->assertSame('total', $err[8]['field']);
            $v = $db->one("SELECT * FROM cost_versions WHERE product_id=(SELECT id FROM products WHERE sku='C-1')");
            $this->assertSame(CostService::INITIAL_VALID_FROM, $v['valid_from']);
            $this->assertSame('import', $v['source']);
            $this->assertSame(77, (int)$v['import_id']);
            $this->assertSame(1150, (int)$db->val("SELECT current_cost FROM products WHERE sku='C-2'"));

            // yetkili (finans) + seçenek olarak gerekçe/tarih, KOBIFIX kaynağı
            $ctx = new ImportContext($uid, null, 'kobifix', Permissions::forRole('finance'));
            ImportRegistry::get('costs')->process([2 => ['sku' => 'C-3', 'total' => '9']], ['cost_valid_from' => date('Y-m-d', strtotime('-20 days')), 'reason' => 'KOBIFIX360 maliyet düzeltmesi'], $ctx);
            $this->assertSame(1, $ctx->stats['created'], json_encode($ctx->errors, JSON_UNESCAPED_UNICODE));
            $v = $db->one("SELECT * FROM cost_versions WHERE product_id=(SELECT id FROM products WHERE sku='C-3') ORDER BY id DESC LIMIT 1");
            $this->assertSame('kobifix', $v['source']);
            $this->assertSame(1, (int)$v['is_correction']);
            $this->assertSame('KOBIFIX360 maliyet düzeltmesi', $v['reason']);
        });
        // düzeltme yeniden hesap işi kuyrukta
        $this->assertGreaterThan(0, (int)Database::platform()->val("SELECT COUNT(*) FROM jobs WHERE company_id=? AND type='profit.recalculate_product' AND status='queued'", [$c['company_id']]));
    }

    public function testExpenseAndAdSpendImports(): void
    {
        $s = $this->browser();
        $c = $this->register($s, 'imp2@test.test', 'Aktarım 2');
        $this->inTenant($c['company_id'], function (Db $db) use ($c) {
            $sid = $this->seedStore($db, ['name' => 'Trendyol Mağazam']);
            $this->seedProduct($db, 'ADP', 1000);
            $ctx = new ImportContext($c['user_id'], null, 'import', Permissions::forRole('owner'));
            ImportRegistry::get('expenses')->process([
                2 => ['expense_date' => '01.11.2026', 'category' => 'kira', 'description' => 'Depo kirası', 'amount' => '15.000,00', 'vat_pct' => '20', 'store' => ''],
                3 => ['expense_date' => '01.11.2026', 'category' => 'Uzay', 'description' => 'x', 'amount' => '1'],
                4 => ['expense_date' => '31.02.2026', 'category' => 'Kira', 'description' => 'x', 'amount' => '1'],
                5 => ['expense_date' => '2026-11-02', 'category' => 'Personel', 'description' => 'Maaş', 'amount' => '0', 'store' => 'Trendyol Mağazam'],
                6 => ['expense_date' => '2026-11-02', 'category' => 'Personel', 'description' => 'Maaş', 'amount' => '100', 'store' => 'Yok Mağaza'],
            ], [], $ctx);
            $this->assertSame(1, $ctx->stats['created']);
            $this->assertSame(['category', 'expense_date', 'amount', 'store'], array_column($ctx->errors, 'field'));
            $this->assertSame(1500000, (int)$db->val("SELECT amount FROM expenses WHERE description='Depo kirası'"));
            $this->assertSame(2000, (int)$db->val("SELECT vat_bp FROM expenses WHERE description='Depo kirası'"));

            $rows = [2 => ['spend_date' => '15.11.2026', 'amount' => '250,00', 'store' => 'Trendyol Mağazam', 'sku' => 'ADP', 'channel' => 'Trendyol', 'external_id' => 'KMP-1'],
                3 => ['spend_date' => '15.11.2026', 'amount' => '40', 'channel' => 'facebook'],
                4 => ['spend_date' => '15.11.2026', 'amount' => '40', 'channel' => 'radyo'],
                5 => ['spend_date' => '15.11.2026', 'amount' => '40', 'sku' => 'YOK']];
            $ctx = new ImportContext($c['user_id'], null, 'import', []);
            ImportRegistry::get('ad_spends')->process($rows, [], $ctx);
            $this->assertSame(2, $ctx->stats['created']);
            $this->assertSame(['channel', 'sku'], array_column($ctx->errors, 'field'));
            $a = $db->one("SELECT * FROM ad_spends WHERE external_id='KMP-1'");
            $this->assertSame(25000, (int)$a['amount']);
            $this->assertSame($sid, (int)$a['store_id']);
            $this->assertSame('marketplace', $a['channel']);
            $this->assertSame('meta', $db->val("SELECT channel FROM ad_spends WHERE amount=4000"));
            // aynı kayıt no ile tekrar aktarım: güncelleme, mükerrer yok
            $ctx = new ImportContext($c['user_id'], null, 'import', []);
            ImportRegistry::get('ad_spends')->process([2 => ['spend_date' => '15.11.2026', 'amount' => '300', 'store' => (string)$sid, 'external_id' => 'KMP-1']], [], $ctx);
            $this->assertSame(1, $ctx->stats['updated']);
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM ad_spends WHERE external_id='KMP-1'"));
            $this->assertSame(30000, (int)$db->val("SELECT amount FROM ad_spends WHERE external_id='KMP-1'"));
        });
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM jobs WHERE company_id=? AND type='profit.recalculate_range' AND status='queued'", [$c['company_id']]));
    }
}
