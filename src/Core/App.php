<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Auth\Permissions;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Security\RateLimiter;

/**
 * Çekirdek: modül keşfi + her istekte aynı güvenlik hattı:
 *   bakım modu → hız sınırı → kimlik → firma bağlamı (üyelik doğrulaması) → CSRF → rol izni → paket özelliği → abonelik yazma izni → işleyici
 */
final class App
{
    private static ?self $instance = null;
    public Router $router;
    /** @var Module[] */
    public array $modules = [];
    /** Billing modülü kaydeder: fn(array $company, string $feature): bool */
    public static $featureCheck = null;
    /** Billing modülü kaydeder: fn(array $company): bool — abonelik yazmaya izin veriyor mu */
    public static $writeCheck = null;
    /** Pazarlama modülü kaydeder: fn(Request $req): Response — /api dışı 404 sayfası */
    public static $notFoundRenderer = null;

    public static function get(): self { return self::$instance ??= new self(); }

    private function __construct()
    {
        if (!Config::isLoaded()) Config::load();
        date_default_timezone_set('Europe/Istanbul');
        $this->router = new Router();
        foreach (glob(dirname(__DIR__) . '/Modules/*/Module.php') ?: [] as $f) {
            $cls = 'Profit360\\Modules\\' . basename(dirname($f)) . '\\Module';
            if (class_exists($cls)) $this->modules[basename(dirname($f))] = new $cls();
        }
        ksort($this->modules);
        foreach ($this->modules as $m) { $m->routes($this->router); $m->boot(); }
    }

    public static function resetForTests(): void { self::$instance = null; Tenant::set(null); Database::reset(); FeatureFlags::reset(); }

    public function handle(Request $req): Response
    {
        $rid = bin2hex(random_bytes(6));
        try {
            $m = $this->router->match($req->method, $req->path);
            if (!$m) throw HttpError::notFound('Sayfa');
            [$route, $params] = $m;
            if (isset($route['__405'])) throw new HttpError(405, 'method_not_allowed', 'Bu yöntem desteklenmiyor.');
            $req->params = $params;
            $o = $route['opts'];
            $isApi = str_starts_with($req->path, '/api/');

            if ($o['rate']) { [$k, $max, $sec] = $o['rate']; RateLimiter::hit($k . '|' . $req->ip, $max, $sec); }
            elseif ($isApi && $req->isWrite()) RateLimiter::hit('w|' . $req->ip, 300, 60);

            if ($isApi && $o['auth'] !== 'webhook') Session::start();
            if ($o['auth'] !== 'none' && $o['auth'] !== 'webhook') $this->authenticate($req, $o['auth']);
            if (FeatureFlags::maintenance() && !($req->user['is_superadmin'] ?? false) && !str_starts_with($req->path, '/api/v1/auth') && $o['auth'] !== 'webhook')
                throw new HttpError(503, 'maintenance', 'Sistem bakımda. Kısa süre içinde tekrar hizmetinizdeyiz.');

            if ($isApi && $req->isWrite() && $o['csrf'] && $o['auth'] !== 'webhook' && !Session::checkCsrf($req->header('x-csrf-token')))
                throw new HttpError(419, 'csrf_failed', 'Oturum güvenlik anahtarı geçersiz. Sayfayı yenileyip tekrar deneyin.');

            if ($o['perm'] && !Permissions::has($req->membership['role'] ?? null, $o['perm'])) throw HttpError::forbidden();
            $company = Tenant::current();
            if ($o['feature'] && $company && self::$featureCheck && !(self::$featureCheck)($company, $o['feature']))
                throw HttpError::planLimit('Bu özellik mevcut paketinizde bulunmuyor. Paketinizi yükselterek kullanabilirsiniz.', ['feature' => $o['feature']]);
            if ($o['auth'] === 'tenant' && $o['write_requires_active'] && $req->isWrite() && $company && self::$writeCheck && !(self::$writeCheck)($company))
                throw HttpError::planLimit('Aboneliğinizin süresi doldu. Verilerinizi görüntüleyebilirsiniz; değişiklik yapmak için aboneliğinizi yenileyin.', ['reason' => 'subscription_inactive']);

            $res = ($route['handler'])($req);
            if ($res instanceof Response) return $res;
            return Response::json($res ?? ['ok' => true]);
        } catch (HttpError $e) {
            $body = ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()] + ($e->fields ? ['fields' => $e->fields] : []) + $e->extra];
            if (!str_starts_with($req->path, '/api/') && $e->status === 404) return self::$notFoundRenderer ? (self::$notFoundRenderer)($req) : Response::html($this->notFoundPage(), 404);
            return Response::json($body, $e->status);
        } catch (\Throwable $e) {
            Log::error('unhandled', ['rid' => $rid, 'path' => $req->path, 'err' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            $msg = Config::get('env') === 'development' || Config::get('env') === 'testing' ? $e->getMessage() : 'Beklenmeyen bir hata oluştu. Sorun devam ederse destek ekibine bu kodu iletin: ' . $rid;
            return Response::json(['error' => ['code' => 'server_error', 'message' => $msg, 'request_id' => $rid]], 500);
        } finally {
            Tenant::set(null);
        }
    }

    private function authenticate(Request $req, string $level): void
    {
        $uid = Session::get('uid');
        if (!$uid) throw new HttpError(401, 'unauthenticated', 'Oturumunuz sona erdi. Lütfen tekrar giriş yapın.');
        $u = Database::platform()->one("SELECT * FROM users WHERE id=? AND status='active'", [$uid]);
        if (!$u) { Session::destroy(); throw new HttpError(401, 'unauthenticated', 'Oturumunuz sona erdi. Lütfen tekrar giriş yapın.'); }
        $req->user = $u;
        Audit::context((int)$u['id'], 'user', $req->ip, $req->userAgent());
        if ($level === 'superadmin') {
            if (!(int)$u['is_superadmin']) throw HttpError::forbidden();
            Audit::context((int)$u['id'], 'superadmin', $req->ip, $req->userAgent());
            return;
        }
        if ($level !== 'tenant') return;
        $cid = Session::get('cid');
        if (!$cid) throw new HttpError(409, 'no_company', 'Önce bir firma oluşturun ya da seçin.');
        // Firma yalnız ÜYELİK doğrulanarak seçilir: istemci başka firmanın kimliğini gönderse bile oturumdaki cid üyelikle eşleşmelidir.
        $row = Database::platform()->one("SELECT c.*, m.role FROM memberships m JOIN companies c ON c.id=m.company_id WHERE m.user_id=? AND m.company_id=? AND c.status IN ('active','suspended')", [$u['id'], $cid]);
        if (!$row) { Session::set('cid', null); throw new HttpError(409, 'no_company', 'Firma erişiminiz bulunamadı.'); }
        if ($row['status'] === 'suspended' && $req->isWrite()) throw new HttpError(423, 'company_suspended', 'Firma hesabı askıya alınmış. Destek ekibiyle iletişime geçin.');
        if (empty($row['db_name'])) throw new HttpError(503, 'tenant_not_ready', 'Firma veritabanı hazırlanıyor. Lütfen birkaç saniye sonra tekrar deneyin.');
        $req->membership = ['company_id' => (int)$row['id'], 'role' => $row['role']];
        unset($row['role']);
        Tenant::set($row);
    }

    private function notFoundPage(): string
    {
        return '<!doctype html><html lang="tr"><meta charset="utf-8"><title>Sayfa bulunamadı · PROFIT360</title><body style="font-family:system-ui;padding:4rem;text-align:center"><h1>Sayfa bulunamadı</h1><p><a href="/">Ana sayfaya dön</a></p></body></html>';
    }
}
