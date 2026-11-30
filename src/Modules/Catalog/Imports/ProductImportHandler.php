<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog\Imports;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Catalog\CostService;
use Profit360\Modules\Catalog\ProductService;
use Profit360\Modules\Catalog\Support\Input;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;

/**
 * Ürün listesi aktarımı. Eşleşme: (kobifix kaynağında) kobifix_product_id → SKU → barkod. Eşleşen ürünün yalnız dolu alanları güncellenir.
 * İsteğe bağlı "maliyet" sütunu: ürünün hiç maliyeti yoksa ilk maliyet olarak (tüm geçmişe) yazılır; varsa yok sayılmaz → yeni sürüm (bugünden) olur.
 */
final class ProductImportHandler implements ImportHandler
{
    public function kind(): string { return 'products'; }
    public function label(): string { return 'Ürün listesi'; }
    public function permission(): string { return 'costs.manage'; }
    public function feature(): ?string { return 'products'; }

    public function fields(): array
    {
        return [
            'sku' => ['label' => 'Stok kodu (SKU)', 'required' => false, 'type' => 'text', 'synonyms' => ['sku', 'stok kodu', 'stok kodu (sku)', 'satıcı stok kodu', 'ürün kodu', 'model kodu', 'stockcode', 'merchant sku']],
            'barcode' => ['label' => 'Barkod', 'required' => false, 'type' => 'text', 'synonyms' => ['barkod', 'barcode', 'ean', 'gtin', 'ürün barkodu']],
            'name' => ['label' => 'Ürün adı', 'required' => true, 'type' => 'text', 'synonyms' => ['ürün adı', 'ürün ismi', 'ad', 'adı', 'ürün', 'başlık', 'name', 'title', 'product name']],
            'brand' => ['label' => 'Marka', 'required' => false, 'type' => 'text', 'synonyms' => ['marka', 'brand']],
            'category' => ['label' => 'Kategori', 'required' => false, 'type' => 'text', 'synonyms' => ['kategori', 'kategori adı', 'category']],
            'vat_pct' => ['label' => 'KDV oranı (%)', 'required' => false, 'type' => 'pct', 'synonyms' => ['kdv', 'kdv oranı', 'kdv %', 'kdv (%)', 'vat', 'vat rate']],
            'is_manufactured' => ['label' => 'Kendi üretimi mi?', 'required' => false, 'type' => 'bool', 'synonyms' => ['üretim', 'üretilen', 'imalat', 'kendi üretimi', 'üretici']],
            'desi' => ['label' => 'Desi', 'required' => false, 'type' => 'text', 'synonyms' => ['desi', 'hacim (desi)']],
            'cost' => ['label' => 'Birim maliyet (KDV hariç)', 'required' => false, 'type' => 'money', 'synonyms' => ['maliyet', 'birim maliyet', 'maliyet (kdv hariç)', 'alış fiyatı', 'cost']],
            'kobifix_product_id' => ['label' => 'KOBIFIX360 ürün kimliği', 'required' => false, 'type' => 'text', 'synonyms' => ['kobifix id', 'kobifix_product_id']],
        ];
    }

    public function sampleRows(): array
    {
        return [
            ['sku' => 'TSHIRT-BLK-M', 'barcode' => '8690000000011', 'name' => 'Basic Tişört Siyah M', 'brand' => 'Örnek Marka', 'category' => 'Giyim > Tişört', 'vat_pct' => '10', 'is_manufactured' => 'hayır', 'desi' => '1', 'cost' => '125,50'],
        ];
    }

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $db = Database::tenant();
        $kobifix = ($options['source'] ?? $ctx->source) === 'kobifix';
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            $sku = trim((string)($r['sku'] ?? '')); $bc = trim((string)($r['barcode'] ?? '')); $kfx = trim((string)($r['kobifix_product_id'] ?? ''));
            if ($sku === '' && $bc === '') { $ctx->error($rowNo, 'sku', 'Stok kodu (SKU) ya da barkod gerekli.'); continue; }
            $d = [];
            foreach (['name', 'brand', 'category'] as $k) if (trim((string)($r[$k] ?? '')) !== '') $d[$k] = trim((string)$r[$k]);
            if (trim((string)($r['vat_pct'] ?? '')) !== '') $d['vat_pct'] = str_replace('%', '', (string)$r['vat_pct']);
            if (trim((string)($r['is_manufactured'] ?? '')) !== '') {
                $b = Input::bool($r['is_manufactured']);
                if ($b === null) { $ctx->error($rowNo, 'is_manufactured', 'Evet/hayır değeri girin.'); continue; }
                $d['is_manufactured'] = $b;
            }
            if (trim((string)($r['desi'] ?? '')) !== '') $d['desi'] = (string)$r['desi'];
            $cost = null;
            if (trim((string)($r['cost'] ?? '')) !== '') {
                try { $cost = Money::parse((string)$r['cost']); if ($cost < 0) throw new \InvalidArgumentException(); }
                catch (\InvalidArgumentException) { $ctx->error($rowNo, 'cost', 'Geçerli bir tutar girin.'); continue; }
            }
            try {
                $pid = null; $amb = false;
                if ($kobifix && $kfx !== '') $pid = ($x = $db->val("SELECT id FROM products WHERE kobifix_product_id=?", [$kfx])) ? (int)$x : null;
                $pid ??= ProductService::match($sku ?: null, $bc ?: null, $amb);
                if ($amb) { $ctx->error($rowNo, 'barcode', 'Bu barkod birden fazla ürüne ait; SKU ile eşleştirin.'); continue; }
                if ($pid) {
                    if ($sku !== '') $d['sku'] = $sku;
                    if ($bc !== '') $d['barcode'] = $bc;
                    ProductService::update($pid, $d, $ctx->userId);
                    $created = false;
                } else {
                    if (!isset($d['name'])) { $ctx->error($rowNo, 'name', 'Yeni ürün için ürün adı gerekli.'); continue; }
                    $pid = ProductService::create($d + ['sku' => $sku !== '' ? $sku : $bc, 'barcode' => $bc !== '' ? $bc : null]);
                    $created = true;
                }
                if ($kobifix && $kfx !== '') $db->q("UPDATE products SET kobifix_product_id=? WHERE id=?", [$kfx, $pid]);
                if ($cost !== null) {
                    $cur = CostService::currentVersion($pid);
                    if (!$cur || (int)$cur['total'] !== $cost)
                        CostService::addVersion($pid, ['purchase' => $cost], null, null, $kobifix ? 'kobifix' : 'import', $ctx->userId, $ctx->permissions, $ctx->importId);
                }
                $created ? $ctx->created() : $ctx->updated();
            } catch (HttpError $e) {
                $ctx->error($rowNo, $e->fields ? (string)array_key_first($e->fields) : 'sku', $e->fields ? (string)array_values($e->fields)[0] : $e->getMessage());
            }
        }
    }
}
