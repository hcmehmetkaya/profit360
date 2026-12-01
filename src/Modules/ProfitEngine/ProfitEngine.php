<?php
declare(strict_types=1);

namespace Profit360\Modules\ProfitEngine;

use InvalidArgumentException;
use Profit360\Core\Money;

/**
 * PROFIT ENGINE — merkezi, saf (veritabanına dokunmayan), sürümlendirilmiş kârlılık hesaplayıcısı.
 *
 * İlkeler (docs/PROFIT_ENGINE.md):
 *  1. Tüm tutarlar kuruş (int); oranlar baz puan. Kayan nokta yok.
 *  2. Gelir SİPARİŞ KALEMLERİNDEN hesaplanır; satış/iade/indirim hakediş hareketleri yalnız doğrulama ve mutabakat içindir
 *     (aynı gelirin iki kez sayılmasını önler).
 *  3. Giderler gerçek finans hareketinden gelir; yoksa kural tabanlı TAHMİN kullanılır ve izde "estimated" olarak işaretlenir.
 *  4. Kâr KDV HARİÇ esasa göre hesaplanır: satıştaki hesaplanan KDV ve giderlerdeki indirilecek KDV kâr değildir.
 *  5. Stopaj gider değildir (mahsup edilebilir vergi alacağı); ödeme (PAYMENT) nakit hareketidir, kâr değildir.
 *  6. Maliyeti bilinmeyen ürün SIFIR KABUL EDİLMEZ: sipariş INCOMPLETE olur, katkı kârı null döner.
 *  7. Her bileşen izlenebilir: trace[] hangi hareketten / hangi kuraldan geldiğini söyler.
 */
final class ProfitEngine
{
    public const VERSION = 'PE-1.3.0';

    public const ESTIMATED = 'ESTIMATED';     // tahmini
    public const FINALIZED = 'FINALIZED';     // kesinleşmiş (tüm giderler gerçek hareketlerden)
    public const RECONCILED = 'RECONCILED';   // mutabakatı tamamlanmış (ödeme alındı ve beklenenle uyumlu)
    public const INCOMPLETE = 'INCOMPLETE';   // eksik verili (maliyet / ürün eşleşmesi yok)

    public const STATUS_LABELS = [self::ESTIMATED => 'Tahmini', self::FINALIZED => 'Kesinleşmiş', self::RECONCILED => 'Mutabakatı tamamlanmış', self::INCOMPLETE => 'Eksik verili'];

    public const DEFAULT_RULES = [
        'commission_bp' => null,                 // kalem bazlı oran yoksa kullanılacak varsayılan (null = tahmin yapılamaz → kural eksik)
        'commission_base' => 'after_seller_discount', // after_seller_discount | after_all_discounts | gross
        'fee_vat_bp' => 2000,                    // pazaryeri faturalarının (komisyon, kargo, hizmet) KDV oranı
        'fees_include_vat' => true,              // pazaryeri kesinti tutarları KDV dahil mi
        'shipping_estimate' => null,             // paket başı tahmini kargo (KDV dahil, kuruş)
        'shipping_estimate_note' => null,        // tahminin kaynağı (ör. ürünün geçmiş gerçek kargo ortalaması) — iz açıklaması
        'service_fee_estimate' => null,          // sipariş başı tahmini hizmet bedeli (KDV dahil, kuruş)
        'packaging_per_order' => 0,              // sipariş başı ambalaj (KDV hariç, kuruş) — ürün maliyetindeki ambalaja ek
        'return_shipping_estimate' => null,      // iade başı tahmini iade kargosu (KDV dahil, kuruş)
        'return_handling_cost' => 0,             // iade başı işlem maliyeti (KDV hariç, kuruş)
        'default_resellable' => true,            // iade edilen ürün varsayılan olarak yeniden satılabilir mi
        'reconcile_tolerance' => 100,            // beklenen / gerçekleşen ödeme farkı toleransı (kuruş)
        'settled_revenue_max_diff_pct' => 30,    // satış hakedişi kalem gelirinden bu oranda fazla saparsa otomatik uygulanmaz → inceleme
        'today' => null,                         // Y-m-d; test edilebilirlik için dışarıdan verilir
    ];

    /**
     * @param array $in [
     *   'order' => ['id','order_number','order_date','status','package_count'?],
     *   'lines' => [['id','sku','barcode','product_id','qty','unit_price','seller_discount','marketplace_discount','vat_bp',
     *               'cancelled_qty','returned_qty','return_resellable'?,'commission_bp'?]],
     *   'costs' => [lineId => ['unit_cost' => int|null (KDV hariç), 'cost_version_id' => ?int]],
     *   'transactions' => [['id','type','amount','vat_included'?,'vat_bp'?,'barcode'?,'payment_date'?,'paid'?]],
     *   'ads' => [lineId => int (KDV hariç, dağıtılmış reklam)],
     *   'rules' => DEFAULT_RULES override
     * ]
     */
    public function calculate(array $in): array
    {
        $order = $in['order'] ?? throw new InvalidArgumentException('order gerekli');
        $rules = array_replace(self::DEFAULT_RULES, $in['rules'] ?? []);
        $today = $rules['today'] ?? date('Y-m-d');
        $linesIn = $in['lines'] ?? [];
        $costs = $in['costs'] ?? [];
        $ads = $in['ads'] ?? [];
        $txs = $in['transactions'] ?? [];
        $trace = []; $missing = []; $flags = []; $estimated = false;

        // ------------------------------------------------ 1. Kalemler: gelir, KDV, maliyet
        $L = [];
        foreach ($linesIn as $l) {
            $id = $l['id'];
            $qty = (int)$l['qty'];
            if ($qty <= 0) throw new InvalidArgumentException("Kalem $id: adet pozitif olmalı");
            $cancel = max(0, min($qty, (int)($l['cancelled_qty'] ?? 0)));
            $ret = max(0, min($qty - $cancel, (int)($l['returned_qty'] ?? 0)));
            $kept = $qty - $cancel - $ret;
            $vat = (int)($l['vat_bp'] ?? 2000);
            $unit = (int)$l['unit_price'];                       // KDV dahil liste birim fiyatı
            $gross = $unit * $qty;
            $sd = (int)($l['seller_discount'] ?? 0);             // satır toplamı, KDV dahil
            $md = (int)($l['marketplace_discount'] ?? 0);
            // satıcı geliri: brüt − satıcı indirimi (pazaryerinin karşıladığı indirim satıcı gelirini azaltmaz)
            $sellerFull = $gross - $sd;
            [$sellerKept] = array_values(Money::allocate($sellerFull, ['k' => $kept, 'o' => $qty - $kept]));
            $grossKept = intdiv($gross * $kept, $qty);
            $netKept = Money::exVat($sellerKept, $vat);
            $commBase = match ($rules['commission_base']) {
                'gross' => $unit * $kept,
                'after_all_discounts' => $sellerKept - Money::mulDiv($md, $kept, $qty),
                default => $sellerKept,
            };
            $c = $costs[$id] ?? null;
            $unitCost = $c['unit_cost'] ?? null;
            $resellable = $l['return_resellable'] ?? $rules['default_resellable'];
            $needCost = $kept > 0 || ($ret > 0 && !$resellable);
            if ($unitCost === null && $needCost) { $missing[] = 'cost:' . ($l['sku'] ?: $l['barcode'] ?: $id); }
            if (empty($l['product_id'])) { $missing[] = 'product:' . ($l['sku'] ?: $l['barcode'] ?: $id); }
            $L[$id] = [
                'id' => $id, 'sku' => $l['sku'] ?? '', 'barcode' => $l['barcode'] ?? '', 'qty' => $qty, 'cancelled_qty' => $cancel, 'returned_qty' => $ret, 'kept_qty' => $kept,
                'vat_bp' => $vat, 'gross_sales' => $gross, 'seller_discount' => $sd, 'marketplace_discount' => $md,
                'sales_incl_vat' => $sellerKept, 'output_vat' => $sellerKept - $netKept, 'net_sales' => $netKept, 'gross_kept' => $grossKept,
                'commission_base' => max(0, $commBase), 'commission_bp' => $l['commission_bp'] ?? $rules['commission_bp'],
                'unit_cost' => $unitCost, 'cost_version_id' => $c['cost_version_id'] ?? null,
                'product_cost' => $unitCost === null ? null : $unitCost * $kept,
                'return_resellable' => (bool)$resellable,
                'commission' => 0, 'shipping' => 0, 'service_fee' => 0, 'packaging' => 0, 'return_cost' => 0, 'ad_cost' => (int)($ads[$id] ?? 0), 'other_direct' => 0,
                'commission_incl' => 0,
            ];
            if ($ret > 0) {
                $wo = (!$resellable && $unitCost !== null) ? $unitCost * $ret : 0;
                if ($wo) { $L[$id]['return_cost'] += $wo; $trace[] = $this->t('return_cost', $wo, 'rule', [], "İade edilen $ret adet yeniden satılamaz: maliyet zarar yazıldı", $id); }
            }
            if ($L[$id]['ad_cost']) $trace[] = $this->t('ad_cost', $L[$id]['ad_cost'], 'allocated', [], 'Reklam gideri satış payına göre dağıtıldı', $id);
            if ($sd) $trace[] = $this->t('seller_discount', $sd, 'actual', [], 'Satıcı tarafından karşılanan indirim (gelirden düşer)', $id);
            if ($md) $trace[] = $this->t('marketplace_discount', $md, 'actual', [], 'Pazaryeri tarafından karşılanan indirim (satıcı gelirini azaltmaz)', $id);
        }
        $lineIds = array_keys($L);
        $keptAny = array_sum(array_column($L, 'kept_qty')) > 0;
        $retAny = array_sum(array_column($L, 'returned_qty')) > 0;
        $shippedAny = $keptAny || $retAny;                                    // tamamen iptal edilen sipariş gönderilmemiştir
        $weights = array_combine($lineIds, array_map(fn($x) => max(0, $x['sales_incl_vat']) ?: $x['gross_sales'], $L)) ?: [];

        // ------------------------------------------------ 2. Gerçek finans hareketlerini grupla
        $byType = []; $pendingIncl = 0; $revenueTx = 0; $revIds = []; $hasSale = false; $withholding = 0; $paid = 0; $allPaid = true; $settleNet = 0; $hasSettlement = false;
        foreach ($txs as $tx) {
            $type = (string)$tx['type'];
            if (!TxType::valid($type)) throw new InvalidArgumentException("Bilinmeyen hareket türü: $type");
            $amt = (int)$tx['amount'];
            if ($type === TxType::INFO) continue;                               // bilgi amaçlı: kâr ve hakediş dışı
            if ($type === TxType::PAYMENT) { $paid += $amt; continue; }
            $hasSettlement = true; $settleNet += $amt;
            if (empty($tx['paid']) && empty($tx['payment_date'])) $allPaid = false;
            elseif (!empty($tx['payment_date']) && $tx['payment_date'] > $today && empty($tx['paid'])) $allPaid = false;
            if ($type === TxType::WITHHOLDING) { $withholding += -$amt; $trace[] = $this->t('withholding', -$amt, 'actual', [$tx['id']], 'Stopaj: gider değil, mahsup edilebilir vergi alacağı'); continue; }
            if (in_array($type, TxType::REVENUE_SIDE, true)) { $revenueTx += $amt; $revIds[] = $tx['id']; if ($type === TxType::SALE) $hasSale = true; continue; }
            $byType[$type][] = $tx;
        }

        // ------------------------------------------------ 2b. Gerçekleşen satıcı geliri (PE-1.2.0)
        // Satıcı geliri kalem verisinden gelir (Trendyol: liste fiyatı − satıcı indirimi, kupon dahil — HİKWO ile doğrulandı).
        // Satış hakedişi kalemin göstermediği EK satıcı kesintisi içeriyorsa (hakediş geliri daha DÜŞÜKse) hakediş esas alınır.
        // Hakediş daha YÜKSEKse uygulanmaz: kupon / indirim hakedişe sonradan düşebilir (sipariş 11867290381) → fark yalnız işaretlenir.
        $revenueSettled = false;
        $lineRevenue = array_sum(array_column($L, 'sales_incl_vat'));
        if ($hasSale && $revenueTx > $lineRevenue + (int)$rules['reconcile_tolerance']) $flags[] = 'settlement_revenue_pending';
        if ($hasSale && $revenueTx < $lineRevenue) {
            $delta = $revenueTx - $lineRevenue;
            $tooBig = $revenueTx < 0 || ($lineRevenue > 0 && abs($delta) * 100 > $lineRevenue * (int)$rules['settled_revenue_max_diff_pct']);
            if (!$tooBig) {
                $w = array_map(fn($x) => max(0, $x['sales_incl_vat']), $L);
                foreach (Money::allocate($delta, $w) as $id => $d) {
                    $L[$id]['sales_incl_vat'] += $d;
                    $net = Money::exVat($L[$id]['sales_incl_vat'], $L[$id]['vat_bp']);
                    $L[$id]['output_vat'] = $L[$id]['sales_incl_vat'] - $net; $L[$id]['net_sales'] = $net;
                    if ($d < 0) $L[$id]['seller_discount'] += -$d;
                }
                $trace[] = $this->t('settled_revenue', $delta, 'actual', $revIds, 'Satıcı geliri satış hakedişine göre düzeltildi (hakedişteki kupon / indirim farkı)');
                $revenueSettled = true;
            }
        }
        $weights = array_combine($lineIds, array_map(fn($x) => max(0, $x['sales_incl_vat']) ?: $x['gross_sales'], $L)) ?: [];

        // ------------------------------------------------ 3. Komisyon
        $commTx = array_merge($byType[TxType::COMMISSION] ?? []);
        if ($commTx) {
            $unassigned = [];
            foreach ($commTx as $tx) {
                $incl = -(int)$tx['amount'];
                $target = $this->matchLine($L, $tx);
                if ($target !== null) $L[$target]['commission_incl'] += $incl; else $unassigned[] = $tx;
                $trace[] = $this->t('commission', $this->ex($incl, $tx, $rules), 'actual', [$tx['id']], 'Pazaryeri komisyon hareketi', $target);
            }
            foreach ($unassigned as $tx) foreach (Money::allocate(-(int)$tx['amount'], $weights) as $id => $a) $L[$id]['commission_incl'] += $a;
            foreach ($L as $id => $x) $L[$id]['commission'] = $this->exAmt($x['commission_incl'], $rules['fees_include_vat'], $rules['fee_vat_bp']);
        } else {
            foreach ($L as $id => $x) {
                if ($x['kept_qty'] === 0) continue;
                if ($x['commission_bp'] === null) { $missing[] = 'commission_rule:' . ($x['sku'] ?: $id); continue; }
                $incl = Money::pct($x['commission_base'], (int)$x['commission_bp']);
                $L[$id]['commission_incl'] = $incl;
                $L[$id]['commission'] = $this->exAmt($incl, $rules['fees_include_vat'], $rules['fee_vat_bp']);
                $estimated = true; $pendingIncl += $incl;
                $trace[] = $this->t('commission', $L[$id]['commission'], 'estimated', [], 'Tahmini komisyon: ' . Money::bpToDecimal((int)$x['commission_bp']) . '% × ' . Money::toDecimal($x['commission_base']), $id);
            }
        }

        // ------------------------------------------------ 4. Sipariş seviyesindeki giderler (gerçek ya da tahmin) → kalemlere dağıtım
        $orderLevel = [
            'shipping' => [TxType::SHIPPING, $shippedAny ? $this->times($rules['shipping_estimate'], (int)($order['package_count'] ?? 1)) : 0, $rules['shipping_estimate_note'] ?? 'Tahmini kargo (paket başı kural)'],
            'service_fee' => [TxType::SERVICE_FEE, $shippedAny ? $rules['service_fee_estimate'] : 0, 'Tahmini hizmet bedeli (sipariş başı kural)'],
        ];
        foreach ($orderLevel as $comp => [$type, $estIncl, $label]) {
            $list = $byType[$type] ?? [];
            if ($list) {
                foreach ($list as $tx) {
                    $ex = $this->ex(-(int)$tx['amount'], $tx, $rules);
                    $target = $this->matchLine($L, $tx);
                    if ($target !== null) $L[$target][$comp] += $ex;
                    else foreach (Money::allocate($ex, $weights) as $id => $a) $L[$id][$comp] += $a;
                    $trace[] = $this->t($comp, $ex, 'actual', [$tx['id']], TxType::LABELS[$type] . ' hareketi', $target);
                }
            } elseif ($estIncl === null) {
                if ($shippedAny) $missing[] = $comp . '_rule';
            } elseif ($estIncl > 0) {
                $pendingIncl += (int)$estIncl;                                    // henüz kesilmemiş kesinti: beklenen hakedişten düşülür
                $ex = $this->exAmt((int)$estIncl, true, $rules['fee_vat_bp']);
                foreach (Money::allocate($ex, $weights) as $id => $a) $L[$id][$comp] += $a;
                $estimated = true;
                $trace[] = $this->t($comp, $ex, 'estimated', [], $label);
            }
        }
        // iade kargosu
        if ($retAny) {
            $list = $byType[TxType::RETURN_SHIPPING] ?? [];
            if ($list) {
                foreach ($list as $tx) {
                    $ex = $this->ex(-(int)$tx['amount'], $tx, $rules);
                    $target = $this->matchLine($L, $tx);
                    $rw = array_map(fn($x) => $x['returned_qty'], $L);
                    if ($target !== null) $L[$target]['return_cost'] += $ex; else foreach (Money::allocate($ex, $rw) as $id => $a) $L[$id]['return_cost'] += $a;
                    $trace[] = $this->t('return_cost', $ex, 'actual', [$tx['id']], 'İade kargo hareketi', $target);
                }
            } elseif ($rules['return_shipping_estimate'] !== null) {
                $pendingIncl += (int)$rules['return_shipping_estimate'];
                $ex = $this->exAmt((int)$rules['return_shipping_estimate'], true, $rules['fee_vat_bp']);
                foreach (Money::allocate($ex, array_map(fn($x) => $x['returned_qty'], $L)) as $id => $a) $L[$id]['return_cost'] += $a;
                $estimated = true;
                $trace[] = $this->t('return_cost', $ex, 'estimated', [], 'Tahmini iade kargosu');
            } else {
                $missing[] = 'return_shipping_rule';
            }
            if ((int)$rules['return_handling_cost'] > 0) {
                foreach (Money::allocate((int)$rules['return_handling_cost'], array_map(fn($x) => $x['returned_qty'], $L)) as $id => $a) $L[$id]['return_cost'] += $a;
                $trace[] = $this->t('return_cost', (int)$rules['return_handling_cost'], 'rule', [], 'İade işlem maliyeti (kural)');
            }
        }
        // ambalaj (sipariş başı)
        if ($shippedAny && (int)$rules['packaging_per_order'] > 0) {
            foreach (Money::allocate((int)$rules['packaging_per_order'], $weights) as $id => $a) $L[$id]['packaging'] += $a;
            $trace[] = $this->t('packaging', (int)$rules['packaging_per_order'], 'rule', [], 'Sipariş başı ambalaj maliyeti');
        }
        // diğer doğrudan kesintiler/alacaklar (yalnız gerçek)
        foreach ([TxType::PENALTY, TxType::OTHER_DEDUCTION, TxType::OTHER_CREDIT, TxType::AD_SPEND] as $type) {
            foreach ($byType[$type] ?? [] as $tx) {
                // Güvenlik ağı: sınıflandırılamamış ve incelenmemiş ALACAK kârı artırmaz (nakit/hakedişte görünür, kâra inceleme sonrası girer).
                if ($type === TxType::OTHER_CREDIT && !empty($tx['needs_review']) && (int)$tx['amount'] > 0) {
                    $flags[] = 'unclassified_credit_excluded';
                    $trace[] = $this->t('other_direct', 0, 'rule', [$tx['id']], 'Sınıflandırılamayan alacak kâra katılmadı (inceleme gerekli): ' . Money::toDecimal((int)$tx['amount']));
                    continue;
                }
                $ex = $this->ex(-(int)$tx['amount'], $tx, $rules);
                $comp = $type === TxType::AD_SPEND ? 'ad_cost' : 'other_direct';
                $target = $this->matchLine($L, $tx);
                if ($target !== null) $L[$target][$comp] += $ex; else foreach (Money::allocate($ex, $weights) as $id => $a) $L[$id][$comp] += $a;
                $trace[] = $this->t($comp, $ex, 'actual', [$tx['id']], TxType::LABELS[$type] . (!empty($tx['description']) ? ': ' . $tx['description'] : ''), $target);
                if ($type === TxType::OTHER_DEDUCTION) $flags[] = 'unclassified_deduction';
            }
        }

        // ------------------------------------------------ 5. Kalem ve sipariş sonuçları
        $costKeys = ['product_cost', 'commission', 'shipping', 'service_fee', 'packaging', 'return_cost', 'ad_cost', 'other_direct'];
        $incomplete = (bool)array_filter($missing, fn($m) => str_starts_with($m, 'cost:') || str_starts_with($m, 'product:') || str_starts_with($m, 'commission_rule') || str_ends_with($m, '_rule'));
        foreach ($L as $id => $x) {
            $lineIncomplete = $x['product_cost'] === null && ($x['kept_qty'] > 0 || ($x['returned_qty'] > 0 && !$x['return_resellable']));
            if ($x['product_cost'] === null && !$lineIncomplete) $L[$id]['product_cost'] = 0;   // satılmayan/iade edilip stoğa dönen: maliyet doğmaz
            $total = 0; foreach ($costKeys as $k) $total += (int)$L[$id][$k];
            $L[$id]['total_cost'] = $lineIncomplete ? null : $total;
            $L[$id]['contribution_profit'] = $lineIncomplete ? null : $x['net_sales'] - $total;
            $L[$id]['contribution_margin_bp'] = $lineIncomplete ? null : Money::ratioBp($x['net_sales'] - $total, $x['net_sales']);
            $L[$id]['incomplete'] = $lineIncomplete;
            unset($L[$id]['commission_incl']);
        }
        $sum = fn(string $k) => array_sum(array_map(fn($x) => (int)$x[$k], $L));
        $tot = [];
        foreach (['gross_sales', 'seller_discount', 'marketplace_discount', 'sales_incl_vat', 'output_vat', 'net_sales', ...$costKeys] as $k) $tot[$k] = $sum($k);
        $tot['product_cost'] = $incomplete ? null : $tot['product_cost'];
        $tot['total_cost'] = $incomplete ? null : array_sum(array_map(fn($k) => (int)$tot[$k], $costKeys));
        $tot['contribution_profit'] = $incomplete ? null : $tot['net_sales'] - $tot['total_cost'];
        $tot['contribution_margin_bp'] = $incomplete ? null : Money::ratioBp($tot['contribution_profit'], $tot['net_sales']);
        $tot['withholding'] = $withholding;
        $tot['units_sold'] = $sum('kept_qty'); $tot['units_returned'] = $sum('returned_qty'); $tot['units_cancelled'] = $sum('cancelled_qty');

        // ------------------------------------------------ 6. Hakediş (nakit) — kârdan ayrı
        if ($hasSettlement) {
            // gerçekleşen hakediş hareketlerinin net toplamı − henüz kesilmemiş kesintilerin tahmini (kargo, hizmet bedeli…; KDV dahil)
            $expected = $settleNet - $pendingIncl;
            $expBasis = $pendingIncl > 0 ? 'partial' : 'actual';
            if ($revenueTx !== 0 && !$revenueSettled && $revenueTx < $tot['sales_incl_vat']) {
                // satış hakedişleri (+ pazaryeri indirim katkısı) satıcı geliriyle eşleşmeli; eşleşmezse inceleme işareti
                $diff = $revenueTx - $tot['sales_incl_vat'];
                if (abs($diff) > (int)$rules['reconcile_tolerance']) $flags[] = 'revenue_mismatch';
            }
        } else {
            $deduct = 0;
            foreach ($L as $x) foreach (['commission', 'shipping', 'service_fee', 'other_direct'] as $k) $deduct += $this->incl((int)$x[$k], $rules);
            $retShipIncl = $retAny && $rules['return_shipping_estimate'] !== null ? (int)$rules['return_shipping_estimate'] : 0;
            $expected = $tot['sales_incl_vat'] - $deduct - $retShipIncl;
            $expBasis = 'estimated';
        }
        $tot['expected_payout'] = $expected;
        $tot['paid_amount'] = $paid;
        $tot['payout_difference'] = $paid !== 0 ? $paid - $expected : null;

        // ------------------------------------------------ 7. Durum
        if ($incomplete) $status = self::INCOMPLETE;
        elseif ($estimated || !$hasSettlement) $status = self::ESTIMATED;
        elseif ($allPaid && ($paid === 0 || abs($paid - $expected) <= (int)$rules['reconcile_tolerance'])) $status = self::RECONCILED;
        else $status = self::FINALIZED;
        if ($paid !== 0 && abs($paid - $expected) > (int)$rules['reconcile_tolerance']) $flags[] = 'payout_mismatch';

        return [
            'engine_version' => self::VERSION,
            'order_id' => $order['id'] ?? null,
            'status' => $status,
            'expected_payout_basis' => $expBasis,
            'missing' => array_values(array_unique($missing)),
            'flags' => array_values(array_unique($flags)),
            'totals' => $tot,
            'lines' => array_values($L),
            'trace' => $trace,
        ];
    }

    /** Birden fazla hesap sonucunu toplar (rapor ve özet tabloları için). Eksik verili siparişler kâr toplamına KATILMAZ, sayılır. */
    public static function aggregate(iterable $results): array
    {
        $keys = ['gross_sales', 'seller_discount', 'marketplace_discount', 'sales_incl_vat', 'output_vat', 'net_sales', 'product_cost', 'commission', 'shipping',
            'service_fee', 'packaging', 'return_cost', 'ad_cost', 'other_direct', 'total_cost', 'contribution_profit', 'withholding', 'expected_payout', 'paid_amount', 'units_sold', 'units_returned'];
        $a = array_fill_keys($keys, 0); $a['orders'] = 0; $a['incomplete_orders'] = 0; $a['loss_orders'] = 0; $a['complete_net_sales'] = 0;
        foreach ($results as $r) {
            $t = $r['totals']; $a['orders']++;
            if ($r['status'] === self::INCOMPLETE) { $a['incomplete_orders']++; }
            foreach ($keys as $k) if (isset($t[$k]) && $t[$k] !== null) $a[$k] += (int)$t[$k];
            if ($r['status'] !== self::INCOMPLETE) { $a['complete_net_sales'] += (int)$t['net_sales']; if ((int)$t['contribution_profit'] < 0) $a['loss_orders']++; }
        }
        $a['contribution_margin_bp'] = Money::ratioBp($a['contribution_profit'], $a['complete_net_sales']);
        return $a;
    }

    // ------------------------------------------------ yardımcılar
    private function t(string $component, int $amount, string $basis, array $refs, string $note, $lineId = null): array
    {
        return ['component' => $component, 'amount' => $amount, 'basis' => $basis, 'refs' => $refs, 'note' => $note, 'line_id' => $lineId];
    }
    private function matchLine(array $L, array $tx): ?string
    {
        if (isset($tx['line_id']) && isset($L[$tx['line_id']])) return (string)$tx['line_id'];
        $bc = (string)($tx['barcode'] ?? '');
        if ($bc === '') return null;
        $hit = array_keys(array_filter($L, fn($x) => $x['barcode'] === $bc));
        return count($hit) === 1 ? (string)$hit[0] : null;
    }
    private function ex(int $amount, array $tx, array $rules): int
    {
        $inc = $tx['vat_included'] ?? $rules['fees_include_vat'];
        return $this->exAmt($amount, (bool)$inc, (int)($tx['vat_bp'] ?? $rules['fee_vat_bp']));
    }
    private function exAmt(int $amount, bool $inclVat, int $vatBp): int { return $inclVat ? Money::exVat($amount, $vatBp) : $amount; }
    private function incl(int $ex, array $rules): int { return $rules['fees_include_vat'] ? Money::incVat($ex, (int)$rules['fee_vat_bp']) : $ex; }
    private function times(?int $v, int $n): ?int { return $v === null ? null : $v * max(1, $n); }
}
