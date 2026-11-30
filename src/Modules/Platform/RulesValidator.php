<?php
declare(strict_types=1);

namespace Profit360\Modules\Platform;

use Profit360\Core\Http\HttpError;
use Profit360\Core\Money;
use Profit360\Modules\ProfitEngine\ProfitEngine;

/**
 * Kârlılık kuralları API'de insan biçimiyle gelir (oranlar "%", tutarlar TL) ve iç biçime (bp, kuruş) çevrilir.
 * Giriş: {"commission_rate":"21,5","shipping_estimate":"48,00","service_fee_estimate":"10,00","packaging_per_order":"5",
 *         "return_shipping_estimate":"48","return_handling_cost":"0","default_resellable":true,"commission_base":"after_seller_discount",
 *         "fee_vat_rate":"20","fees_include_vat":true}
 */
final class RulesValidator
{
    public static function validate(array $d): array
    {
        $out = []; $err = [];
        $money = ['shipping_estimate', 'service_fee_estimate', 'packaging_per_order', 'return_shipping_estimate', 'return_handling_cost', 'reconcile_tolerance'];
        foreach ($money as $k) {
            if (!array_key_exists($k, $d)) continue;
            if ($d[$k] === null || $d[$k] === '') { if (in_array($k, ['packaging_per_order', 'return_handling_cost'], true)) $out[$k] = 0; else $out[$k] = null; continue; }
            try { $v = Money::parse($d[$k]); if ($v < 0 || $v > 10_000_000) throw new \InvalidArgumentException(); $out[$k] = $v; }
            catch (\InvalidArgumentException) { $err[$k] = 'Geçerli bir tutar girin.'; }
        }
        foreach (['commission_rate' => 'commission_bp', 'fee_vat_rate' => 'fee_vat_bp'] as $in => $k) {
            if (!array_key_exists($in, $d)) continue;
            if ($d[$in] === null || $d[$in] === '') { if ($k === 'commission_bp') $out[$k] = null; continue; }
            try { $v = Money::parseBp($d[$in]); if ($v < 0 || $v > 10000) throw new \InvalidArgumentException(); $out[$k] = $v; }
            catch (\InvalidArgumentException) { $err[$in] = 'Oran 0 ile 100 arasında olmalı.'; }
        }
        foreach (['default_resellable', 'fees_include_vat'] as $k) if (array_key_exists($k, $d)) $out[$k] = (bool)$d[$k];
        if (array_key_exists('commission_base', $d)) {
            if (!in_array($d['commission_base'], ['after_seller_discount', 'after_all_discounts', 'gross'], true)) $err['commission_base'] = 'Geçersiz komisyon matrahı.';
            else $out['commission_base'] = $d['commission_base'];
        }
        if ($err) throw HttpError::validation($err);
        return array_intersect_key($out, ProfitEngine::DEFAULT_RULES);
    }

    /** İç biçim → API biçimi */
    public static function present(array $r): array
    {
        $o = [];
        foreach (['shipping_estimate', 'service_fee_estimate', 'packaging_per_order', 'return_shipping_estimate', 'return_handling_cost', 'reconcile_tolerance'] as $k) if (array_key_exists($k, $r)) $o[$k] = Money::toDecimal($r[$k]);
        if (array_key_exists('commission_bp', $r)) $o['commission_rate'] = Money::bpToDecimal($r['commission_bp']);
        if (array_key_exists('fee_vat_bp', $r)) $o['fee_vat_rate'] = Money::bpToDecimal($r['fee_vat_bp']);
        foreach (['default_resellable', 'fees_include_vat', 'commission_base'] as $k) if (array_key_exists($k, $r)) $o[$k] = $r[$k];
        return $o;
    }
}
