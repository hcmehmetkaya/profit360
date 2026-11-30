<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\App;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Money;
use Profit360\Core\Tenant;

final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $r->get('/api/v1/billing/plans', fn() => ['plans' => self::publicPlans()], ['auth' => 'none']);
        $r->get('/api/v1/billing/subscription', fn() => Entitlements::summary(Tenant::require()), ['perm' => 'dashboard.view']);
    }

    public function boot(): void
    {
        App::$featureCheck = fn(array $company, string $f) => Entitlements::hasFeature($company, $f);
        App::$writeCheck = fn(array $company) => Entitlements::canWrite($company);
        Queue::handle('billing.housekeeping', fn() => SubscriptionService::housekeeping());
    }

    public static function publicPlans(): array
    {
        return array_map(fn($p) => [
            'code' => $p['code'], 'name' => $p['name'], 'description' => $p['description'],
            'price_monthly' => Money::toDecimal($p['price_monthly'] === null ? null : (int)$p['price_monthly']),
            'price_yearly' => Money::toDecimal($p['price_yearly'] === null ? null : (int)$p['price_yearly']),
            'currency' => $p['currency'], 'limits' => json_decode($p['limits'], true), 'features' => json_decode($p['features'], true),
            'highlights' => json_decode((string)$p['highlights'], true) ?: [], 'is_custom_quote' => (bool)$p['is_custom_quote'],
        ], Database::platform()->all("SELECT * FROM plans WHERE active=1 AND is_public=1 ORDER BY sort"));
    }
}
