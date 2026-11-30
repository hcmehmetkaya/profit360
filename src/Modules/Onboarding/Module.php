<?php
declare(strict_types=1);

namespace Profit360\Modules\Onboarding;

use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;

/** Kurulum ilerlemesi (izin `dashboard.view`). */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $r->get('/api/v1/onboarding', fn() => OnboardingService::status(), ['perm' => 'dashboard.view']);
        // frontend rapor ekranı açıldığında bir kez çağırır (Reports modülü de OnboardingService::markReportViewed() kullanabilir)
        $r->post('/api/v1/onboarding/report-viewed', function () { OnboardingService::markReportViewed(); return OnboardingService::status(); },
            ['perm' => 'dashboard.view', 'write_requires_active' => false]);
    }
}
