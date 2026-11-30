<?php
declare(strict_types=1);

namespace Profit360\Modules\Catalog\Imports;

use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\Catalog\CostService;
use Profit360\Modules\Catalog\ProductService;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;

/**
 * Maliyet aktarımı (Excel/CSV ve KOBIFIX360 entegrasyonu). Ürün SKU, yoksa barkod ile eşleşir.
 * Her satır CostService::addVersion'dan geçer: ilk maliyet / geçmişe dönük düzeltme / üretim bileşeni kuralları aynen uygulanır.
 */
final class CostImportHandler implements ImportHandler
{
    public function kind(): string { return 'costs'; }
    public function label(): string { return 'Ürün maliyetleri'; }
    public function permission(): string { return 'costs.manage'; }
    public function feature(): ?string { return 'costs'; }

    public function fields(): array
    {
        $m = fn(string $label, array $syn) => ['label' => $label, 'required' => false, 'type' => 'money', 'synonyms' => $syn];
        return [
            'sku' => ['label' => 'Stok kodu (SKU)', 'required' => false, 'type' => 'text', 'synonyms' => ['sku', 'stok kodu', 'stok kodu (sku)', 'satıcı stok kodu', 'ürün kodu', 'model kodu', 'stockcode', 'merchant sku']],
            'barcode' => ['label' => 'Barkod', 'required' => false, 'type' => 'text', 'synonyms' => ['barkod', 'barcode', 'ean', 'gtin', 'ürün barkodu']],
            'total' => $m('Birim maliyet (KDV hariç)', ['maliyet', 'birim maliyet', 'toplam maliyet', 'maliyet (kdv hariç)', 'birim maliyet (kdv hariç)', 'alış fiyatı', 'alış fiyatı (kdv hariç)', 'cost', 'unit cost']),
            'purchase' => $m('Alış maliyeti', ['alış maliyeti', 'alış', 'ürün alış maliyeti', 'purchase']),
            'raw_material' => $m('Hammadde', ['hammadde', 'ham madde', 'hammadde maliyeti', 'raw material']),
            'labor' => $m('İşçilik', ['işçilik', 'iscilik', 'işçilik maliyeti', 'labor']),
            'energy' => $m('Enerji', ['enerji', 'enerji maliyeti', 'energy']),
            'packaging' => $m('Ambalaj', ['ambalaj', 'paketleme', 'ambalaj maliyeti', 'packaging']),
            'waste' => $m('Fire', ['fire', 'fire maliyeti', 'waste']),
            'freight' => $m('Nakliye', ['nakliye', 'navlun', 'taşıma', 'freight']),
            'customs' => $m('Gümrük', ['gümrük', 'gumruk', 'gümrük maliyeti', 'customs']),
            'overhead' => $m('Genel üretim gideri', ['genel üretim gideri', 'genel gider', 'ek gider', 'overhead']),
            'valid_from' => ['label' => 'Geçerlilik başlangıcı', 'required' => false, 'type' => 'date', 'synonyms' => ['geçerlilik tarihi', 'geçerlilik başlangıcı', 'başlangıç tarihi', 'tarih', 'valid from', 'valid_from']],
            'reason' => ['label' => 'Gerekçe', 'required' => false, 'type' => 'text', 'synonyms' => ['gerekçe', 'açıklama', 'not', 'reason']],
        ];
    }

    public function sampleRows(): array
    {
        return [
            ['sku' => 'TSHIRT-BLK-M', 'barcode' => '8690000000011', 'total' => '125,50', 'valid_from' => '', 'reason' => ''],
            ['sku' => '', 'barcode' => '8690000000028', 'purchase' => '80,00', 'packaging' => '4,50', 'freight' => '6,00', 'valid_from' => '', 'reason' => ''],
        ];
    }

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $source = ($options['source'] ?? $ctx->source) === 'kobifix' ? 'kobifix' : 'import';
        $defaultVf = isset($options['cost_valid_from']) && $options['cost_valid_from'] !== '' ? (string)$options['cost_valid_from'] : null;
        $defaultReason = isset($options['reason']) && $options['reason'] !== '' ? (string)$options['reason'] : null;
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            $sku = trim((string)($r['sku'] ?? '')); $bc = trim((string)($r['barcode'] ?? ''));
            if ($sku === '' && $bc === '') { $ctx->error($rowNo, 'sku', 'Stok kodu (SKU) ya da barkod gerekli.'); continue; }
            $amb = false;
            $pid = ProductService::match($sku ?: null, $bc ?: null, $amb);
            if ($amb) { $ctx->error($rowNo, 'barcode', 'Bu barkod birden fazla ürüne ait; SKU ile eşleştirin.'); continue; }
            if (!$pid) { $ctx->error($rowNo, $sku !== '' ? 'sku' : 'barcode', 'Ürün bulunamadı: ' . ($sku ?: $bc) . '. Önce ürünü ekleyin ya da ürün listesini aktarın.'); continue; }
            $comp = []; $bad = null;
            foreach (CostService::COMPONENTS as $k) {
                $v = trim((string)($r[$k] ?? ''));
                if ($v === '') continue;
                try { $comp[$k] = Money::parse($v); if ($comp[$k] < 0) throw new \InvalidArgumentException(); } catch (\InvalidArgumentException) { $bad = $k; break; }
            }
            if ($bad) { $ctx->error($rowNo, $bad, 'Geçerli bir tutar girin.'); continue; }
            $total = null;
            if (trim((string)($r['total'] ?? '')) !== '') {
                try { $total = Money::parse((string)$r['total']); if ($total < 0) throw new \InvalidArgumentException(); } catch (\InvalidArgumentException) { $ctx->error($rowNo, 'total', 'Geçerli bir tutar girin.'); continue; }
            }
            if (!$comp && $total === null) { $ctx->error($rowNo, 'total', 'Maliyet tutarı boş.'); continue; }
            if (!$comp) $comp = ['purchase' => $total];
            elseif ($total !== null && $total !== array_sum($comp)) { $ctx->error($rowNo, 'total', 'Toplam maliyet bileşenlerin toplamıyla uyuşmuyor.'); continue; }
            $vfRaw = trim((string)($r['valid_from'] ?? ''));
            $vf = $defaultVf;
            if ($vfRaw !== '') {
                $iso = \Profit360\Core\Spreadsheet::date($vfRaw);
                if (!$iso) { $ctx->error($rowNo, 'valid_from', 'Geçerli bir tarih girin (GG.AA.YYYY).'); continue; }
                $vf = $iso;
            }
            $reason = trim((string)($r['reason'] ?? '')) ?: $defaultReason;
            try {
                CostService::addVersion($pid, $comp, $vf, $reason, $source, $ctx->userId, $ctx->permissions, $ctx->importId);
                $ctx->created();
            } catch (HttpError $e) {
                $field = $e->fields ? (string)array_key_first($e->fields) : 'total';
                $ctx->error($rowNo, str_starts_with($field, 'components.') ? substr($field, 11) : $field, $e->fields ? (string)array_values($e->fields)[0] : $e->getMessage());
            }
        }
    }
}
