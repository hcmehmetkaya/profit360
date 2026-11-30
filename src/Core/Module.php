<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Http\Router;

/**
 * Modül sözleşmesi (KOBIFIX360 ADR-002'nin PROFIT360 karşılığı). Her modül src/Modules/<Ad>/ altında yaşar:
 *   Module.php            bu sınıfı genişletir: rotalar, iş işleyicileri, olay dinleyicileri, zamanlanmış işler
 *   migrations/platform/  merkezi DB migration'ları     migrations/tenant/  firma DB migration'ları
 *   *Service.php          diğer modüllerin kullanabileceği tek kapı
 * Kural: bir modül başka modülün tablosuna doğrudan YAZMAZ; servisini çağırır ya da olay yayınlar.
 */
abstract class Module
{
    public function routes(Router $r): void {}
    /** Queue::handle(...) ve Outbox::listen(...) kayıtları */
    public function boot(): void {}
    /** @return array<array{0:string,1:string,2:array}> [cron ifadesi (dakika saat), iş türü, payload] — tenant bazlı zamanlanmış işler */
    public function schedule(): array { return []; }
}
