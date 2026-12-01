<?php
declare(strict_types=1);

namespace Profit360\Modules\Promotions;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;

/** Promosyon kârlılığı (izin `pricing.use`, özellik `pricing`). Trendyol Excel'leri yalnız analiz için içe aktarılır. */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $o = ['perm' => 'pricing.use', 'feature' => 'pricing'];
        $r->post('/api/v1/promotions/commission-tariff/import', fn(Request $q) => CommissionTariffService::import($q->files['file'] ?? null, $q->input('store_id'),
            isset($q->user['id']) ? (int)$q->user['id'] : null), $o);
        $r->post('/api/v1/promotions/import', fn(Request $q) => CommissionTariffService::import($q->files['file'] ?? null, $q->input('store_id'),
            isset($q->user['id']) ? (int)$q->user['id'] : null), $o);   // dosya türü başlıklardan tanınır
        $r->get('/api/v1/promotions/commission-tariff', fn(Request $q) => CommissionTariffService::analysis($q->query['store_id'] ?? null,
            isset($q->query['import_id']) && ctype_digit((string)$q->query['import_id']) ? (int)$q->query['import_id'] : null), $o + ['write_requires_active' => false]);
        $r->get('/api/v1/promotions/analysis', fn(Request $q) => CommissionTariffService::analysis($q->query['store_id'] ?? null,
            isset($q->query['import_id']) && ctype_digit((string)$q->query['import_id']) ? (int)$q->query['import_id'] : null, (string)($q->query['kind'] ?? 'commission_tariff')),
            $o + ['write_requires_active' => false]);
    }
}
