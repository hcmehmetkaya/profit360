<?php
declare(strict_types=1);

namespace Profit360\Modules\Alerts;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;

/**
 * Deterministik (kural tabanlı) uyarı değerlendirmesi — `alerts.evaluate` işi saatlik çalışır.
 * Her kural o an geçerli dedupe anahtarlarını döndürür; listede olmayan açık uyarılar çözülür (koşul ortadan kalktı).
 * Kârlılık verisi yalnız ProfitService çıktısından (order_profit / order_line_profit) OKUNUR; burada kâr hesaplanmaz.
 *
 * PROFIT AI genişleme noktası: gelecekte bir AI kaynağı (ör. Modules/Alerts/Sources/AiInsights) aynı imzayla
 * `fn(array $settings, string $today): array<string, string[]>` (kural → aktif anahtarlar) döndürüp
 * AlertService::raise(..., source: 'ai') kullanabilir; evaluate() sonuçları AlertService::reconcile($rule, $keys, 'ai') ile çözer.
 */
final class AlertRules
{
    public function __construct(private ?string $today = null) { $this->today ??= date('Y-m-d'); }

    private function db(): Db { return Database::tenant(); }
    private function d(int $days): string { return date('Y-m-d', strtotime($this->today . " -$days days")); }
    private static function tl(int $k): string { return Money::format($k); }
    private static function pct(?int $bp): string { return $bp === null ? '—' : '%' . str_replace('.', ',', (string)Money::bpToDecimal($bp)); }

    /** @return array<string,int> kural → aktif uyarı sayısı */
    public function evaluate(): array
    {
        $s = AlertSettings::get();
        $out = [];
        foreach (AlertSettings::RULES as $rule) {
            if ($rule === 'sync_failed' && !in_array($rule, $s['disabled_rules'], true)) { $out[$rule] = $this->reconcileSyncFailed(); continue; }   // olayla açılır, burada yalnız çözülür
            $keys = in_array($rule, $s['disabled_rules'], true) || $rule === 'sync_failed' ? [] : $this->{'rule' . str_replace('_', '', ucwords($rule, '_'))}($s);
            AlertService::reconcile($rule, $keys);
            $out[$rule] = count($keys);
        }
        return $out;
    }

    private function storeNames(): array
    {
        $o = []; foreach ($this->db()->all("SELECT id, name, marketplace FROM stores") as $s) $o[(int)$s['id']] = $s['name'];
        return $o;
    }

    // ---------------------------------------------------------------- kurallar
    private function ruleLossProduct(array $s): array
    {
        $from = $this->d((int)$s['loss_lookback_days'] - 1);
        $rows = $this->db()->all("SELECT l.product_id, p.name, p.sku, SUM(l.contribution_profit) profit, SUM(l.kept_qty) units
            FROM order_line_profit l JOIN products p ON p.id=l.product_id
            WHERE l.status<>'INCOMPLETE' AND l.contribution_profit IS NOT NULL AND l.order_date >= ? AND l.order_date < DATE_ADD(?, INTERVAL 1 DAY)
            GROUP BY l.product_id, p.name, p.sku HAVING SUM(l.contribution_profit) < 0 ORDER BY profit ASC", [$from, $this->today]);
        if (!$rows) return [];
        $total = array_sum(array_map(fn($r) => (int)$r['profit'], $rows));
        $top = array_slice($rows, 0, 3);
        $body = count($rows) . ' ürün son ' . $s['loss_lookback_days'] . ' günde toplam ' . self::tl($total) . ' zarar etti. En çok zarar edenler: '
            . implode(', ', array_map(fn($r) => $r['name'] . ' (' . self::tl((int)$r['profit']) . ')', $top)) . '. Maliyet, fiyat ve komisyonu kontrol edin.';
        AlertService::raise('loss_product', 'critical', count($rows) . ' ürün zarar ediyor', $body, 'loss_product',
            "/app/products?sort=profit&dir=asc&date_from=$from&date_to={$this->today}", null, null,
            ['count' => count($rows), 'total_loss' => Money::toDecimal($total), 'products' => array_map(fn($r) => ['id' => (int)$r['product_id'], 'sku' => $r['sku'], 'name' => $r['name'],
                'contribution_profit' => Money::toDecimal((int)$r['profit'])], array_slice($rows, 0, 10))]);
        return ['loss_product'];
    }

    private function ruleMissingCost(array $s): array
    {
        $r = $this->db()->one("SELECT COUNT(DISTINCT product_id) products, COUNT(DISTINCT order_id) orders, COALESCE(SUM(net_sales),0) net_sales
            FROM order_line_profit WHERE status='INCOMPLETE' AND product_cost IS NULL AND product_id IS NOT NULL");
        if ((int)$r['products'] === 0) return [];
        AlertService::raise('missing_cost', 'warning', (int)$r['products'] . ' satılan ürünün maliyeti eksik',
            (int)$r['orders'] . ' siparişin kârı hesaplanamıyor (' . self::tl((int)$r['net_sales']) . ' net satış). Maliyetleri girdiğinizde bu siparişler otomatik yeniden hesaplanır.',
            'missing_cost', '/app/products?missing_cost=1', null, null,
            ['products' => (int)$r['products'], 'orders' => (int)$r['orders'], 'net_sales' => Money::toDecimal((int)$r['net_sales'])]);
        return ['missing_cost'];
    }

    private function ruleMarginBelowTarget(array $s): array
    {
        $from = $this->d(29); $keys = []; $names = $this->storeNames();
        foreach ($this->db()->all("SELECT store_id, COUNT(*) n, SUM(net_sales) ns, SUM(contribution_profit) cp FROM order_profit
                WHERE is_current=1 AND status<>'INCOMPLETE' AND order_date >= ? AND order_date < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY store_id", [$from, $this->today]) as $r) {
            if ((int)$r['n'] < (int)$s['min_orders'] || (int)$r['ns'] <= 0) continue;
            $m = Money::ratioBp((int)$r['cp'], (int)$r['ns']);
            if ($m >= (int)$s['target_margin_bp']) continue;
            $sid = (int)$r['store_id']; $key = "margin_below_target:store:$sid";
            AlertService::raise('margin_below_target', $m < 0 ? 'critical' : 'warning', ($names[$sid] ?? 'Mağaza') . ': marj hedefin altında (' . self::pct($m) . ')',
                'Son 30 günde katkı marjı ' . self::pct($m) . ', hedefiniz ' . self::pct((int)$s['target_margin_bp']) . '. Düşük marjlı siparişleri inceleyin.',
                $key, "/app/orders?store_id=$sid&profitability=low&date_from=$from&date_to={$this->today}", 'store', (string)$sid,
                ['margin_pct' => Money::bpToDecimal($m), 'target_margin_pct' => Money::bpToDecimal((int)$s['target_margin_bp']), 'orders' => (int)$r['n']]);
            $keys[] = $key;
        }
        return $keys;
    }

    /** Son 7 gün ile önceki 30 gün (8.–37. gün) karşılaştırması: mağaza bazında [store_id => [recent, prior]] */
    private function windows(string $select, string $where = ''): array
    {
        $recentFrom = $this->d(6); $priorFrom = $this->d(36);
        $rows = $this->db()->all("SELECT store_id, (order_date >= ?) recent, COUNT(*) n, $select FROM order_profit
            WHERE is_current=1 AND status<>'INCOMPLETE' AND order_date >= ? AND order_date < DATE_ADD(?, INTERVAL 1 DAY) $where GROUP BY store_id, (order_date >= ?)",
            [$recentFrom, $priorFrom, $this->today, $recentFrom]);
        $o = [];
        foreach ($rows as $r) $o[(int)$r['store_id']][(int)$r['recent'] ? 'recent' : 'prior'] = $r;
        return $o;
    }

    private function ruleCommissionChanged(array $s): array
    {
        $keys = []; $names = $this->storeNames();
        foreach ($this->windows("SUM(commission) c, SUM(net_sales) ns", "AND units_sold > 0") as $sid => $w) {
            if (!isset($w['recent'], $w['prior']) || (int)$w['recent']['n'] < (int)$s['min_orders'] || (int)$w['prior']['n'] < (int)$s['min_orders']) continue;
            $a = Money::ratioBp((int)$w['recent']['c'], (int)$w['recent']['ns']); $b = Money::ratioBp((int)$w['prior']['c'], (int)$w['prior']['ns']);
            if ($a === null || $b === null || abs($a - $b) < (int)$s['commission_change_bp']) continue;
            $key = "commission_changed:store:$sid";
            AlertService::raise('commission_changed', $a > $b ? 'warning' : 'info', ($names[$sid] ?? 'Mağaza') . ': ortalama komisyon oranı ' . ($a > $b ? 'arttı' : 'azaldı'),
                'Son 7 günün etkin komisyon oranı ' . self::pct($a) . ', önceki 30 günde ' . self::pct($b) . ' idi (net satış üzerinden). Kategori komisyonlarını ve kampanya katılımlarını kontrol edin.',
                $key, "/app/orders?store_id=$sid&sort=order_date&dir=desc&date_from=" . $this->d(6), 'store', (string)$sid,
                ['recent_rate_pct' => Money::bpToDecimal($a), 'prior_rate_pct' => Money::bpToDecimal($b)]);
            $keys[] = $key;
        }
        return $keys;
    }

    private function ruleShippingIncrease(array $s): array
    {
        $keys = []; $names = $this->storeNames();
        foreach ($this->windows("SUM(shipping) sh", "AND shipping > 0") as $sid => $w) {
            if (!isset($w['recent'], $w['prior']) || (int)$w['recent']['n'] < (int)$s['min_orders'] || (int)$w['prior']['n'] < (int)$s['min_orders']) continue;
            $a = intdiv((int)$w['recent']['sh'], (int)$w['recent']['n']); $b = intdiv((int)$w['prior']['sh'], (int)$w['prior']['n']);
            if ($b <= 0) continue;
            $inc = Money::ratioBp($a - $b, $b);
            if ($inc < (int)$s['shipping_increase_bp']) continue;
            $key = "shipping_increase:store:$sid";
            AlertService::raise('shipping_increase', 'warning', ($names[$sid] ?? 'Mağaza') . ': sipariş başı kargo maliyeti ' . self::pct($inc) . ' arttı',
                'Son 7 günde sipariş başı ortalama kargo ' . self::tl($a) . ' (KDV hariç), önceki 30 günde ' . self::tl($b) . ' idi. Desi bilgilerini ve kargo anlaşmanızı kontrol edin.',
                $key, "/app/reports/shipping_costs?store_id=$sid", 'store', (string)$sid,
                ['recent_avg' => Money::toDecimal($a), 'prior_avg' => Money::toDecimal($b), 'increase_pct' => Money::bpToDecimal($inc)]);
            $keys[] = $key;
        }
        return $keys;
    }

    private function ruleReturnRateHigh(array $s): array
    {
        $from = $this->d(29); $keys = []; $names = $this->storeNames();
        foreach ($this->db()->all("SELECT store_id, SUM(units_sold) sold, SUM(units_returned) ret FROM order_profit WHERE is_current=1 AND order_date >= ? AND order_date < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY store_id",
            [$from, $this->today]) as $r) {
            $all = (int)$r['sold'] + (int)$r['ret'];
            if ($all < (int)$s['min_units_for_return_rate']) continue;
            $rate = Money::ratioBp((int)$r['ret'], $all);
            if ($rate < (int)$s['return_rate_threshold_bp']) continue;
            $sid = (int)$r['store_id']; $key = "return_rate_high:store:$sid";
            AlertService::raise('return_rate_high', 'warning', ($names[$sid] ?? 'Mağaza') . ': iade oranı yüksek (' . self::pct($rate) . ')',
                "Son 30 günde gönderilen $all ürünün " . (int)$r['ret'] . ' adedi iade edildi. Eşik: ' . self::pct((int)$s['return_rate_threshold_bp']) . '. İade nedenlerini inceleyin.',
                $key, "/app/reports/returns?store_id=$sid&date_from=$from&date_to={$this->today}", 'store', (string)$sid,
                ['return_rate_pct' => Money::bpToDecimal($rate), 'units_returned' => (int)$r['ret'], 'units' => $all]);
            $keys[] = $key;
        }
        return $keys;
    }

    private function rulePayoutDifference(array $s): array
    {
        $keys = []; $names = $this->storeNames();
        foreach ($this->db()->all("SELECT * FROM payouts WHERE status='difference' AND payment_date >= ?", [$this->d(180)]) as $p) {
            $diff = $p['difference'] !== null ? (int)$p['difference'] : ((int)$p['amount'] - (int)($p['expected_amount'] ?? $p['amount']));
            $key = 'payout_difference:' . $p['id'];
            AlertService::raise('payout_difference', 'warning', ($names[(int)$p['store_id']] ?? 'Mağaza') . ': ödeme beklenenden farklı (' . self::tl($diff) . ')',
                $p['payment_date'] . ' tarihli ' . $p['payment_ref'] . ' numaralı ödemede beklenen ' . self::tl((int)($p['expected_amount'] ?? 0)) . ', yatan ' . self::tl((int)$p['amount'])
                . '. Açıklanamayan kesinti — inceleme gerekli.',
                $key, '/app/settlements/payouts?status=difference', 'payout', (string)$p['id'],
                ['difference' => Money::toDecimal($diff), 'payment_ref' => $p['payment_ref'], 'payment_date' => $p['payment_date']]);
            $keys[] = $key;
        }
        return $keys;
    }

    private function ruleStoreDisconnected(array $s): array
    {
        $keys = [];
        foreach ($this->db()->all("SELECT * FROM stores WHERE status IN ('auth_failed','disconnected') AND deleted_at IS NULL") as $st) {
            $key = 'store_disconnected:' . $st['id'];
            AlertService::raise('store_disconnected', 'critical', $st['name'] . ': mağaza bağlantısı koptu',
                ($st['status'] === 'auth_failed' ? 'Pazaryeri API anahtarları reddedildi. ' : 'Mağaza bağlantısı kesildi. ') . 'Yeni siparişler ve hakedişler alınamıyor; bağlantı bilgilerini güncelleyin.',
                $key, '/app/stores/' . $st['id'], 'store', (string)$st['id'], ['status' => $st['status'], 'last_error' => $st['last_error']]);
            $keys[] = $key;
        }
        return $keys;
    }

    private function ruleSubscriptionExpiring(array $s): array
    {
        $c = Tenant::current();
        if (!$c || (int)($c['is_demo'] ?? 0) === 1) return [];
        $sub = Entitlements::subscription((int)$c['id']);
        if (!$sub) return [];
        $st = Entitlements::effectiveStatus($sub);
        $end = match ($st) { 'trialing' => $sub['trial_ends_at'], 'active', 'cancelled_active' => $sub['current_period_end'], default => null };
        if ($end === null) return [];
        $now = date('Y-m-d H:i:s');
        if ($end <= $now || $end > date('Y-m-d H:i:s', strtotime("+{$s['subscription_warning_days']} days"))) return [];
        $days = max(0, (int)ceil((strtotime($end) - time()) / 86400));
        $key = 'subscription_expiring:' . substr($end, 0, 10);
        $what = $st === 'trialing' ? 'Deneme süreniz' : 'Abonelik döneminiz';
        AlertService::raise('subscription_expiring', $days <= 1 ? 'critical' : 'warning', "$what $days gün içinde sona eriyor",
            "$what " . date('d.m.Y H:i', strtotime($end)) . ' tarihinde bitiyor. Süre dolduğunda verileriniz korunur ancak yeni veri girişi ve senkronizasyon durur.',
            $key, '/app/billing', 'subscription', (string)$sub['id'], ['ends_at' => $end, 'status' => $st]);
        return [$key];
    }

    /** Mağazanın son yüklenen Trendyol komisyon tarifesinin dönemi bittiyse yenisini yükle uyarısı (Promosyon Kârlılığı ekranı eski tarifeyle karar verdirmesin). */
    private function rulePromoTariffExpired(array $s): array
    {
        if (!$this->db()->val("SHOW TABLES LIKE 'promo_imports'")) return [];
        $keys = []; $names = $this->storeNames(); $now = date('Y-m-d H:i:s');
        foreach ($this->db()->all("SELECT i.* FROM promo_imports i JOIN (SELECT store_id, MAX(id) id FROM promo_imports WHERE kind='commission_tariff' GROUP BY store_id) l ON l.id=i.id
            JOIN stores st ON st.id=i.store_id AND st.deleted_at IS NULL WHERE i.valid_until IS NOT NULL AND i.valid_until < ?", [$now]) as $i) {
            $key = 'promo_tariff_expired:' . $i['store_id'] . ':' . $i['id'];
            AlertService::raise('promo_tariff_expired', 'warning', ($names[(int)$i['store_id']] ?? 'Mağaza') . ': komisyon tarifesinin süresi doldu',
                'Son yüklenen Ürün Komisyon Tarifesi ' . date('d.m.Y H:i', strtotime($i['valid_until'])) . ' tarihinde bitti. Trendyol\'dan güncel Excel\'i indirip Promosyon Kârlılığı ekranına yükleyin.',
                $key, '/app/promotions', 'promo_import', (string)$i['id'], ['valid_until' => $i['valid_until']]);
            $keys[] = $key;
        }
        return $keys;
    }

    /** sync_failed: mağaza sonrasında başarıyla senkronize olduysa ya da silindiyse çözülür. */
    private function reconcileSyncFailed(): int
    {
        $db = $this->db(); $open = 0;
        foreach ($db->all("SELECT a.dedupe_key, a.updated_at, s.id sid, s.last_success_at, s.deleted_at FROM alerts a LEFT JOIN stores s ON s.id=CAST(a.entity_id AS UNSIGNED)
                WHERE a.rule='sync_failed' AND a.source='rule' AND a.status<>'resolved'") as $a) {
            if ($a['sid'] === null || $a['deleted_at'] !== null || ($a['last_success_at'] !== null && $a['last_success_at'] > $a['updated_at'])) AlertService::resolve($a['dedupe_key']);
            else $open++;
        }
        return $open;
    }

    /** Outbox store.sync_failed.v1 dinleyicisi: {store_id, kind, message, auth_failed} */
    public static function onSyncFailed(array $payload): void
    {
        $sid = (int)($payload['store_id'] ?? 0);
        if ($sid <= 0) return;
        $st = Database::tenant()->one("SELECT id, name, deleted_at FROM stores WHERE id=?", [$sid]);
        if (!$st || $st['deleted_at'] !== null) return;
        if (in_array('sync_failed', AlertSettings::get()['disabled_rules'], true)) return;
        $err = mb_substr(trim((string)($payload['error'] ?? $payload['message'] ?? '')), 0, 300);
        if (!empty($payload['auth_failed'])) {
            AlertService::raise('store_disconnected', 'critical', $st['name'] . ': pazaryeri bağlantısı kesildi',
                'Pazaryeri API anahtarları reddedildi; yeni siparişler ve hakedişler alınamıyor. Mağaza ayarlarından API bilgilerini güncelleyin.' . ($err !== '' ? " ($err)" : ''),
                "store_disconnected:$sid", "/app/stores/$sid", 'store', (string)$sid, ['error' => $err ?: null]);
            return;
        }
        AlertService::raise('sync_failed', 'warning', $st['name'] . ': senkronizasyon başarısız',
            'Son senkronizasyon tamamlanamadı' . ($err !== '' ? ": $err" : '.') . ' Sistem otomatik olarak yeniden deneyecek; sorun sürerse bağlantı bilgilerini kontrol edin.',
            "sync_failed:$sid", "/app/stores/$sid", 'store', (string)$sid, ['error' => $err ?: null, 'kind' => $payload['kind'] ?? null]);
    }
}
