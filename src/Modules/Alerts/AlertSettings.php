<?php
declare(strict_types=1);

namespace Profit360\Modules\Alerts;

use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Catalog\Support\Input;

/**
 * Uyarı eşikleri: tenant_settings 'alert_settings' (iç biçim: baz puan / tam sayı). API biçimi `_pct` string.
 * low_margin_threshold_pct aynı zamanda sipariş/ürün kârlılık renk eşiğidir (varsayılan %10).
 */
final class AlertSettings
{
    public const KEY = 'alert_settings';

    /** iç anahtar → [api anahtarı, varsayılan, min, max, tür] */
    public const FIELDS = [
        'low_margin_threshold_bp' => ['low_margin_threshold_pct', 1000, -10000, 10000, 'pct'],
        'target_margin_bp' => ['target_margin_pct', 2000, -10000, 10000, 'pct'],
        'return_rate_threshold_bp' => ['return_rate_threshold_pct', 1000, 0, 10000, 'pct'],
        'shipping_increase_bp' => ['shipping_increase_pct', 1500, 0, 100000, 'pct'],
        'commission_change_bp' => ['commission_change_pct', 100, 0, 10000, 'pct'],   // yüzde PUAN farkı (ör. %18 → %19,5 = 1,5 puan)
        'loss_lookback_days' => ['loss_lookback_days', 30, 1, 365, 'int'],
        'min_orders' => ['min_orders', 5, 1, 100000, 'int'],
        'min_units_for_return_rate' => ['min_units_for_return_rate', 20, 1, 100000, 'int'],
        'subscription_warning_days' => ['subscription_warning_days', 3, 1, 30, 'int'],
    ];

    public const RULES = ['loss_product', 'missing_cost', 'margin_below_target', 'commission_changed', 'shipping_increase', 'return_rate_high',
        'payout_difference', 'store_disconnected', 'sync_failed', 'subscription_expiring', 'promo_tariff_expired'];

    public static function defaults(): array
    {
        $d = []; foreach (self::FIELDS as $k => [, $def]) $d[$k] = $def;
        return $d + ['disabled_rules' => []];
    }

    public static function get(): array
    {
        $s = (array)(Tenant::setting(self::KEY, []) ?? []);
        $out = array_replace(self::defaults(), array_intersect_key($s, self::defaults()));
        // eski/sade ayar anahtarı desteği: tenant_settings 'low_margin_threshold_pct'
        if (!isset($s['low_margin_threshold_bp']) && ($legacy = Tenant::setting('low_margin_threshold_pct')) !== null) {
            try { $out['low_margin_threshold_bp'] = Money::parseBp(is_scalar($legacy) ? $legacy : null) ?? 1000; } catch (\InvalidArgumentException) {}
        }
        $out['disabled_rules'] = array_values(array_intersect((array)$out['disabled_rules'], self::RULES));
        return $out;
    }

    public static function lowMarginThresholdBp(): int { return (int)self::get()['low_margin_threshold_bp']; }

    public static function present(array $s): array
    {
        $o = [];
        foreach (self::FIELDS as $k => [$api, , , , $t]) $o[$api] = $t === 'pct' ? Money::bpToDecimal((int)$s[$k]) : (int)$s[$k];
        $o['disabled_rules'] = $s['disabled_rules'];
        $o['rules'] = AlertService::RULE_LABELS;
        return $o;
    }

    public static function update(array $d): array
    {
        $cur = self::get(); $err = [];
        foreach (self::FIELDS as $k => [$api, , $min, $max, $t]) {
            if (!array_key_exists($api, $d)) continue;
            if ($t === 'pct') { $v = Input::pct($d, $api, $err, true, $min, $max); if ($v !== null) $cur[$k] = $v; }
            else {
                $v = $d[$api];
                if (!is_int($v) && !(is_string($v) && ctype_digit($v))) { $err[$api] = 'Tam sayı girin.'; continue; }
                if ((int)$v < $min || (int)$v > $max) { $err[$api] = "Değer $min ile $max arasında olmalı."; continue; }
                $cur[$k] = (int)$v;
            }
        }
        if (array_key_exists('disabled_rules', $d)) {
            if (!is_array($d['disabled_rules']) || array_diff($d['disabled_rules'], self::RULES)) $err['disabled_rules'] = 'Bilinmeyen kural.';
            else $cur['disabled_rules'] = array_values(array_unique($d['disabled_rules']));
        }
        Input::fail($err);
        Tenant::setSetting(self::KEY, $cur);
        return $cur;
    }
}
