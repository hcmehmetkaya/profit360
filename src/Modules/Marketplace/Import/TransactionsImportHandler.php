<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Import;

use Profit360\Core\Db\Database;
use Profit360\Modules\Imports\ImportContext;
use Profit360\Modules\Imports\ImportHandler;
use Profit360\Modules\Imports\ImportValue as V;
use Profit360\Modules\Marketplace\Dto\NormalizedTransaction;
use Profit360\Modules\Marketplace\IngestService;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Finans hareketi aktarımı (pazaryeri cari ekstresi, hakediş raporu vb.). Tutar satıcı açısından işaretli olmalı
 * (+ alacak, − kesinti; ödeme +). Dosyada kesintiler pozitif yazılmışsa options.amount_sign = "deductions_positive".
 * Tür tanınmazsa tutar işaretine göre "Diğer kesinti/alacak" olarak kaydedilir ve İNCELEMEYE düşer (needs_review).
 * Mükerrer önleme: external_id sütunu varsa o; yoksa satır içeriğinin özeti (+ aynı içerikli satır sırası).
 */
final class TransactionsImportHandler implements ImportHandler
{
    private const SYNONYMS = [
        'satis' => TxType::SALE, 'satishakedisi' => TxType::SALE, 'sale' => TxType::SALE,
        'iade' => TxType::RETURN, 'return' => TxType::RETURN, 'satisiadesi' => TxType::RETURN,
        'indirim' => TxType::DISCOUNT, 'discount' => TxType::DISCOUNT, 'indirimiptali' => TxType::DISCOUNT_CANCEL,
        'kupon' => TxType::COUPON, 'coupon' => TxType::COUPON, 'kuponiptali' => TxType::COUPON_CANCEL,
        'komisyon' => TxType::COMMISSION, 'commission' => TxType::COMMISSION, 'komisyonkesintisi' => TxType::COMMISSION,
        'kargo' => TxType::SHIPPING, 'kargobedeli' => TxType::SHIPPING, 'shipping' => TxType::SHIPPING, 'gonderikargobedeli' => TxType::SHIPPING,
        'iadekargo' => TxType::RETURN_SHIPPING, 'iadekargosu' => TxType::RETURN_SHIPPING, 'iadekargobedeli' => TxType::RETURN_SHIPPING, 'returnshipping' => TxType::RETURN_SHIPPING,
        'hizmetbedeli' => TxType::SERVICE_FEE, 'platformhizmetbedeli' => TxType::SERVICE_FEE, 'servicefee' => TxType::SERVICE_FEE,
        'reklam' => TxType::AD_SPEND, 'reklambedeli' => TxType::AD_SPEND, 'ads' => TxType::AD_SPEND,
        'ceza' => TxType::PENALTY, 'gecikmecezasi' => TxType::PENALTY, 'penalty' => TxType::PENALTY,
        'stopaj' => TxType::WITHHOLDING, 'eticaretstopaji' => TxType::WITHHOLDING, 'withholding' => TxType::WITHHOLDING,
        'odeme' => TxType::PAYMENT, 'hakedisodemesi' => TxType::PAYMENT, 'payment' => TxType::PAYMENT, 'odemeemri' => TxType::PAYMENT,
    ];

    public function kind(): string { return 'transactions'; }
    public function label(): string { return 'Finans hareketleri'; }
    public function permission(): string { return 'imports.manage'; }
    public function feature(): ?string { return 'imports'; }

    public function fields(): array
    {
        return [
            'tx_date' => ['label' => 'İşlem tarihi', 'required' => true, 'type' => 'date', 'synonyms' => ['tarih', 'işlem tarihi', 'transaction date', 'date']],
            'type' => ['label' => 'Hareket türü', 'required' => true, 'type' => 'text', 'synonyms' => ['tür', 'işlem tipi', 'işlem türü', 'transaction type', 'type', 'açıklama türü']],
            'amount' => ['label' => 'Tutar', 'required' => true, 'type' => 'money', 'synonyms' => ['tutar', 'amount', 'net tutar', 'bakiye etkisi']],
            'order_number' => ['label' => 'Sipariş no', 'required' => false, 'type' => 'text', 'synonyms' => ['sipariş numarası', 'order number', 'order no']],
            'barcode' => ['label' => 'Barkod', 'required' => false, 'type' => 'text', 'synonyms' => ['barcode']],
            'description' => ['label' => 'Açıklama', 'required' => false, 'type' => 'text', 'synonyms' => ['açıklama', 'description', 'not']],
            'external_id' => ['label' => 'Hareket no', 'required' => false, 'type' => 'text', 'synonyms' => ['kayıt no', 'işlem no', 'transaction id', 'id', 'referans']],
            'due_date' => ['label' => 'Vade tarihi', 'required' => false, 'type' => 'date', 'synonyms' => ['vade', 'vade tarihi', 'due date', 'beklenen ödeme tarihi']],
            'payment_date' => ['label' => 'Ödeme tarihi', 'required' => false, 'type' => 'date', 'synonyms' => ['ödeme tarihi', 'payment date']],
            'payment_ref' => ['label' => 'Ödeme referansı', 'required' => false, 'type' => 'text', 'synonyms' => ['ödeme no', 'ödeme emri no', 'payment ref', 'hakediş no']],
            'vat_pct' => ['label' => 'KDV oranı (%)', 'required' => false, 'type' => 'pct', 'synonyms' => ['kdv', 'kdv oranı', 'vat']],
            'vat_included' => ['label' => 'KDV dahil mi', 'required' => false, 'type' => 'bool', 'synonyms' => ['kdv dahil', 'vat included']],
        ];
    }

    public function sampleRows(): array
    {
        return [
            ['tx_date' => '20.10.2026', 'type' => 'Komisyon', 'amount' => '-36,00', 'order_number' => '100001', 'barcode' => '8680000000011', 'description' => 'Satış komisyonu',
                'external_id' => 'K-1', 'due_date' => '20.11.2026', 'payment_date' => '', 'payment_ref' => '', 'vat_pct' => '20', 'vat_included' => 'Evet'],
            ['tx_date' => '20.10.2026', 'type' => 'Kargo', 'amount' => '-54,90', 'order_number' => '100001', 'barcode' => '', 'description' => 'Gönderi kargo bedeli',
                'external_id' => 'K-2', 'due_date' => '20.11.2026', 'payment_date' => '', 'payment_ref' => '', 'vat_pct' => '20', 'vat_included' => 'Evet'],
            ['tx_date' => '20.11.2026', 'type' => 'Ödeme', 'amount' => '1250,00', 'order_number' => '', 'barcode' => '', 'description' => 'Hakediş ödemesi',
                'external_id' => 'P-1', 'due_date' => '', 'payment_date' => '20.11.2026', 'payment_ref' => 'P-1', 'vat_pct' => '', 'vat_included' => ''],
        ];
    }

    /** @return array{0:?string,1:bool} [TxType|null, tanındı mı] */
    public static function typeFrom(string $s): ?string
    {
        $raw = trim($s);
        if ($raw === '') return null;
        if (TxType::valid(strtoupper($raw))) return strtoupper($raw);
        $n = V::norm($raw);
        foreach (TxType::LABELS as $code => $label) if (V::norm($label) === $n) return $code;
        return self::SYNONYMS[$n] ?? null;
    }

    public function process(array $rows, array $options, ImportContext $ctx): void
    {
        $store = isset($options['store_id']) ? Database::tenant()->one("SELECT * FROM stores WHERE id=? AND deleted_at IS NULL", [(int)$options['store_id']]) : null;
        if (!$store) { $ctx->error(1, 'store_id', 'Hareketlerin ait olduğu mağazayı seçin.'); return; }
        $flip = ($options['amount_sign'] ?? 'as_is') === 'deductions_positive';
        $txs = []; $rowNos = []; $seen = [];
        $today = date('Y-m-d');
        foreach ($rows as $rowNo => $r) {
            $rowNo = (int)$rowNo;
            try {
                $date = self::f('tx_date', fn() => V::dateTime($r['tx_date'] ?? null)) ?? throw new FieldError('tx_date', 'İşlem tarihi boş olamaz.');
                $rawType = V::text($r['type'] ?? null, 80) ?? throw new FieldError('type', 'Hareket türü boş olamaz.');
                $amount = self::f('amount', fn() => V::money($r['amount'] ?? null)) ?? throw new FieldError('amount', 'Tutar boş olamaz.');
                $type = self::typeFrom($rawType);
                $review = false;
                if ($flip && $type !== null) {
                    if ((in_array($type, TxType::COST_SIDE, true) && $type !== TxType::OTHER_CREDIT) || $type === TxType::WITHHOLDING || in_array($type, [TxType::RETURN, TxType::DISCOUNT, TxType::COUPON], true)) $amount = -abs($amount);
                    elseif ($type === TxType::PAYMENT || $type === TxType::SALE) $amount = abs($amount);
                }
                if ($type === null) { $type = $amount < 0 ? TxType::OTHER_DEDUCTION : TxType::OTHER_CREDIT; $review = true; }
                $due = self::f('due_date', fn() => V::date($r['due_date'] ?? null));
                $pay = self::f('payment_date', fn() => V::date($r['payment_date'] ?? null));
                $vat = self::f('vat_pct', fn() => V::pct($r['vat_pct'] ?? null));
                $vin = self::f('vat_included', fn() => V::bool($r['vat_included'] ?? null));
                $on = V::text($r['order_number'] ?? null, 80); $bc = V::text($r['barcode'] ?? null, 120); $desc = V::text($r['description'] ?? null, 500);
                $ext = V::text($r['external_id'] ?? null, 140);
                if ($ext === null) {
                    $h = sha1(implode('|', [$date, $type, $amount, $on, $bc, $desc, $due, $pay]));
                    $seen[$h] = ($seen[$h] ?? 0) + 1;
                    $ext = 'h:' . $h . ':' . $seen[$h];
                } else $ext = 'x:' . $ext;
                $ref = V::text($r['payment_ref'] ?? null, 80);
                if ($type === TxType::PAYMENT) { $ref ??= substr($ext, 2); $pay ??= substr($date, 0, 10); }
            } catch (FieldError $e) { $ctx->error($rowNo, $e->field, $e->getMessage()); continue; }
            $txs[] = new NormalizedTransaction(source: 'import', externalId: $ext, type: $type, rawType: $rawType, amount: $amount, txDate: $date,
                vatIncluded: $vin ?? true, vatBp: $vat ?? 2000, orderNumber: $on, barcode: $bc, description: $desc, dueDate: $due,
                paymentDate: $pay, paymentRef: $ref, isPaid: $type === TxType::PAYMENT || ($pay !== null && $pay <= $today), needsReview: $review,
                raw: ['import_id' => $ctx->importId, 'row' => $rowNo] + array_map(fn($v) => (string)$v, $r), rawSource: 'import.transactions', rawId: $ext);
            $rowNos[] = $rowNo;
        }
        $ingest = new IngestService($store, 'import');
        foreach (array_chunk(array_keys($txs), 500) as $idx) {
            $chunk = array_map(fn($i) => $txs[$i], $idx);
            foreach ($ingest->ingestTransactions($chunk) as $res) match ($res) { 'created' => $ctx->created(), 'updated' => $ctx->updated(), default => $ctx->skipped() };
            $ingest->finish();
        }
    }

    private static function f(string $f, callable $fn): mixed
    {
        try { return $fn(); } catch (\InvalidArgumentException $e) { throw new FieldError($f, $e->getMessage()); }
    }
}
