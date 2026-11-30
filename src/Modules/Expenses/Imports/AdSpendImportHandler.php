<?php
declare(strict_types=1);

namespace Profit360\Modules\Expenses\Imports;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Core\Spreadsheet;
use Profit360\Modules\Catalog\ProductService;
use Profit360\Modules\Expenses\ExpenseService;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;

/**
 * Reklam harcaması aktarımı. "Kayıt no" (external_id) verilirse tekrar aktarımda mükerrer oluşmaz, tutar güncellenir.
 * Etkilenen (mağaza, gün) çiftleri en sonda bir kez yeniden hesaplanmak üzere kuyruğa konur.
 */
final class AdSpendImportHandler implements ImportHandler
{
    public function kind(): string { return 'ad_spends'; }
    public function label(): string { return 'Reklam harcamaları'; }
    public function permission(): string { return 'expenses.manage'; }
    public function feature(): ?string { return 'expenses'; }

    public function fields(): array
    {
        return [
            'spend_date' => ['label' => 'Tarih', 'required' => true, 'type' => 'date', 'synonyms' => ['tarih', 'harcama tarihi', 'gün', 'date', 'day']],
            'amount' => ['label' => 'Harcama (KDV hariç)', 'required' => true, 'type' => 'money', 'synonyms' => ['tutar', 'harcama', 'harcanan', 'maliyet', 'reklam harcaması', 'spend', 'amount', 'cost']],
            'store' => ['label' => 'Mağaza', 'required' => false, 'type' => 'text', 'synonyms' => ['mağaza', 'magaza', 'store']],
            'sku' => ['label' => 'Stok kodu (SKU)', 'required' => false, 'type' => 'text', 'synonyms' => ['sku', 'stok kodu', 'ürün kodu', 'model kodu']],
            'barcode' => ['label' => 'Barkod', 'required' => false, 'type' => 'text', 'synonyms' => ['barkod', 'barcode', 'ean']],
            'channel' => ['label' => 'Kanal', 'required' => false, 'type' => 'text', 'synonyms' => ['kanal', 'platform', 'channel']],
            'external_id' => ['label' => 'Kayıt no', 'required' => false, 'type' => 'text', 'synonyms' => ['kayıt no', 'kampanya id', 'id', 'external id']],
            'note' => ['label' => 'Not', 'required' => false, 'type' => 'text', 'synonyms' => ['not', 'açıklama', 'kampanya', 'kampanya adı', 'note']],
        ];
    }

    public function sampleRows(): array
    {
        return [['spend_date' => '15.11.2026', 'amount' => '250,00', 'store' => 'Trendyol Mağazam', 'sku' => '', 'barcode' => '', 'channel' => 'marketplace', 'external_id' => '', 'note' => 'Ürün reklamı']];
    }

    private const CHANNEL_SYN = ['pazaryeri' => 'marketplace', 'marketplace' => 'marketplace', 'trendyol' => 'marketplace', 'hepsiburada' => 'marketplace',
        'google' => 'google', 'google ads' => 'google', 'meta' => 'meta', 'facebook' => 'meta', 'instagram' => 'meta', 'diğer' => 'other', 'other' => 'other'];

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $db = Database::tenant();
        $stores = StoreLookup::map();
        $source = ($options['source'] ?? $ctx->source) === 'kobifix' ? 'api' : 'import';
        $pairs = [];
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            $date = Spreadsheet::date((string)($r['spend_date'] ?? ''));
            if (!$date) { $ctx->error($rowNo, 'spend_date', 'Geçerli bir tarih girin (GG.AA.YYYY).'); continue; }
            try { $amount = Money::parse((string)($r['amount'] ?? '')); } catch (\InvalidArgumentException) { $amount = null; }
            if ($amount === null || $amount <= 0) { $ctx->error($rowNo, 'amount', 'Tutar sıfırdan büyük olmalı.'); continue; }
            $storeId = null;
            if (trim((string)($r['store'] ?? '')) !== '') {
                if (($storeId = StoreLookup::find($stores, (string)$r['store'])) === null) { $ctx->error($rowNo, 'store', 'Mağaza bulunamadı.'); continue; }
            } elseif (!empty($options['store_id'])) {
                if (($storeId = StoreLookup::find($stores, (string)$options['store_id'])) === null) { $ctx->error($rowNo, 'store', 'Mağaza bulunamadı.'); continue; }
            }
            $pid = null; $sku = trim((string)($r['sku'] ?? '')); $bc = trim((string)($r['barcode'] ?? ''));
            if ($sku !== '' || $bc !== '') {
                $amb = false; $pid = ProductService::match($sku ?: null, $bc ?: null, $amb);
                if (!$pid) { $ctx->error($rowNo, $sku !== '' ? 'sku' : 'barcode', $amb ? 'Barkod birden fazla ürüne ait.' : 'Ürün bulunamadı.'); continue; }
            }
            $ch = trim(mb_strtolower((string)($r['channel'] ?? '')));
            $channel = $ch === '' ? 'marketplace' : (self::CHANNEL_SYN[$ch] ?? null);
            if ($channel === null) { $ctx->error($rowNo, 'channel', 'Kanal: pazaryeri, google, meta ya da diğer.'); continue; }
            $ext = trim((string)($r['external_id'] ?? '')); $ext = $ext === '' ? null : mb_substr($ext, 0, 120);
            $note = trim((string)($r['note'] ?? '')); $note = $note === '' ? null : mb_substr($note, 0, 300);
            try {
                if ($ext !== null && ($old = $db->one("SELECT * FROM ad_spends WHERE source=? AND external_id=?", [$source, $ext]))) {
                    $db->update('ad_spends', ['store_id' => $storeId, 'product_id' => $pid, 'spend_date' => $date, 'amount' => $amount, 'channel' => $channel, 'note' => $note], 'id=?', [$old['id']]);
                    $pairs[] = [$old['store_id'], $old['spend_date']];
                    $ctx->updated();
                } else {
                    $db->insert('ad_spends', ['store_id' => $storeId, 'product_id' => $pid, 'spend_date' => $date, 'amount' => $amount, 'channel' => $channel, 'source' => $source,
                        'external_id' => $ext, 'note' => $note, 'created_at' => date('Y-m-d H:i:s')]);
                    $ctx->created();
                }
                $pairs[] = [$storeId, $date];
            } catch (HttpError $e) {
                $ctx->error($rowNo, 'amount', $e->getMessage());
            }
        }
        ExpenseService::queueAdRecalc($pairs);
    }
}
