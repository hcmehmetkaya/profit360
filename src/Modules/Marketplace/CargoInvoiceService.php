<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Core\Db\Db;
use Profit360\Core\Log;
use Profit360\Core\Money;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\Dto\NormalizedTransaction;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Trendyol "Kargo Fatura" kesintisini sipariş bazında GERÇEK kargo hareketlerine ayırır.
 *  - Her kalem → siparişine bağlı SHIPPING (iade kalemleri RETURN_SHIPPING) hareketi; sipariş kargo TAHMİNİ yerine gerçek tutarı kullanır.
 *  - Fatura toplamı INFO olarak kaydedilir (MarketplaceMapping): kargo iki kez sayılmaz; kâr da nakit de kalemlerden gelir.
 *  - KDV öz-doğrulama: fatura tutarı / kalem toplamı ≈ 1,20 → kalemler KDV hariç (KDV eklenir); ≈ 1,00 → KDV dahil; aksi → inceleme.
 */
final class CargoInvoiceService
{
    public const LABELS = ['Kargo Fatura', 'Kargo Faturası'];

    public function __construct(private array $store, private Db $db) {}

    /** @return array{invoices:int, items:int, review:int} */
    public function expand(TrendyolAdapter $adapter, int $maxInvoices = 30, int $seconds = 40): array
    {
        $start = time(); $stats = ['invoices' => 0, 'items' => 0, 'review' => 0];
        $sid = (int)$this->store['id'];
        // kalemleri henüz çekilmemiş kargo faturaları (her senkronda yeniden denenir)
        $invoices = $this->db->all("SELECT f.* FROM fin_transactions f WHERE f.store_id=? AND f.source='trendyol.otherfinancial' AND f.raw_type IN ('Kargo Fatura','Kargo Faturası')
            AND NOT EXISTS (SELECT 1 FROM fin_transactions i WHERE i.store_id=f.store_id AND i.source='trendyol.cargo_item' AND i.external_id LIKE CONCAT(f.external_id, ':%'))
            ORDER BY f.tx_date DESC LIMIT " . max(1, $maxInvoices), [$sid]);
        foreach ($invoices as $inv) {
            if (time() - $start > $seconds) break;
            try { $items = $adapter->fetchCargoInvoiceItems((string)$inv['external_id']); }
            catch (\Throwable $e) { Log::warning('cargo_invoice_fetch_failed', ['store' => $sid, 'invoice' => $inv['external_id'], 'err' => $e->getMessage()]); continue; }
            if (!$items) continue;
            $sum = 0; foreach ($items as $x) $sum += abs((int)Money::parse($x['amount'] ?? 0));
            $total = abs((int)$inv['amount']);
            $ratio = $sum > 0 ? Money::mulDiv($total, 10000, $sum) : 0;
            [$exVat, $review] = match (true) {
                $ratio >= 11700 && $ratio <= 12300 => [true, false],   // kalemler KDV hariç
                $ratio >= 9800 && $ratio <= 10200 => [false, false],   // kalemler KDV dahil
                default => [true, true],                               // açıklanamayan fark → inceleme
            };
            $txs = [];
            foreach ($items as $x) {
                $amt = abs((int)Money::parse($x['amount'] ?? 0));
                if ($amt === 0 || empty($x['orderNumber'])) continue;
                $kind = MarketplaceMapping::norm((string)($x['shipmentPackageType'] ?? ''));
                $type = str_contains($kind, 'iade') ? TxType::RETURN_SHIPPING : TxType::SHIPPING;
                $incl = $exVat ? Money::incVat($amt, 2000) : $amt;
                $txs[] = new NormalizedTransaction(
                    source: 'trendyol.cargo_item', externalId: $inv['external_id'] . ':' . ($x['parcelUniqueId'] ?? md5(json_encode($x))), type: $type,
                    rawType: mb_substr((string)($x['shipmentPackageType'] ?? 'Kargo'), 0, 80), amount: -$incl, txDate: (string)$inv['tx_date'],
                    vatIncluded: true, vatBp: 2000, orderNumber: (string)$x['orderNumber'],
                    description: mb_substr(($x['shipmentPackageType'] ?? 'Kargo') . (isset($x['desi']) ? ' · ' . $x['desi'] . ' desi' : '') . ' · fatura ' . $inv['external_id'], 0, 500),
                    dueDate: $inv['due_date'], paymentDate: $inv['payment_date'], paymentRef: $inv['payment_ref'], isPaid: (bool)$inv['is_paid'], needsReview: $review,
                    raw: $x, rawSource: 'trendyol.cargo_item', cargoDesi: is_numeric($x['desi'] ?? null) ? (int)ceil((float)$x['desi']) : null, rawId: $inv['external_id'] . ':' . ($x['parcelUniqueId'] ?? ''));
            }
            $ing = new IngestService($this->store, 'api', $this->db);
            $ing->ingestTransactions($txs); $ing->finish();
            $this->db->q("UPDATE fin_transactions SET review_note=?, updated_at=NOW() WHERE id=?",
                ['Kargo faturası ' . count($txs) . ' sipariş kalemine ayrıldı' . ($review ? ' (KDV oranı doğrulanamadı: inceleme)' : ''), $inv['id']]);
            $stats['invoices']++; $stats['items'] += count($txs); if ($review) $stats['review']++;
        }
        return $stats;
    }
}
