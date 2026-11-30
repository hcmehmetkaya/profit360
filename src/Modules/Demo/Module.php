<?php
declare(strict_types=1);

namespace Profit360\Modules\Demo;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Tenant;
use Profit360\Modules\Platform\IdentityService;

/**
 * Demo Modu: kullanıcı başına BİR yalıtılmış demo firması (is_demo=1, kendi veritabanı, abonelik gerekmez).
 * Demo verisi gerçek firmalarla asla karışmaz: ayrı veritabanı + firma seçimi üyelik doğrulamalı.
 */
final class Module extends BaseModule
{
    public const DEMO_NAME = 'Demo Firma (Örnek Veri)';

    public function routes(Router $r): void
    {
        $r->post('/api/v1/demo/start', function (Request $q) {
            $uid = (int)$q->user['id'];
            $cid = self::demoFor($uid);
            if (!$cid) {
                $cid = IdentityService::createCompany($uid, ['name' => self::DEMO_NAME, 'sector' => 'mixed'], true);
                self::seed($cid);
                Audit::log('demo.started', "company:$cid", [], $cid);
            }
            Session::set('cid', $cid);
            return IdentityService::me($q->user) + ['demo_company_id' => $cid];
        }, ['auth' => 'user', 'rate' => ['demo_start', 10, 3600]]);

        $r->post('/api/v1/demo/reset', function (Request $q) {
            $c = Tenant::require();
            if ((int)$c['is_demo'] !== 1) throw HttpError::forbidden('Yalnız demo firması sıfırlanabilir.');
            if ((int)$c['created_by'] !== (int)$q->user['id']) throw HttpError::forbidden('Bu demo firmasını yalnız oluşturan kullanıcı sıfırlayabilir.');
            // en temiz sıfırlama: demo veritabanı kaldırılır ve yeniden kurulur (yalnız is_demo=1 firması için)
            Tenant::set(null);
            Tenant::dropDatabase($c);
            Tenant::provision((int)$c['id']);
            self::seed((int)$c['id']);
            Audit::log('demo.reset', 'company:' . $c['id'], [], (int)$c['id']);
            return ['ok' => true] + IdentityService::me($q->user);
        }, ['perm' => 'settings.manage', 'rate' => ['demo_reset', 10, 3600]]);
    }

    public static function demoFor(int $userId): ?int
    {
        $v = Database::platform()->val("SELECT c.id FROM companies c JOIN memberships m ON m.company_id=c.id AND m.user_id=c.created_by
            WHERE c.created_by=? AND c.is_demo=1 AND c.status='active' ORDER BY c.id LIMIT 1", [$userId]);
        return $v ? (int)$v : null;
    }

    public static function seed(int $companyId, int $days = 90): array
    {
        $prev = Tenant::current();
        $c = Tenant::switchTo($companyId);
        try {
            if ((int)$c['is_demo'] !== 1) throw new \RuntimeException('Demo olmayan firmaya demo verisi yazılamaz.');
            return (new DemoSeeder(Database::tenant()))->seed($days);
        } finally { Tenant::set($prev); }
    }
}
