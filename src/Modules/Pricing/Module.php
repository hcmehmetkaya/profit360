<?php
declare(strict_types=1);

namespace Profit360\Modules\Pricing;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;

/** Fiyatlandırma (izin `pricing.use`, özellik `pricing`). Hesaplar saf PricingEngine'de; burada yalnız dönüşüm ve ön doldurma. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'pricing.use', 'feature' => 'pricing', 'write_requires_active' => false];   // hesaplama veri değiştirmez
        $r->post('/api/v1/pricing/quote', fn(Request $q) => PricingService::quote($q->json()), $o);
        $r->post('/api/v1/pricing/simulate', fn(Request $q) => PricingService::simulate($q->json()), $o);
        $r->get('/api/v1/pricing/defaults/{product_id}', fn(Request $q) => PricingService::defaults($q->intParam('product_id'),
            isset($q->query['store_id']) && ctype_digit((string)$q->query['store_id']) ? (int)$q->query['store_id'] : null), $o);
    }
}
