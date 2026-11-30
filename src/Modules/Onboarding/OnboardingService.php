<?php
declare(strict_types=1);

namespace Profit360\Modules\Onboarding;

use Profit360\Core\Db\Database;
use Profit360\Core\Money;
use Profit360\Core\Tenant;

/**
 * Kurulum adımları (yalnız okuma; adımlar verinin kendisinden hesaplanır, ayrıca işaretlenmez — rapor görüntüleme hariç):
 *  company: firma unvanı + vergi no dolu · store: ≥1 mağaza · import: ≥1 sipariş · costs: satılan ürünlerin ≥ %80'inin maliyeti var · report: bir rapor görüntülendi
 */
final class OnboardingService
{
    public const REPORT_FLAG = 'onboarding_report_viewed';
    public const COST_COVERAGE_BP = 8000;

    public static function status(): array
    {
        $c = Database::platform()->one("SELECT legal_name, tax_no FROM companies WHERE id=?", [Tenant::id()]) ?? [];
        $db = Database::tenant();
        $stores = (int)$db->val("SELECT COUNT(*) FROM stores WHERE deleted_at IS NULL");
        $orders = (int)$db->val("SELECT COUNT(*) FROM orders");
        $cov = $db->one("SELECT COUNT(DISTINCT l.product_id) sold, COUNT(DISTINCT IF(EXISTS (SELECT 1 FROM cost_versions cv WHERE cv.product_id=l.product_id), l.product_id, NULL)) costed
            FROM order_lines l WHERE l.product_id IS NOT NULL");
        $sold = (int)$cov['sold']; $costed = (int)$cov['costed'];
        $coverage = $sold > 0 ? Money::ratioBp($costed, $sold) : null;
        $reportViewed = (bool)Tenant::setting(self::REPORT_FLAG, false);
        $steps = [
            ['key' => 'company', 'label' => 'Firma bilgilerini tamamlayın', 'done' => trim((string)($c['legal_name'] ?? '')) !== '' && trim((string)($c['tax_no'] ?? '')) !== '', 'url' => '/app/settings/company'],
            ['key' => 'store', 'label' => 'Pazaryeri mağazanızı bağlayın', 'done' => $stores > 0, 'url' => '/app/stores'],
            ['key' => 'import', 'label' => 'Siparişlerinizi aktarın', 'done' => $orders > 0, 'url' => $stores > 0 ? '/app/stores' : '/app/imports'],
            ['key' => 'costs', 'label' => 'Satılan ürünlerin maliyetlerini girin', 'done' => $coverage !== null && $coverage >= self::COST_COVERAGE_BP, 'url' => '/app/products?missing_cost=1',
                'progress' => ['products_sold' => $sold, 'products_with_cost' => $costed, 'coverage_pct' => Money::bpToDecimal($coverage)]],
            ['key' => 'report', 'label' => 'İlk kârlılık raporunuzu görüntüleyin', 'done' => $reportViewed, 'url' => '/app/reports'],
        ];
        $done = count(array_filter($steps, fn($s) => $s['done']));
        return ['percent' => intdiv($done * 100, count($steps)), 'completed' => $done === count($steps), 'steps' => $steps];
    }

    /** Raporlar/Genel bakış modülü ilk rapor görüntülemesinde çağırır. */
    public static function markReportViewed(): void
    {
        if (!Tenant::setting(self::REPORT_FLAG, false)) Tenant::setSetting(self::REPORT_FLAG, true);
    }
}
