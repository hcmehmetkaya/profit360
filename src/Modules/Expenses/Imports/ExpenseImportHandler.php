<?php
declare(strict_types=1);

namespace Profit360\Modules\Expenses\Imports;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Spreadsheet;
use Profit360\Modules\Expenses\ExpenseService;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;

/** Genel gider aktarımı. Kategori adı mevcut kategorilerle (büyük/küçük harf duyarsız) eşleşir; mağaza adı ya da kimliği opsiyonel. */
final class ExpenseImportHandler implements ImportHandler
{
    public function kind(): string { return 'expenses'; }
    public function label(): string { return 'Genel giderler'; }
    public function permission(): string { return 'expenses.manage'; }
    public function feature(): ?string { return 'expenses'; }

    public function fields(): array
    {
        return [
            'expense_date' => ['label' => 'Tarih', 'required' => true, 'type' => 'date', 'synonyms' => ['tarih', 'gider tarihi', 'fatura tarihi', 'date']],
            'category' => ['label' => 'Kategori', 'required' => true, 'type' => 'text', 'synonyms' => ['kategori', 'gider kategorisi', 'gider türü', 'tür', 'category']],
            'description' => ['label' => 'Açıklama', 'required' => true, 'type' => 'text', 'synonyms' => ['açıklama', 'aciklama', 'gider', 'not', 'description']],
            'amount' => ['label' => 'Tutar (KDV hariç)', 'required' => true, 'type' => 'money', 'synonyms' => ['tutar', 'tutar (kdv hariç)', 'kdv hariç tutar', 'matrah', 'amount']],
            'vat_pct' => ['label' => 'KDV oranı (%)', 'required' => false, 'type' => 'pct', 'synonyms' => ['kdv', 'kdv oranı', 'kdv %', 'vat']],
            'store' => ['label' => 'Mağaza', 'required' => false, 'type' => 'text', 'synonyms' => ['mağaza', 'magaza', 'store']],
        ];
    }

    public function sampleRows(): array
    {
        return [['expense_date' => '01.11.2026', 'category' => 'Kira', 'description' => 'Depo kirası Kasım', 'amount' => '15.000,00', 'vat_pct' => '20', 'store' => '']];
    }

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $db = Database::tenant();
        $cats = [];
        foreach ($db->all("SELECT id, name FROM expense_categories WHERE active=1") as $c) $cats[mb_strtolower($c['name'])] = (int)$c['id'];
        $stores = StoreLookup::map();
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            $cat = mb_strtolower(trim((string)($r['category'] ?? '')));
            if ($cat === '' || !isset($cats[$cat])) { $ctx->error($rowNo, 'category', 'Kategori bulunamadı: ' . trim((string)($r['category'] ?? '')) . '. Geçerli kategoriler: ' . implode(', ', array_keys($cats))); continue; }
            $date = Spreadsheet::date((string)($r['expense_date'] ?? ''));
            if (!$date) { $ctx->error($rowNo, 'expense_date', 'Geçerli bir tarih girin (GG.AA.YYYY).'); continue; }
            $storeId = null;
            if (trim((string)($r['store'] ?? '')) !== '') {
                $storeId = StoreLookup::find($stores, (string)$r['store']);
                if ($storeId === null) { $ctx->error($rowNo, 'store', 'Mağaza bulunamadı.'); continue; }
            } elseif (!empty($options['store_id'])) $storeId = (int)$options['store_id'];
            try {
                ExpenseService::create(['category_id' => $cats[$cat], 'description' => (string)($r['description'] ?? ''), 'expense_date' => $date,
                    'amount' => (string)($r['amount'] ?? ''), 'vat_pct' => str_replace('%', '', (string)($r['vat_pct'] ?? '')), 'store_id' => $storeId], $ctx->userId);
                $ctx->created();
            } catch (HttpError $e) {
                $ctx->error($rowNo, $e->fields ? (string)array_key_first($e->fields) : 'amount', $e->fields ? (string)array_values($e->fields)[0] : $e->getMessage());
            }
        }
    }
}
