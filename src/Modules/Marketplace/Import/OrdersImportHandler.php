<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Import;

use Profit360\Core\Db\Database;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;
use Profit360\Modules\Imports\ImportValue as V;
use Profit360\Modules\Marketplace\Dto\NormalizedLine;
use Profit360\Modules\Marketplace\Dto\NormalizedOrder;
use Profit360\Modules\Marketplace\IngestService;

/**
 * Sipariş aktarımı (Excel/CSV): her satır bir sipariş KALEMİ; aynı sipariş numaralı satırlar tek siparişte birleşir.
 * Seçilen mağazaya yazılır (manuel mağaza ya da API'nin geriye bakma sınırı dışındaki eski geçmiş).
 * Aynı dosyanın yeniden aktarımı mükerrer üretmez (anahtar: mağaza + sipariş no). API'den zaten gelmiş sipariş numarası aktarılmaz;
 * API aynı numaralı siparişi sonradan getirirse aktarılan kayıt kaldırılır ve API kaydı geçerli olur (IngestService::ingestOrder).
 */
final class OrdersImportHandler implements ImportHandler
{
    public function kind(): string { return 'orders'; }
    public function label(): string { return 'Siparişler'; }
    public function permission(): string { return 'imports.manage'; }
    public function feature(): ?string { return 'imports'; }

    public function fields(): array
    {
        return [
            'order_number' => ['label' => 'Sipariş no', 'required' => true, 'type' => 'text', 'synonyms' => ['sipariş numarası', 'siparis no', 'order number', 'order no', 'order id', 'sipariş id']],
            'order_date' => ['label' => 'Sipariş tarihi', 'required' => true, 'type' => 'date', 'synonyms' => ['tarih', 'order date', 'date', 'sipariş zamanı']],
            'sku' => ['label' => 'Stok kodu', 'required' => false, 'type' => 'text', 'synonyms' => ['sku', 'ürün kodu', 'model kodu', 'merchant sku', 'stock code', 'satıcı stok kodu']],
            'barcode' => ['label' => 'Barkod', 'required' => false, 'type' => 'text', 'synonyms' => ['barcode', 'ean', 'gtin']],
            'product_name' => ['label' => 'Ürün adı', 'required' => false, 'type' => 'text', 'synonyms' => ['ürün', 'product name', 'product', 'ürün ismi']],
            'qty' => ['label' => 'Adet', 'required' => true, 'type' => 'int', 'synonyms' => ['miktar', 'quantity', 'qty', 'sipariş adedi']],
            'unit_price' => ['label' => 'Birim fiyat (KDV dahil)', 'required' => true, 'type' => 'money', 'synonyms' => ['birim fiyat', 'satış fiyatı', 'fiyat', 'unit price', 'price', 'birim satış fiyatı']],
            'seller_discount' => ['label' => 'Satıcı indirimi (satır toplamı)', 'required' => false, 'type' => 'money', 'synonyms' => ['satıcı indirimi', 'indirim', 'seller discount', 'discount', 'kupon']],
            'marketplace_discount' => ['label' => 'Pazaryeri indirimi (satır toplamı)', 'required' => false, 'type' => 'money', 'synonyms' => ['pazaryeri indirimi', 'platform indirimi', 'marketplace discount']],
            'vat_pct' => ['label' => 'KDV oranı (%)', 'required' => false, 'type' => 'pct', 'synonyms' => ['kdv', 'kdv oranı', 'vat', 'vat rate']],
            'commission_pct' => ['label' => 'Komisyon oranı (%)', 'required' => false, 'type' => 'pct', 'synonyms' => ['komisyon oranı', 'komisyon', 'commission rate', 'commission']],
            'status' => ['label' => 'Durum', 'required' => false, 'type' => 'text', 'synonyms' => ['sipariş durumu', 'status', 'durumu']],
            'cancelled_qty' => ['label' => 'İptal adedi', 'required' => false, 'type' => 'int', 'synonyms' => ['iptal adedi', 'cancelled qty', 'iptal']],
            'returned_qty' => ['label' => 'İade adedi', 'required' => false, 'type' => 'int', 'synonyms' => ['iade adedi', 'returned qty', 'iade']],
            'line_id' => ['label' => 'Kalem no', 'required' => false, 'type' => 'text', 'synonyms' => ['satır no', 'line id', 'kalem id']],
            'customer_city' => ['label' => 'İl', 'required' => false, 'type' => 'text', 'synonyms' => ['şehir', 'city', 'teslimat ili']],
        ];
    }

    public function sampleRows(): array
    {
        return [
            ['order_number' => '100001', 'order_date' => '15.10.2026 14:30', 'sku' => 'KUPA-001', 'barcode' => '8680000000011', 'product_name' => 'Seramik kupa', 'qty' => '2', 'unit_price' => '149,90',
                'seller_discount' => '20,00', 'marketplace_discount' => '0', 'vat_pct' => '20', 'commission_pct' => '18', 'status' => 'Teslim edildi', 'cancelled_qty' => '', 'returned_qty' => '', 'line_id' => '', 'customer_city' => 'İstanbul'],
            ['order_number' => '100001', 'order_date' => '15.10.2026 14:30', 'sku' => 'TABAK-002', 'barcode' => '8680000000028', 'product_name' => 'Tabak', 'qty' => '1', 'unit_price' => '99,00',
                'seller_discount' => '', 'marketplace_discount' => '', 'vat_pct' => '20', 'commission_pct' => '18', 'status' => 'Teslim edildi', 'cancelled_qty' => '', 'returned_qty' => '1', 'line_id' => '', 'customer_city' => 'İstanbul'],
        ];
    }

    public static function statusFrom(?string $s): string
    {
        $n = V::norm((string)$s);
        return match (true) {
            $n === '' => 'DELIVERED',
            str_contains($n, 'iptal') || str_contains($n, 'cancel') || str_contains($n, 'tedarikedilemedi') => 'CANCELLED',
            str_contains($n, 'kismiiade') || str_contains($n, 'partial') => 'PARTIALLY_RETURNED',
            str_contains($n, 'iade') || str_contains($n, 'return') => 'RETURNED',
            str_contains($n, 'teslimedilemedi') || str_contains($n, 'undeliver') => 'UNDELIVERED',
            str_contains($n, 'teslim') || str_contains($n, 'deliver') || str_contains($n, 'tamam') => 'DELIVERED',
            str_contains($n, 'kargo') || str_contains($n, 'ship') => 'SHIPPED',
            str_contains($n, 'hazir') || str_contains($n, 'process') || str_contains($n, 'picking') => 'PROCESSING',
            str_contains($n, 'yeni') || str_contains($n, 'creat') || str_contains($n, 'olustur') => 'CREATED',
            default => 'DELIVERED',
        };
    }

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $store = isset($options['store_id']) ? Database::tenant()->one("SELECT * FROM stores WHERE id=? AND deleted_at IS NULL", [(int)$options['store_id']]) : null;
        if (!$store) { $ctx->error(1, 'store_id', 'Siparişlerin aktarılacağı mağazayı seçin.'); return; }

        $groups = [];   // order_number => ['rows'=>[rowNo...], 'lines'=>[], 'bad'=>bool, ...]
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            try {
                $on = V::text($r['order_number'] ?? null, 80) ?? throw new FieldError('order_number', 'Sipariş numarası boş olamaz.');
                $date = self::field('order_date', fn() => V::dateTime($r['order_date'] ?? null)) ?? throw new FieldError('order_date', 'Sipariş tarihi boş olamaz.');
                $qty = self::field('qty', fn() => V::int($r['qty'] ?? null)) ?? throw new FieldError('qty', 'Adet boş olamaz.');
                if ($qty <= 0) throw new FieldError('qty', 'Adet 0\'dan büyük olmalı.');
                $unit = self::field('unit_price', fn() => V::money($r['unit_price'] ?? null)) ?? throw new FieldError('unit_price', 'Birim fiyat boş olamaz.');
                if ($unit < 0) throw new FieldError('unit_price', 'Birim fiyat negatif olamaz.');
                $sku = V::text($r['sku'] ?? null, 120); $bc = V::text($r['barcode'] ?? null, 120); $name = V::text($r['product_name'] ?? null, 400);
                if (!$sku && !$bc && !$name) throw new FieldError('sku', 'Stok kodu, barkod ya da ürün adından en az biri gerekli.');
                $sd = self::field('seller_discount', fn() => V::money($r['seller_discount'] ?? null)) ?? 0;
                $md = self::field('marketplace_discount', fn() => V::money($r['marketplace_discount'] ?? null)) ?? 0;
                if ($sd < 0 || $md < 0 || $sd + $md > $unit * $qty) throw new FieldError('seller_discount', 'İndirim negatif olamaz ve satır tutarını aşamaz.');
                $vat = self::field('vat_pct', fn() => V::pct($r['vat_pct'] ?? null));
                $comm = self::field('commission_pct', fn() => V::pct($r['commission_pct'] ?? null));
                $status = self::statusFrom($r['status'] ?? null);
                $cq = self::field('cancelled_qty', fn() => V::int($r['cancelled_qty'] ?? null));
                $rq = self::field('returned_qty', fn() => V::int($r['returned_qty'] ?? null));
                if ($cq === null && $status === 'CANCELLED') $cq = $qty;
                if ($rq === null && $status === 'RETURNED') $rq = $qty - (int)$cq;
                if (($cq ?? 0) < 0 || ($rq ?? 0) < 0 || ($cq ?? 0) + ($rq ?? 0) > $qty) throw new FieldError('returned_qty', 'İptal + iade adedi, adedi aşamaz.');
            } catch (FieldError $e) {
                $ctx->error($rowNo, $e->field, $e->getMessage());
                if (isset($on) && $on) { $groups[$on]['bad'] = true; $groups[$on]['rows'][] = $rowNo; $groups[$on]['badRows'][] = $rowNo; }
                unset($on);
                continue;
            }
            $g = &$groups[$on];
            $g['rows'][] = $rowNo;
            $g['date'] ??= $date; $g['city'] ??= V::text($r['customer_city'] ?? null, 80); $g['status'][] = $status;
            $base = V::text($r['line_id'] ?? null, 100) ?? ('r:' . ($sku ?? $bc ?? V::norm((string)$name)));
            $g['seen'][$base] = ($g['seen'][$base] ?? 0) + 1;
            $lineId = isset($r['line_id']) && V::text($r['line_id']) ? $base : $base . ':' . $g['seen'][$base];
            $g['lines'][] = new NormalizedLine(mb_substr($lineId, 0, 120), $sku, $bc, $name, $qty, $unit, $sd, $md, $vat, $comm, (int)$cq, (int)$rq, $r['status'] ?? null);
            $g['raw'][] = ['row' => $rowNo] + array_map(fn($v) => (string)$v, $r);
            unset($g, $on);
        }

        $orders = []; $rowsOf = [];
        // mükerrer önleme (V0.8.2): pazaryeri API'sinden zaten gelmiş sipariş numaraları aktarılmaz (aynı sipariş iki kez sayılmasın)
        $apiNums = [];
        foreach (array_chunk(array_map('strval', array_keys($groups)), 500) as $ch)
            foreach (Database::tenant()->all("SELECT DISTINCT order_number FROM orders WHERE store_id=? AND external_key NOT LIKE 'imp:%' AND order_number IN (" . \Profit360\Core\Db\Db::in($ch) . ")", [(int)$store['id'], ...$ch]) as $x)
                $apiNums[(string)$x['order_number']] = true;
        $ctx->stats['already_from_api'] = ($ctx->stats['already_from_api'] ?? 0) + count($apiNums);   // ekranda: "N sipariş API'den zaten geldiği için atlandı"
        foreach ($groups as $on => $g) {
            $on = (string)$on;
            if (isset($apiNums[$on])) { foreach ($g['rows'] as $rn) $ctx->skipped(); continue; }
            if (!empty($g['bad'])) { foreach ($g['rows'] as $rn) if (!in_array($rn, $g['badRows'] ?? [], true)) $ctx->skipped(); continue; }
            $kept = 0; $ret = 0; $all = 0;
            foreach ($g['lines'] as $l) { $all += $l->qty; $kept += $l->qty - $l->cancelledQty - $l->returnedQty; $ret += $l->returnedQty; }
            $st = $kept === 0 && $ret === 0 ? 'CANCELLED' : ($ret > 0 ? ($kept === 0 ? 'RETURNED' : 'PARTIALLY_RETURNED') : (array_values(array_diff($g['status'], ['CANCELLED', 'RETURNED', 'PARTIALLY_RETURNED']))[0] ?? 'DELIVERED'));
            $orders[] = new NormalizedOrder(externalKey: mb_substr('imp:' . $on, 0, 120), orderNumber: $on, orderDate: $g['date'], status: $st, rawStatus: null, lines: $g['lines'],
                customerCity: $g['city'], raw: ['import_id' => $ctx->importId, 'order_number' => $on, 'rows' => $g['raw']], rawSource: 'import.orders');
            $rowsOf['imp:' . $on] = $g['rows'];
        }
        $ingest = new IngestService($store, ($options['source'] ?? 'import') === 'kobifix' ? 'kobifix' : 'import');
        foreach (array_chunk($orders, 200) as $chunk) {
            $ingest->ingestOrders($chunk);
            foreach ($chunk as $o) {
                $res = $ingest->orderResults[$o->externalKey] ?? 'invalid';
                foreach ($rowsOf[$o->externalKey] as $i => $rn) match ($res) {
                    'created' => $ctx->created(), 'updated' => $ctx->updated(),
                    'skipped_limit' => $i === 0 ? $ctx->error($rn, 'order_number', 'Aylık sipariş limitinize ulaşıldı; bu sipariş aktarılmadı. Paketinizi yükseltebilirsiniz.') : $ctx->skipped(),
                    default => $ctx->skipped(),
                };
            }
            $ingest->finish();
        }
    }

    private static function field(string $f, callable $fn): mixed
    {
        try { return $fn(); } catch (\InvalidArgumentException $e) { throw new FieldError($f, $e->getMessage()); }
    }
}
