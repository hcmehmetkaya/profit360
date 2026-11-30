<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Adapters;

use Profit360\Core\Config;
use Profit360\Core\Money;
use Profit360\Modules\Marketplace\Dto\FetchResult;
use Profit360\Modules\Marketplace\Dto\NormalizedLine;
use Profit360\Modules\Marketplace\Dto\NormalizedOrder;
use Profit360\Modules\Marketplace\Dto\NormalizedTransaction;
use Profit360\Modules\Marketplace\Dto\StatusUpdate;
use Profit360\Modules\Marketplace\Dto\Window;
use Profit360\Modules\Marketplace\MarketplaceError;
use Profit360\Modules\Marketplace\MarketplaceMapping;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Hepsiburada satıcı API'leri — uç noktalar ve akış KOBIFIX360 üretim entegrasyonundan (hepsiburada.php):
 *   OMS  https://oms-external[-sit].hepsiburada.com      Finans https://mpfinance-external[-sit].hepsiburada.com
 *   Kimlik: Basic base64(merchantId:servisAnahtarı) + User-Agent = yetkili entegratör kullanıcı adı.
 * Sipariş akışı (her çağrı bir adım, imleçte kaldığı yer):
 *   open      GET /orders/merchantid/{mid}?offset&limit=100        ödemesi alınmış, PAKETLENMEMİŞ kalemler → "O"+sipariş no
 *   packages  GET /packages/merchantid/{mid}?limit=10&Offset        paketler (paket gelince "O" kaydının yerini alır)
 *   status    GET /packages/merchantid/{mid}/{shipped|delivered|undelivered} + /orders/merchantid/{mid}/cancelled  günlük pencereler
 *   detail    GET /orders/merchantid/{mid}/ordernumber/{no}         listede görülüp elimizde olmayan paketler
 * Finans: GET /transactions/merchantid/{mid}?Offset&Limit=100&OrderDateStart&OrderDateEnd (15 günlük, sipariş tarihine göre).
 */
final class HepsiburadaAdapter extends BaseAdapter
{
    public const STATUS = ['Open' => 'CREATED', 'Packaged' => 'PROCESSING', 'Shipped' => 'SHIPPED', 'Delivered' => 'DELIVERED', 'Undelivered' => 'UNDELIVERED', 'Cancelled' => 'CANCELLED'];
    private const KINDS = [['shipped', 'Shipped', 'ShippedDate'], ['delivered', 'Delivered', 'DeliveredDate'], ['undelivered', 'Undelivered', 'UndeliveredDate'], ['cancelled', 'Cancelled', 'cancelDate']];

    /** @var callable(string):bool|null paket bu mağazada kayıtlı mı (SyncService verir) */
    private $knownPackage = null;

    public function code(): string { return 'hepsiburada'; }
    protected function label(): string { return 'Hepsiburada'; }
    protected function authMessage(int $status): string
    {
        return $status === 403
            ? 'Hepsiburada yetkilendirme hatası: entegratör kullanıcı adı mağazada yetkilendirilmemiş (Satıcı paneli → Entegrasyon → Entegratör ekle).'
            : 'Hepsiburada yetkilendirme hatası: Mağaza ID ve servis anahtarını kontrol edin (Satıcı paneli → Hesabım → Bilgilerim → Entegrasyon).';
    }

    public function setPackageLookup(callable $fn): void { $this->knownPackage = $fn; }

    private function mid(): string { return trim((string)($this->cred['merchant_id'] ?? '')); }

    private function host(string $svc): string
    {
        $over = Config::get('marketplace.hb_base');                     // test sunucusu (yalnız geliştirme)
        if ($over) return rtrim((string)$over, '/') . '/' . $svc;
        $sit = !empty($this->cred['_test_env']) ? '-sit' : '';
        return ['oms' => "https://oms-external$sit.hepsiburada.com", 'fin' => "https://mpfinance-external$sit.hepsiburada.com"][$svc];
    }

    private function req(string $svc, string $path, array $query = []): array
    {
        if ($this->mid() === '' || ($this->cred['service_key'] ?? '') === '' || ($this->cred['integrator_user'] ?? '') === '')
            throw new MarketplaceError(MarketplaceError::CONFIG, 'Hepsiburada bağlantı bilgileri eksik.');
        $h = ['Accept' => 'application/json', 'Authorization' => 'Basic ' . base64_encode($this->mid() . ':' . $this->cred['service_key']), 'User-Agent' => (string)$this->cred['integrator_user']];
        return $this->send('GET', $this->host($svc) . $path, $h, $query)->json();
    }

    /** Liste yanıtlarında kayıtlar "items" (ya da "data") altında, bazen doğrudan dizi olarak gelir. */
    private static function items(array $r): array { return array_is_list($r) ? $r : (array)($r['items'] ?? $r['data'] ?? $r['Items'] ?? []); }
    public static function d(int $ts): string { return date('Y-m-d H:i', $ts); }
    public static function dt(mixed $s): ?string { if (!$s || !is_string($s)) return null; $t = strtotime($s); return $t ? date('Y-m-d H:i:s', $t) : null; }

    public function testConnection(): array
    {
        try { $this->req('oms', '/orders/merchantid/' . rawurlencode($this->mid()), ['offset' => 0, 'limit' => 1]); }
        catch (MarketplaceError $e) {
            if ($e->isAuth() || $e->kind === MarketplaceError::CONFIG) return ['ok' => false, 'message' => $e->getMessage()];
            throw $e;
        }
        return ['ok' => true, 'message' => 'Hepsiburada bağlantısı başarılı.', 'seller_id' => $this->mid()];
    }

    public function fetchOrders(Window $w, ?array $c): FetchResult
    {
        $r = new FetchResult();
        $mid = rawurlencode($this->mid());
        $c ??= ['phase' => 'open', 'off' => 0];
        $c += ['off' => 0, 'd' => $w->from, 'k' => 0, 'detail' => [], 'pending' => []];
        $today = date('Y-m-d');
        switch ($c['phase']) {
            case 'open':
                $ls = self::items($this->req('oms', "/orders/merchantid/$mid", ['offset' => $c['off'], 'limit' => 100]));
                foreach ($this->groupOpen($ls, $r->warnings) as $o) $r->orders[] = $o;
                if (count($ls) === 100 && $c['off'] < (int)$this->map['open_offset_max']) $c['off'] += 100; else { $c['phase'] = 'packages'; $c['off'] = 0; }
                break;
            case 'packages':
                $ps = self::items($this->req('oms', "/packages/merchantid/$mid", ['limit' => 10, 'Offset' => $c['off']]));
                foreach ($ps as $p) if (is_array($p) && ($o = $this->mapPackage($p, 'Packaged', $r->warnings))) $r->orders[] = $o;
                if (count($ps) === 10 && $c['off'] < (int)$this->map['packages_offset_max']) $c['off'] += 10; else { $c['phase'] = 'status'; $c['off'] = 0; $c['d'] = $w->from; $c['k'] = 0; }
                break;
            case 'status':
                $end = min($w->to, $today);
                if ($c['d'] > $end) { $c['phase'] = 'detail'; break; }
                [$ep, $st, $dateKey] = self::KINDS[$c['k']];
                $path = $ep === 'cancelled' ? "/orders/merchantid/$mid/cancelled" : "/packages/merchantid/$mid/$ep";
                $xs = self::items($this->req('oms', $path, ['begindate' => $c['d'] . ' 00:00', 'enddate' => $c['d'] . ' 23:59', 'offset' => $c['off'], 'limit' => 50]));
                foreach ($xs as $x) {
                    if (!is_array($x)) continue;
                    if ($ep === 'cancelled') {
                        $on = (string)(self::f($x, 'orderNumber') ?? '');
                        if ($on !== '') $r->statusUpdates[] = new StatusUpdate(null, 'CANCELLED', 'Cancelled', null, $on, ($l = self::f($x, 'lineItemId', 'id')) !== null ? (string)$l : null, true);
                        continue;
                    }
                    $pn = (string)(self::f($x, 'PackageNumber') ?? ''); if ($pn === '') continue;
                    $at = self::dt(self::f($x, $dateKey));
                    if ($this->knownPackage && !($this->knownPackage)($pn)) {
                        foreach ((array)(self::f($x, 'OrderNumbers') ?? [self::f($x, 'OrderNumber')]) as $on) if ($on) $c['detail'][] = (string)$on;
                        $c['pending'][$pn] = [$st, $at];
                        continue;
                    }
                    $r->statusUpdates[] = new StatusUpdate($pn, self::STATUS[$st], $st, $at);
                }
                if (count($xs) === 50) $c['off'] += 50;
                else { $c['off'] = 0; $c['k']++; if ($c['k'] >= count(self::KINDS)) { $c['k'] = 0; $c['d'] = date('Y-m-d', strtotime($c['d'] . ' +1 day')); } }
                break;
            case 'detail':
                $todo = array_values(array_unique($c['detail'])); $n = 0;
                while ($todo && $n < 10) {
                    $on = array_shift($todo); $n++;
                    try { foreach ($this->fetchOrderDetail($on, $c['pending'], $r->warnings) as $o) $r->orders[] = $o; }
                    catch (MarketplaceError $e) { if ($e->isAuth() || $e->kind === MarketplaceError::RATE_LIMIT) throw $e; $r->warnings[] = 'Hepsiburada sipariş ayrıntısı alınamadı: ' . $e->getMessage(); }
                }
                $c['detail'] = $todo;
                if (!$todo) {
                    foreach ($c['pending'] as $pn => [$st, $at]) $r->statusUpdates[] = new StatusUpdate((string)$pn, self::STATUS[$st] ?? null, $st, $at);
                    $c = null;
                }
                break;
            default:
                $c = null;
        }
        $r->nextCursor = $c;
        $r->apiCalls = $this->takeCalls();
        return $r;
    }

    public function mapLine(array $l, int $i, array &$warnings = []): NormalizedLine
    {
        $q = max(1, (int)(self::f($l, 'quantity') ?? 1));
        $total = $this->money(self::f($l, 'totalPrice', 'merchantTotalPrice'), $warnings);
        $unit = $this->money(self::f($l, 'unitPrice', 'price', 'merchantUnitPrice'), $warnings);
        if ($total === 0) $total = $unit * $q;
        if ($unit === 0 || $unit * $q < $total) $unit = Money::mulDiv($total, 1, $q);
        $gap = max(0, $unit * $q - $total);
        [$sd, $md] = ($this->map['price_gap_funded_by'] ?? 'seller') === 'marketplace' ? [0, $gap] : [$gap, 0];
        $comm = $this->money(self::f($l, 'commission'), $warnings);
        $st = (string)(self::f($l, 'status') ?? '');
        $id = self::f($l, 'id', 'lineItemId');
        $sku = self::clean(self::f($l, 'merchantSKU', 'merchantSku'), 120); $bc = self::clean(self::f($l, 'productBarcode'), 120);
        return new NormalizedLine(
            externalLineId: $id !== null ? (string)$id : 'i:' . ($bc ?? $sku ?? 'x') . ':' . $i, sku: $sku, barcode: $bc,
            name: self::clean(self::f($l, 'name', 'productName')), qty: $q, unitPrice: $unit, sellerDiscount: $sd, marketplaceDiscount: $md,
            vatBp: $this->vatFrom($l), commissionBp: $comm > 0 && $total > 0 ? Money::ratioBp($comm, $total) : null,
            cancelledQty: strcasecmp($st, 'Cancelled') === 0 ? $q : 0, returnedQty: 0, rawStatus: $st ?: null);
    }

    /** Paketlenmemiş kalemler siparişe göre gruplanır ("O" + sipariş no). */
    public function groupOpen(array $lines, array &$warnings = []): array
    {
        $by = [];
        foreach ($lines as $l) {
            if (!is_array($l)) continue;
            if (trim((string)(self::f($l, 'packageNumber') ?? '')) !== '') continue;   // paketli kalem: paket listesinden gelir
            $on = (string)(self::f($l, 'orderNumber') ?? ''); if ($on === '') continue;
            $a = (array)(self::f($l, 'shippingAddress') ?? []);
            $by[$on] ??= ['date' => self::dt(self::f($l, 'orderDate')), 'city' => self::clean(self::f($a, 'city'), 80), 'cargo' => self::clean(self::f($l, 'cargoCompany'), 80), 'lines' => [], 'raw' => []];
            $by[$on]['lines'][] = $this->mapLine($l, count($by[$on]['lines']), $warnings);
            $by[$on]['raw'][] = self::scrubPii($l);
        }
        $out = [];
        foreach ($by as $on => $p) {
            if (!$p['date']) { $warnings[] = 'Tarihi olmayan Hepsiburada siparişi atlandı.'; continue; }
            $out[] = new NormalizedOrder(externalKey: 'O' . $on, orderNumber: (string)$on, orderDate: $p['date'], status: 'CREATED', rawStatus: 'Open', lines: $p['lines'],
                customerCity: $p['city'], cargoProvider: $p['cargo'], raw: ['orderNumber' => (string)$on, 'items' => $p['raw']], rawSource: 'hepsiburada.order', statusAuthoritative: false, provisional: true);
        }
        return $out;
    }

    public function mapPackage(array $p, string $rawStatus, array &$warnings = [], bool $authoritative = false): ?NormalizedOrder
    {
        $pn = (string)(self::f($p, 'packageNumber', 'PackageNumber') ?? ''); if ($pn === '') return null;
        $items = array_values(array_filter((array)(self::f($p, 'items', 'lineItems') ?? []), 'is_array'));
        $on = (string)(self::f($p, 'orderNumber') ?? ($items ? self::f($items[0], 'orderNumber') : '') ?? '');
        $date = self::dt(self::f($p, 'orderDate') ?? ($items ? self::f($items[0], 'orderDate') : null));
        if ($on === '' || !$date) { $warnings[] = 'Sipariş numarası ya da tarihi olmayan Hepsiburada paketi atlandı.'; return null; }
        $lines = []; foreach ($items as $i => $l) $lines[] = $this->mapLine($l, $i, $warnings);
        $status = self::STATUS[$rawStatus] ?? 'PROCESSING';
        if ($lines && !array_filter($lines, fn($l) => $l->cancelledQty < $l->qty)) $status = 'CANCELLED';
        return new NormalizedOrder(externalKey: $pn, orderNumber: $on, orderDate: $date, status: $status, rawStatus: $rawStatus, lines: $lines,
            customerCity: self::clean(self::f($p, 'shippingCity'), 80), cargoProvider: self::clean(self::f($p, 'cargoCompany'), 80),
            raw: self::scrubPii($p), rawSource: 'hepsiburada.package', supersedes: ['O' . $on], statusAuthoritative: $authoritative || $status === 'CANCELLED');
    }

    /** Paket listede yoksa sipariş detayından (kalemler) oluşturulur; bekleyen durum varsa uygulanır. */
    private function fetchOrderDetail(string $on, array $pending, array &$warnings): array
    {
        $o = $this->req('oms', '/orders/merchantid/' . rawurlencode($this->mid()) . '/ordernumber/' . rawurlencode($on));
        $a = (array)(self::f($o, 'deliveryAddress') ?? []); $by = [];
        foreach ((array)(self::f($o, 'items') ?? []) as $l) if (is_array($l)) { $pn = (string)(self::f($l, 'packageNumber') ?? ''); $by[$pn !== '' ? $pn : 'O' . $on][] = $l; }
        $out = [];
        $date = self::dt(self::f($o, 'createdDate'));
        foreach ($by as $id => $ls) {
            $id = (string)$id;
            $lines = []; foreach ($ls as $i => $l) $lines[] = $this->mapLine($l, $i, $warnings);
            $d = $date ?? self::dt(self::f($ls[0], 'orderDate'));
            if (!$d) continue;
            $isOpen = $id[0] === 'O' && $id === 'O' . $on;
            $pst = $pending[$id][0] ?? null;
            $status = $pst ? (self::STATUS[$pst] ?? 'PROCESSING') : ($isOpen ? 'CREATED' : 'PROCESSING');
            if ($lines && !array_filter($lines, fn($l) => $l->cancelledQty < $l->qty)) $status = 'CANCELLED';
            $out[] = new NormalizedOrder(externalKey: $id, orderNumber: $on, orderDate: $d, status: $status, rawStatus: $pst ?? ($isOpen ? 'Open' : 'Packaged'), lines: $lines,
                customerCity: self::clean(self::f($a, 'city'), 80), cargoProvider: self::clean(self::f($ls[0], 'cargoCompany'), 80),
                deliveredAt: $pst === 'Delivered' ? ($pending[$id][1] ?? null) : null,
                raw: ['orderNumber' => $on, 'packageKey' => $id, 'order' => self::scrubPii($o)], rawSource: 'hepsiburada.order_detail',
                supersedes: $isOpen ? [] : ['O' . $on], statusAuthoritative: $pst !== null || $status === 'CANCELLED', provisional: $isOpen);
        }
        return $out;
    }

    public function fetchFinance(Window $w, ?array $cursor): FetchResult
    {
        $r = new FetchResult();
        $page = (int)($cursor['page'] ?? 0);
        $xs = self::items($this->req('fin', '/transactions/merchantid/' . rawurlencode($this->mid()), ['Offset' => $page * 100, 'Limit' => 100, 'OrderDateStart' => $w->from, 'OrderDateEnd' => $w->to]));
        foreach ($xs as $x) if (is_array($x) && ($t = $this->mapFinance($x, $r->warnings))) $r->transactions[] = $t;
        $r->nextCursor = count($xs) === 100 && $page < (int)$this->map['finance_max_pages'] ? ['page' => $page + 1] : null;
        $r->apiCalls = $this->takeCalls();
        return $r;
    }

    public function mapFinance(array $x, array &$warnings = []): ?NormalizedTransaction
    {
        $id = (string)(self::f($x, 'id') ?? '');
        if ($id === '') { $warnings[] = 'Kimliği olmayan Hepsiburada finans kaydı atlandı.'; return null; }
        $rawType = (string)(self::f($x, 'transactionType') ?? ''); $cat = (string)(self::f($x, 'transactionTypeCategory') ?? '');
        $field = (string)($this->map['amount_field'] ?? 'amount');
        $amt = $this->money(self::f($x, $field) ?? self::f($x, 'amount'), $warnings);
        $inc = self::f($x, 'isIncome');
        if ($inc === false || $inc === 'false') $amt = -abs($amt); elseif ($inc === true || $inc === 'true') $amt = abs($amt);
        [$type, $review, $invert] = MarketplaceMapping::classify($this->map, $rawType, trim($rawType . ' ' . $cat), $amt);
        if ($invert) $amt = -$amt;
        $txDate = self::dt(self::f($x, 'orderDate')) ?? self::dt(self::f($x, 'dueDate')) ?? date('Y-m-d H:i:s');
        $due = ($d = self::dt(self::f($x, 'dueDate'))) ? substr($d, 0, 10) : null;
        $pay = ($d = self::dt(self::f($x, 'paymentDate'))) ? substr($d, 0, 10) : null;
        $qty = self::f($x, 'quantity');
        return new NormalizedTransaction(
            source: 'hepsiburada.transaction', externalId: $id, type: $type, rawType: mb_substr(trim($rawType . ($cat !== '' ? " / $cat" : '')), 0, 80) ?: null, amount: $amt, txDate: $txDate,
            vatIncluded: in_array($type, TxType::COST_SIDE, true) ? (bool)($this->map['fee_vat_included'] ?? true) : true, vatBp: (int)($this->map['fee_vat_bp'] ?? 2000),
            orderNumber: self::clean(self::f($x, 'orderNumber'), 80), packageKey: self::clean(self::f($x, 'packageNumber'), 120), barcode: null,
            description: self::clean(trim($rawType . ($cat !== '' ? " — $cat" : '') . (($pn = self::f($x, 'productName')) ? ": $pn" : '')), 500),
            dueDate: $due, paymentDate: $pay !== null && $pay <= date('Y-m-d') ? $pay : null, paymentRef: $type === TxType::PAYMENT ? $id : null,
            isPaid: $type === TxType::PAYMENT || ($pay !== null && $pay <= date('Y-m-d')), needsReview: $review, raw: self::scrubPii($x), rawSource: 'hepsiburada.transaction', rawId: $id,
            returnQty: $type === TxType::RETURN && is_numeric($qty) && (int)$qty > 0 ? (int)$qty : null, sku: self::clean(self::f($x, 'sku'), 120));
    }
}
