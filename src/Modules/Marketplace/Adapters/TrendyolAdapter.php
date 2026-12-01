<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Adapters;

use Profit360\Core\Config;
use Profit360\Core\Money;
use Profit360\Modules\Marketplace\Dto\FetchResult;
use Profit360\Modules\Marketplace\Dto\NormalizedLine;
use Profit360\Modules\Marketplace\Dto\NormalizedOrder;
use Profit360\Modules\Marketplace\Dto\NormalizedTransaction;
use Profit360\Modules\Marketplace\Dto\Window;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceMapping;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Trendyol satıcı API'si (https://apigw.trendyol.com) — uç noktalar, kimlik başlıkları, pencereler, sayfalama ve alan yedekleri
 * KOBIFIX360 üretim entegrasyonundan (trendyol.php) alınmıştır:
 *  - Siparişler: GET /integration/order/sellers/{sid}/v2/orders (404 → bir kez v1 /orders), startDate/endDate milisaniye,
 *    page/size=200, orderByField=PackageLastModifiedDate; 14 günlük pencereler; Order V2 en çok ~30 gün geriye.
 *  - Finans: GET /integration/finance/che/sellers/{sid}/settlements | /otherfinancials, transactionType başına ayrı sorgu,
 *    15 günlük pencere, size=500.
 *  - Kimlik: Basic base64(apiKey:apiSecret), User-Agent "{sid} - SelfIntegration".
 *  - Tarih: milisaniye değerleri Türkiye saatiyle kodlu geldiği için GMT olarak okunur (ty_dt).
 */
final class TrendyolAdapter extends BaseAdapter
{
    public const SETTLE_TYPES = ['Sale', 'Return', 'Discount', 'DiscountCancel', 'Coupon', 'CouponCancel', 'ProvisionPositive', 'ProvisionNegative'];
    public const OTHER_TYPES = ['PaymentOrder', 'DeductionInvoices', 'Stoppage', 'CashAdvance', 'WireTransfer', 'IncomingTransfer', 'ReturnInvoice', 'CommissionAgreementInvoice', 'FinancialItem'];

    public const STATUS = [
        'Created' => 'CREATED', 'Awaiting' => 'CREATED', 'Picking' => 'PROCESSING', 'Invoiced' => 'PROCESSING',
        'Shipped' => 'SHIPPED', 'AtCollectionPoint' => 'SHIPPED', 'Delivered' => 'DELIVERED', 'UnDelivered' => 'UNDELIVERED',
        'Cancelled' => 'CANCELLED', 'UnSupplied' => 'CANCELLED', 'Returned' => 'RETURNED', 'UnPacked' => 'CANCELLED',
    ];

    public function code(): string { return 'trendyol'; }
    protected function label(): string { return 'Trendyol'; }
    protected function authMessage(int $status): string
    {
        return 'Trendyol yetkilendirme hatası: satıcı ID, API key ve API secret bilgilerini kontrol edin (Satıcı paneli → Hesap bilgileri → Entegrasyon bilgileri).';
    }

    private function sid(): string { return preg_replace('/\D/', '', (string)($this->cred['seller_id'] ?? '')); }
    private function base(): string { return rtrim((string)Config::get('marketplace.trendyol_base', 'https://apigw.trendyol.com'), '/'); }

    private function req(string $path, array $query): array
    {
        if ($this->sid() === '' || ($this->cred['api_key'] ?? '') === '' || ($this->cred['api_secret'] ?? '') === '')
            throw new MarketplaceError(MarketplaceError::CONFIG, 'Trendyol bağlantı bilgileri eksik.');
        $h = ['Accept' => 'application/json', 'Authorization' => 'Basic ' . base64_encode($this->cred['api_key'] . ':' . $this->cred['api_secret']), 'User-Agent' => $this->sid() . ' - SelfIntegration'];
        return $this->send('GET', $this->base() . $path, $h, $query)->json();
    }

    /** Order V2; hesapta yoksa (404) bir kez eski servise düşer, seçilen sürüm mağaza durumunda saklanır. */
    private function ordersGet(array $query, FetchResult $r): array
    {
        $sid = $this->sid();
        $v = (string)($this->state['orders_v'] ?? 'v2');
        try { return $this->req("/integration/order/sellers/$sid/" . ($v === 'v1' ? 'orders' : 'v2/orders'), $query); }
        catch (MarketplaceError $e) {
            if ($e->httpStatus !== 404) throw $e;
            $alt = $v === 'v1' ? 'v2' : 'v1';
            $res = $this->req("/integration/order/sellers/$sid/" . ($alt === 'v1' ? 'orders' : 'v2/orders'), $query);
            $this->state['orders_v'] = $alt; $r->state['orders_v'] = $alt;
            return $res;
        }
    }

    public static function dt(mixed $ms): ?string { return is_numeric($ms) && $ms > 0 ? gmdate('Y-m-d H:i:s', (int)floor((float)$ms / 1000)) : null; }
    public static function ms(string $ymdHis): int { return (int)(strtotime($ymdHis . ' UTC') * 1000); }

    public function testConnection(): array
    {
        if ($this->sid() === '') return ['ok' => false, 'message' => 'Satıcı ID yalnız rakamlardan oluşmalı.'];
        $r = new FetchResult();
        try {
            $this->ordersGet(['startDate' => self::ms(date('Y-m-d', strtotime('-1 day')) . ' 00:00:00'), 'endDate' => self::ms(date('Y-m-d') . ' 23:59:59'), 'page' => 0, 'size' => 1], $r);
        } catch (MarketplaceError $e) {
            if ($e->isAuth() || $e->kind === MarketplaceError::CONFIG) return ['ok' => false, 'message' => $e->getMessage()];
            throw $e;
        }
        return ['ok' => true, 'message' => 'Trendyol bağlantısı başarılı.', 'seller_id' => $this->sid()];
    }

    public function fetchOrders(Window $w, ?array $cursor): FetchResult
    {
        $r = new FetchResult();
        $page = (int)($cursor['page'] ?? 0);
        $res = $this->ordersGet(['startDate' => self::ms($w->from . ' 00:00:00'), 'endDate' => self::ms($w->to . ' 23:59:59'),
            'page' => $page, 'size' => 200, 'orderByField' => 'PackageLastModifiedDate', 'orderByDirection' => 'DESC'], $r);
        foreach ((array)($res['content'] ?? []) as $p) {
            if (!is_array($p)) continue;
            $o = $this->mapPackage($p, $r->warnings);
            if ($o) $r->orders[] = $o;
        }
        $r->nextCursor = $page + 1 < (int)($res['totalPages'] ?? 0) ? ['page' => $page + 1] : null;
        $r->apiCalls = $this->takeCalls();
        return $r;
    }

    /** Stok kodu: Trendyol boşken alan adını ("merchantSku") değer olarak gönderebiliyor; bunlar yok sayılır (KOBIFIX ty_sku). */
    public static function sku(array $l): ?string
    {
        foreach (['stockCode', 'merchantSku', 'sku'] as $k) {
            $v = trim((string)($l[$k] ?? ''));
            if ($v !== '' && !in_array(strtolower($v), ['merchantsku', 'stockcode', 'sku', 'null'], true)) return mb_substr($v, 0, 120);
        }
        return null;
    }

    public function mapPackage(array $p, array &$warnings = []): ?NormalizedOrder
    {
        $id = self::f($p, 'shipmentPackageId', 'id');
        $date = self::dt($p['orderDate'] ?? null);
        if ($id === null || $date === null) { $warnings[] = 'Kimliği ya da tarihi olmayan Trendyol paketi atlandı.'; return null; }
        $raw = (string)(self::f($p, 'shipmentPackageStatus', 'status') ?? '');
        $status = self::STATUS[$raw] ?? 'PROCESSING';
        $pkgCancelled = in_array($raw, ['Cancelled', 'UnSupplied'], true) || ($raw === 'UnPacked' && ($this->map['unpacked_as_cancelled'] ?? true));
        $pkgReturned = $raw === 'Returned';
        $lines = [];
        foreach ((array)($p['lines'] ?? []) as $i => $l) {
            if (!is_array($l)) continue;
            $qty = max(1, (int)($l['quantity'] ?? 1));
            // ✅ HİKWO ham verisiyle doğrulandı (2026-12-01, sipariş 11867290381, Trendyol paneli: Tutar 274,00 · İndirim 23,70):
            //   amount = lineGrossAmount = BİRİM LİSTE fiyatı (274,00) · price = lineUnitPrice = BİRİM İNDİRİMLİ fiyat (250,30)
            //   discount = lineSellerDiscount = BİRİM indirim, satıcı kuponu DAHİL (23,70). Çok adetli siparişte de birim başınadır (11892951781).
            $gross = self::f($l, 'amount', 'lineGrossAmount');
            if ($gross !== null) $unit = $this->money($gross, $warnings);
            elseif (($net = self::f($l, 'price', 'lineUnitPrice')) !== null) $unit = $this->money($net, $warnings) + $this->money(self::f($l, 'lineSellerDiscount', 'discount') ?? 0, $warnings) + $this->money($l['lineTyDiscount'] ?? 0, $warnings);
            else { $unit = 0; $warnings[] = 'Trendyol satırında fiyat alanı yok: ' . (string)($l['barcode'] ?? ''); }
            if (array_key_exists('lineSellerDiscount', $l) || array_key_exists('lineTyDiscount', $l)) {
                $sd = $this->money($l['lineSellerDiscount'] ?? 0, $warnings); $md = $this->money($l['lineTyDiscount'] ?? 0, $warnings);
            } else {
                $d = $this->money(self::f($l, 'discount'), $warnings);
                [$sd, $md] = ($this->map['aggregate_discount_funded_by'] ?? 'seller') === 'marketplace' ? [0, $d] : [$d, 0];
            }
            // İndirim de BİRİM başınadır (HİKWO, sipariş 11892951781: panelde 3 × 57,33 = 171,98) → satır toplamına çevrilir
            if ($this->map['line_discount_is_unit'] ?? true) { $sd *= $qty; $md *= $qty; }
            $lst = (string)($l['orderLineItemStatusName'] ?? '');
            $cancelled = $pkgCancelled || in_array($lst, ['Cancelled', 'UnSupplied'], true) ? $qty : 0;
            $returned = !$cancelled && ($pkgReturned || $lst === 'Returned') ? $qty : 0;
            $bc = self::clean($l['barcode'] ?? null, 120); $sku = self::sku($l);
            $lineId = self::f($l, 'id', 'lineId');
            $lines[] = new NormalizedLine(
                externalLineId: $lineId !== null ? (string)$lineId : 'bc:' . ($bc ?? $sku ?? 'x') . ':' . $i,
                sku: $sku, barcode: $bc, name: self::clean($l['productName'] ?? null),
                qty: $qty, unitPrice: $unit, sellerDiscount: max(0, $sd), marketplaceDiscount: max(0, $md),
                vatBp: $this->vatFrom($l), commissionBp: null, cancelledQty: $cancelled, returnedQty: $returned, rawStatus: $lst ?: null);
        }
        $delivered = null;
        foreach ((array)($p['packageHistories'] ?? []) as $hh) if (is_array($hh) && ($hh['status'] ?? '') === 'Delivered') $delivered = self::dt($hh['createdDate'] ?? null);
        if ($lines && !$pkgCancelled && !$pkgReturned) {
            $kept = array_sum(array_map(fn($l) => $l->qty - $l->cancelledQty - $l->returnedQty, $lines));
            $retq = array_sum(array_map(fn($l) => $l->returnedQty, $lines));
            if ($kept === 0 && $retq === 0) $status = 'CANCELLED';
            elseif ($retq > 0) $status = $kept === 0 ? 'RETURNED' : 'PARTIALLY_RETURNED';
        }
        $sa = is_array($p['shipmentAddress'] ?? null) ? $p['shipmentAddress'] : [];
        return new NormalizedOrder(
            externalKey: (string)$id, orderNumber: (string)($p['orderNumber'] ?? $id), orderDate: $date, status: $status, rawStatus: $raw ?: null,
            lines: $lines, currency: strtoupper((string)($p['currencyCode'] ?? 'TRY')) ?: 'TRY', packageCount: 1,
            customerCity: self::clean($sa['city'] ?? null, 80), cargoProvider: self::clean($p['cargoProviderName'] ?? null, 80), deliveredAt: $delivered,
            cargoDesi: is_numeric($p['cargoDeci'] ?? null) && (float)$p['cargoDeci'] > 0 ? (int)ceil((float)$p['cargoDeci']) : null,
            raw: self::scrubPii($p), rawSource: 'trendyol.order');
    }

    public function fetchFinance(Window $w, ?array $cursor): FetchResult
    {
        $r = new FetchResult();
        $types = array_merge(array_map(fn($x) => ['settlements', $x], self::SETTLE_TYPES), array_map(fn($x) => ['otherfinancials', $x], self::OTHER_TYPES));
        $t = (int)($cursor['t'] ?? 0); $page = (int)($cursor['page'] ?? 0);
        if ($t >= count($types)) { $r->apiCalls = 0; return $r; }
        [$ep, $type] = $types[$t];
        $more = false;
        try {
            $res = $this->req("/integration/finance/che/sellers/{$this->sid()}/$ep", ['startDate' => self::ms($w->from . ' 00:00:00'), 'endDate' => self::ms($w->to . ' 23:59:59'),
                'transactionType' => $type, 'page' => $page, 'size' => 500]);
            foreach ((array)($res['content'] ?? []) as $x) if (is_array($x)) foreach ($this->mapFinance($x, $ep === 'settlements' ? 'trendyol.settlement' : 'trendyol.otherfinancial', $r->warnings, $type) as $tx) $r->transactions[] = $tx;
            $more = $page + 1 < (int)($res['totalPages'] ?? 0);
        } catch (MarketplaceError $e) {
            if ($e->isAuth() || $e->kind === MarketplaceError::RATE_LIMIT || $e->kind === MarketplaceError::NETWORK) throw $e;
            // bu tür için kayıt yok / desteklenmiyor: sonrakine geç (KOBIFIX ile aynı), ama uyarı olarak kaydet
            $r->warnings[] = "Trendyol finans türü $type alınamadı: " . $e->getMessage();
        }
        if ($more) $r->nextCursor = ['t' => $t, 'page' => $page + 1];
        elseif ($t + 1 < count($types)) $r->nextCursor = ['t' => $t + 1, 'page' => 0];
        $r->apiCalls = $this->takeCalls();
        return $r;
    }

    /**
     * Kargo faturası kalemleri (sipariş bazında gerçek kargo bedeli).
     * ✅ HİKWO staging'den doğrulandı (2026-12-01): GET /integration/finance/che/sellers/{sid}/cargo-invoice/{faturaNo}/items
     *    faturaNo = "Kargo Fatura" kesinti hareketinin id'si; size yalnız 500 ya da 1000; yanıt sayfalı:
     *    {page,size,totalPages,totalElements,content:[{shipmentPackageType,parcelUniqueId,orderNumber,amount,desi}]}
     * @return array<int, array> ham kalemler
     */
    public function fetchCargoInvoiceItems(string $invoiceSerial, int $maxPages = 20): array
    {
        $out = []; $page = 0;
        do {
            $res = $this->req("/integration/finance/che/sellers/{$this->sid()}/cargo-invoice/" . rawurlencode($invoiceSerial) . '/items', ['page' => $page, 'size' => 500]);
            foreach ((array)($res['content'] ?? []) as $x) if (is_array($x)) $out[] = $x;
            $page++;
        } while ($page < (int)($res['totalPages'] ?? 0) && $page < $maxPages);
        return $out;
    }

    /**
     * Ürün Buybox Kontrol Servisi (developers.trendyol.com "Ürün Buybox Kontrol Servisi"): POST /integration/product/sellers/{sid}/products/buybox-information,
     * gövde {"barcodes": [...]} en çok 10 barkod; yanıt {buyboxInfo: [{barcode, buyboxOrder, buyboxPrice, hasMultipleSeller, (secondBuyboxPrice, thirdBuyboxPrice)}]}.
     * 2./3. fiyat alanları resmî dokümanda yok; yalnız geldiyse kullanılır. Salt okunur.
     * @param string[] $barcodes
     * @return array<int, array{barcode:string, order:?int, price:?string, multiple:?bool, second:?string, third:?string, raw:array}>
     */
    public function fetchBuybox(array $barcodes): array
    {
        $barcodes = array_values(array_slice(array_unique(array_filter(array_map('strval', $barcodes), fn($b) => $b !== '')), 0, 10));
        if (!$barcodes) return [];
        if ($this->sid() === '' || ($this->cred['api_key'] ?? '') === '' || ($this->cred['api_secret'] ?? '') === '')
            throw new MarketplaceError(MarketplaceError::CONFIG, 'Trendyol bağlantı bilgileri eksik.');
        $h = ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'Authorization' => 'Basic ' . base64_encode($this->cred['api_key'] . ':' . $this->cred['api_secret']),
            'User-Agent' => $this->sid() . ' - SelfIntegration'];
        $res = $this->send('POST', $this->base() . "/integration/product/sellers/{$this->sid()}/products/buybox-information", $h, [], json_encode(['barcodes' => $barcodes]))->json();
        $list = $res['buyboxInfo'] ?? (array_is_list($res) ? $res : []);
        $num = fn($v) => is_numeric($v) ? (string)$v : null;
        $out = [];
        foreach ((array)$list as $x) {
            if (!is_array($x) || !isset($x['barcode'])) continue;
            $out[] = ['barcode' => (string)$x['barcode'], 'order' => is_numeric($x['buyboxOrder'] ?? null) ? (int)$x['buyboxOrder'] : null, 'price' => $num($x['buyboxPrice'] ?? null),
                'multiple' => isset($x['hasMultipleSeller']) ? (bool)$x['hasMultipleSeller'] : null, 'second' => $num($x['secondBuyboxPrice'] ?? null), 'third' => $num($x['thirdBuyboxPrice'] ?? null), 'raw' => $x];
        }
        return $out;
    }

    /** @return NormalizedTransaction[] */
    public function mapFinance(array $x, string $source, array &$warnings = [], ?string $queriedType = null): array
    {
        $id = (string)($x['id'] ?? '');
        if ($id === '') { $warnings[] = 'Kimliği olmayan Trendyol finans kaydı atlandı.'; return []; }
        $rawType = (string)($x['transactionType'] ?? '');            // gösterim için (Trendyol yanıtta Türkçe etiket döndürür: "Satış")
        // Sınıflandırma anahtarı: SORGULADIĞIMIZ tür (transactionType=Sale). Yanıttaki etiket yerelleştirilmiş olabilir;
        // sorgu türü yoksa (ör. ham kayıttan yeniden işleme) Türkçe etiket kanonik İngilizce ada çevrilir.
        $kind = $queriedType ?? (MarketplaceMapping::canonicalTrendyolType($rawType) ?? $rawType);
        $credit = $this->money($x['credit'] ?? 0, $warnings); $debt = $this->money($x['debt'] ?? 0, $warnings);
        $net = $credit - $debt;
        $desc = self::clean($x['description'] ?? null, 500);
        [$type, $review, $invert] = MarketplaceMapping::classify($this->map, $kind, (string)$desc, $net, $rawType);
        $amount = $invert ? -$net : $net;
        $txDate = self::dt($x['transactionDate'] ?? null) ?? date('Y-m-d H:i:s');
        $due = ($d = self::dt($x['paymentDate'] ?? null)) ? substr($d, 0, 10) : null;
        $pref = trim((string)($x['paymentOrderId'] ?? ''));
        $pref = $pref === '' || $pref === '0' ? null : mb_substr($pref, 0, 80);
        $isPayment = $type === TxType::PAYMENT;
        $paid = $isPayment || $pref !== null;
        $paymentDate = $isPayment ? substr($txDate, 0, 10) : ($paid ? ($due ?? null) : null);
        $feeVatIncl = (bool)($this->map['deduction_vat_included'] ?? true);
        $common = ['orderNumber' => self::clean($x['orderNumber'] ?? null, 80), 'barcode' => self::clean($x['barcode'] ?? null, 120),
            'dueDate' => $isPayment ? null : $due, 'paymentDate' => $paymentDate, 'paymentRef' => $isPayment ? ($pref ?? $id) : $pref, 'isPaid' => $paid,
            'raw' => self::scrubPii($x), 'rawSource' => $source, 'rawId' => $id];
        $out = [new NormalizedTransaction(...$common + ['source' => $source, 'externalId' => $id, 'type' => $type, 'rawType' => mb_substr($rawType, 0, 80) ?: null, 'amount' => $amount, 'txDate' => $txDate,
            'vatIncluded' => in_array($type, TxType::COST_SIDE, true) ? $feeVatIncl : true, 'vatBp' => (int)($this->map['fee_vat_bp'] ?? 2000),
            'description' => $desc, 'needsReview' => $review])];
        // satış/iade/indirim satırındaki komisyon → ayrı COMMISSION hareketi (aynı external_id, farklı tür)
        $signs = (array)($this->map['commission_sign'] ?? []);
        if (isset($signs[$kind]) && isset($x['commissionAmount']) && is_numeric($x['commissionAmount'])) {
            $c = abs($this->money($x['commissionAmount'], $warnings));
            if ($c !== 0) {
                $review = false;
                if ($kind === 'Sale' && isset($x['sellerRevenue']) && is_numeric($x['sellerRevenue']) && abs(($net - $c) - $this->money($x['sellerRevenue'])) > 1) $review = true;
                $rate = isset($x['commissionRate']) && is_numeric($x['commissionRate']) ? ' (%' . $x['commissionRate'] . ')' : '';
                $out[] = new NormalizedTransaction(...$common + ['source' => $source, 'externalId' => $id, 'type' => TxType::COMMISSION, 'rawType' => mb_substr($rawType . ':commissionAmount', 0, 80), 'amount' => (int)$signs[$kind] * $c,
                    'txDate' => $txDate, 'vatIncluded' => (bool)($this->map['commission_vat_included'] ?? true), 'vatBp' => (int)($this->map['fee_vat_bp'] ?? 2000),
                    'description' => 'Komisyon' . $rate, 'needsReview' => $review]);
            }
        }
        return $out;
    }
}
