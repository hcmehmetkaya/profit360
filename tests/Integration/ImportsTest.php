<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;

/** Excel/CSV aktarım çerçevesi: yükleme → önizleme + önerilen eşleme → commit (kuyruk) → satır hataları; şablon indirme. */
final class ImportsTest extends MarketplaceTestCase
{
    private const ORDERS_CSV = "Sipariş No;Sipariş Tarihi;Stok Kodu;Barkod;Ürün Adı;Adet;Birim Fiyat;İndirim;KDV;Durum\n"
        . "A-001;15.10.2026 14:30;KUPA-001;8680000000011;Seramik kupa;2;149,90;20,00;20;Teslim edildi\n"
        . "A-001;15.10.2026 14:30;TABAK-002;8680000000028;Tabak;1;99,00;;20;İade edildi\n"
        . "A-002;16.10.2026;KUPA-001;8680000000011;Seramik kupa;1;149,90;;20;\n"
        . "A-003;16.10.2026;KUPA-001;8680000000011;Seramik kupa;abc;149,90;;20;\n";

    private function manualStore(array &$s): int
    {
        [$st, $j] = $this->call($s, 'POST', '/api/v1/stores', ['marketplace' => 'manual', 'name' => 'Web Sitesi']);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return (int)$j['store']['id'];
    }

    private function qv(int $cid, string $sql, array $p = []): mixed { return $this->inTenant($cid, fn($db) => $db->val($sql, $p)); }

    public function testOrdersUploadPreviewCommitAndReimport(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'imp@mk.test', 'Aktarım Firma')['company_id'];
        $sid = $this->manualStore($s);

        [$st, $up] = $this->upload($s, 'orders', 'siparisler.csv', "\xEF\xBB\xBF" . self::ORDERS_CSV, ['store_id' => (string)$sid]);
        $this->assertSame(200, $st, json_encode($up, JSON_UNESCAPED_UNICODE));
        $this->assertSame('Sipariş No', $up['columns'][0]);
        $this->assertCount(4, $up['preview']);
        $this->assertSame(4, $up['total_rows']);
        $m = $up['suggested_mapping'];
        $this->assertEquals(['order_number' => 0, 'order_date' => 1, 'sku' => 2, 'barcode' => 3, 'product_name' => 4, 'qty' => 5, 'unit_price' => 6, 'seller_discount' => 7, 'vat_pct' => 8, 'status' => 9],
            array_intersect_key($m, array_flip(['order_number', 'order_date', 'sku', 'barcode', 'product_name', 'qty', 'unit_price', 'seller_discount', 'vat_pct', 'status'])));
        $this->assertArrayNotHasKey('marketplace_discount', $m);
        $file = $this->qv($cid, "SELECT stored_name FROM imports WHERE id=?", [$up['id']]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.csv$/', $file, 'sunucuda rastgele ad');
        $this->assertSame(hash('sha256', "\xEF\xBB\xBF" . self::ORDERS_CSV), $this->qv($cid, "SELECT file_hash FROM imports WHERE id=?", [$up['id']]));

        // zorunlu alan eşlenmezse 422
        [$st, $e] = $this->call($s, 'POST', "/api/v1/imports/{$up['id']}/commit", ['mapping' => ['order_number' => 0]]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('mapping.qty', $e['error']['fields']);

        [$st, $j] = $this->call($s, 'POST', "/api/v1/imports/{$up['id']}/commit", ['mapping' => $m, 'options' => []]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThan(0, $j['job_id']);
        [$st] = $this->call($s, 'POST', "/api/v1/imports/{$up['id']}/commit", ['mapping' => $m]);
        $this->assertSame(409, $st, 'aynı aktarım iki kez işlenmez');
        $this->drainQueue();

        [$st, $imp] = $this->call($s, 'GET', "/api/v1/imports/{$up['id']}");
        $this->assertSame('done', $imp['status'], json_encode($imp, JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, $imp['stats']['created']);
        $this->assertSame(1, $imp['stats']['errors']);
        $this->assertSame([['row' => 5, 'field' => 'qty', 'message' => 'Tam sayı girin.']], $imp['errors']);
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM orders WHERE store_id=?", [$sid]));
        $a1 = $this->inTenant($cid, fn($db) => $db->one("SELECT * FROM orders WHERE order_number='A-001'"));
        $this->assertSame(['2026-10-15 14:30:00', 'PARTIALLY_RETURNED', 'import'], [$a1['order_date'], $a1['status'], $a1['source']]);
        $this->assertSame(14990, (int)$this->qv($cid, "SELECT unit_price FROM order_lines WHERE order_id=? AND sku='KUPA-001'", [$a1['id']]));
        $this->assertSame(2000, (int)$this->qv($cid, "SELECT seller_discount FROM order_lines WHERE order_id=? AND sku='KUPA-001'", [$a1['id']]));
        $this->assertSame(1, (int)$this->qv($cid, "SELECT returned_qty FROM order_lines WHERE order_id=? AND sku='TABAK-002'", [$a1['id']]));
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM products"));
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM order_profit WHERE is_current=1"));
        $this->assertSame(2, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]));

        // aynı dosya yeniden: mükerrer yok
        [$st, $up2] = $this->upload($s, 'orders', 'siparisler.csv', "\xEF\xBB\xBF" . self::ORDERS_CSV, ['store_id' => (string)$sid]);
        $this->assertSame($up['id'], $up2['duplicate_of']);
        $this->call($s, 'POST', "/api/v1/imports/{$up2['id']}/commit", ['mapping' => $up2['suggested_mapping']]);
        $this->drainQueue();
        [, $imp2] = $this->call($s, 'GET', "/api/v1/imports/{$up2['id']}");
        $this->assertSame([0, 3], [$imp2['stats']['created'], $imp2['stats']['updated'] + $imp2['stats']['skipped']]);
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM orders"));
        $this->assertSame(3, (int)$this->qv($cid, "SELECT COUNT(*) FROM order_lines"));
        $this->assertSame(2, (int)Database::platform()->val("SELECT value FROM usage_counters WHERE company_id=? AND metric='orders'", [$cid]));

        [$st, $list] = $this->call($s, 'GET', '/api/v1/imports');
        $this->assertSame(2, $list['meta']['total']);

        // finans hareketleri aktarımı: tanınmayan tür incelemeye, ödeme payouts'a
        $tx = "Tarih;Tür;Tutar;Sipariş No;Açıklama\n15.10.2026;Komisyon;-36,00;A-001;Satış komisyonu\n16.10.2026;Bilinmeyen gider;-5,00;A-001;?\n20.11.2026;Ödeme;250,00;;Hakediş\n";
        [$st, $t] = $this->upload($s, 'transactions', 'hareketler.csv', $tx);
        $this->assertSame(200, $st, json_encode($t, JSON_UNESCAPED_UNICODE));
        $this->assertEquals(['tx_date' => 0, 'type' => 1, 'amount' => 2, 'order_number' => 3, 'description' => 4], array_intersect_key($t['suggested_mapping'], array_flip(['tx_date', 'type', 'amount', 'order_number', 'description'])));
        [$st] = $this->call($s, 'POST', "/api/v1/imports/{$t['id']}/commit", ['mapping' => $t['suggested_mapping'], 'options' => ['store_id' => $sid]]);
        $this->assertSame(200, $st);
        $this->drainQueue();
        $this->assertSame(3, (int)$this->qv($cid, "SELECT COUNT(*) FROM fin_transactions"));
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM fin_transactions WHERE order_id=?", [$a1['id']]));
        $this->assertSame('OTHER_DEDUCTION', $this->qv($cid, "SELECT type FROM fin_transactions WHERE needs_review=1"));
        $this->assertSame(25000, (int)$this->qv($cid, "SELECT amount FROM payouts"));
    }

    public function testUploadValidationAndTemplates(): void
    {
        $s = $this->browser();
        $this->register($s, 'imp2@mk.test', 'Aktarım 2');
        [$st, $e] = $this->upload($s, 'orders', 'kotu.csv', "MZ\x90\x00binary");
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('file', $e['error']['fields']);
        [$st] = $this->upload($s, 'orders', 'kotu.exe', "a;b\n1;2\n");
        $this->assertSame(422, $st);
        [$st] = $this->upload($s, 'orders', 'sahte.xlsx', "a;b\n1;2\n");
        $this->assertSame(422, $st, 'uzantı ile içerik uyuşmalı');
        [$st] = $this->upload($s, 'bilinmeyen', 'x.csv', "a;b\n1;2\n");
        $this->assertSame(404, $st);
        [$st, $e] = $this->upload($s, 'orders', 'bos.csv', "Sipariş No;Adet\n");
        $this->assertSame(422, $st);

        [$st, $csv] = $this->call($s, 'GET', '/api/v1/imports/templates/orders', ['format' => 'csv']);
        $this->assertSame(200, $st);
        $this->assertStringStartsWith("\xEF\xBB\xBF\"Sipariş no *\";\"Sipariş tarihi *\"", $csv['raw']);
        [$st, $x] = $this->call($s, 'GET', '/api/v1/imports/templates/transactions', ['format' => 'xlsx']);
        $this->assertSame(200, $st);
        $this->assertStringStartsWith('PK', $x['raw']);
        // şablon geri yüklenince alanlar otomatik eşleşir
        [$st, $up] = $this->upload($s, 'transactions', 'sablon.xlsx', $x['raw']);
        $this->assertSame(200, $st, json_encode($up, JSON_UNESCAPED_UNICODE));
        $this->assertCount(12, $up['suggested_mapping']);
        [$st] = $this->call($s, 'GET', '/api/v1/imports/templates/nope');
        $this->assertSame(404, $st);
    }

    /** V0.8.2: eksik maliyet şablonu → doldur → aynı içe aktarmayla yükle → eski siparişler "Eksik verili"den çıkar. */
    public function testMissingCostTemplateRoundTrip(): void
    {
        $s = $this->browser();
        $cid = $this->register($s, 'eksikmaliyet@mk.test', 'Eksik Maliyet')['company_id'];
        $sid = $this->manualStore($s);
        [, $up] = $this->upload($s, 'orders', 'siparisler.csv', "\xEF\xBB\xBF" . self::ORDERS_CSV, ['store_id' => (string)$sid]);
        $this->call($s, 'POST', "/api/v1/imports/{$up['id']}/commit", ['mapping' => $up['suggested_mapping']]);
        $this->drainQueue();
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM order_profit WHERE is_current=1 AND missing LIKE '%cost:%'"));

        [$st, $csv] = $this->call($s, 'GET', '/api/v1/costs/missing/template', ['format' => 'csv']);
        $this->assertSame(200, $st);
        $lines = array_values(array_filter(preg_split('/\r?\n/', ltrim($csv['raw'], "\xEF\xBB\xBF"))));
        $head = str_getcsv($lines[0], ';');
        $this->assertSame(['Stok kodu (SKU)', 'Barkod', 'Birim maliyet (KDV hariç)'], array_slice($head, 0, 3));
        $this->assertContains('BİLGİ: Kâra giremeyen net satış', $head);
        $this->assertCount(3, $lines, 'başlık + maliyeti eksik 2 ürün');
        // doldur: birim maliyet sütunu
        $out = [$lines[0]];
        foreach (array_slice($lines, 1) as $l) { $r = str_getcsv($l, ';'); $r[2] = '40,00'; $out[] = implode(';', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', $r)); }
        [$st, $cu] = $this->upload($s, 'costs', 'eksik-maliyetler.csv', "\xEF\xBB\xBF" . implode("\n", $out));
        $this->assertSame(200, $st, json_encode($cu, JSON_UNESCAPED_UNICODE));
        $m = $cu['suggested_mapping'];
        $this->assertSame([0, 1, 2], [$m['sku'], $m['barcode'], $m['total']]);
        foreach ($m as $field => $col) $this->assertStringNotContainsString('BİLGİ', $cu['columns'][$col], "bilgi sütunu ($field) içe aktarılmamalı");
        $this->call($s, 'POST', "/api/v1/imports/{$cu['id']}/commit", ['mapping' => $m]);
        $this->drainQueue();
        [, $imp] = $this->call($s, 'GET', "/api/v1/imports/{$cu['id']}");
        $this->assertSame([2, 0], [$imp['stats']['created'], $imp['stats']['errors']], json_encode($imp, JSON_UNESCAPED_UNICODE));
        // ilk maliyet tüm geçmişe uygulanır: siparişler yeniden hesaplanır, eksik listesinde maliyet kalmaz (bu test mağazasında komisyon/kargo kuralı yok; o eksikler ayrı)
        $this->assertSame(0, (int)$this->qv($cid, "SELECT COUNT(*) FROM order_profit WHERE is_current=1 AND missing LIKE '%cost:%'"));
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM order_profit WHERE is_current=1 AND calc_version=2"));
        $this->assertSame(2, (int)$this->qv($cid, "SELECT COUNT(*) FROM cost_versions WHERE valid_from='2000-01-01 00:00:00'"));
        [, $after] = $this->call($s, 'GET', '/api/v1/costs/missing/template', ['format' => 'csv']);
        $this->assertCount(1, array_values(array_filter(preg_split('/\r?\n/', ltrim($after['raw'], "\xEF\xBB\xBF")))), 'yalnız başlık kalır');
    }
}
