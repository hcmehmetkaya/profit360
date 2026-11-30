<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketing;

use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Module as BaseModule;

/**
 * Satış sitesi (sunucu tarafı HTML, SEO). Tüm rotalar herkese açıktır (auth=none).
 * İletişim formu kendi oturum tabanlı CSRF anahtarını doğrular (çekirdek CSRF yalnız /api/* için çalışır).
 */
final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $none = ['auth' => 'none'];
        foreach (Pages::ALL as $path => $page) {
            if ($path === '/iletisim') continue;
            $r->get($path, fn(Request $q) => SiteController::page($q, $path), $none);
        }
        $r->get('/iletisim', fn(Request $q) => SiteController::contactForm($q), $none);
        // Hız sınırı işleyicide uygulanır (5/saat/IP) ki hata JSON değil, formda satır içi gösterilsin.
        $r->post('/iletisim', fn(Request $q) => SiteController::contactSubmit($q), $none);

        $r->get('/giris', fn() => Response::redirect(Pages::LOGIN_URL), $none);
        $r->get('/ucretsiz-dene', fn() => Response::redirect(Pages::REGISTER_URL), $none);
        $r->get('/sitemap.xml', fn() => SiteController::sitemap(), $none);
        $r->get('/robots.txt', fn() => SiteController::robots(), $none);

        // Özel 404: /api/* ve /app/* dışındaki eşleşmeyen GET istekleri. Ham düzenli ifade (Router desen içine aynen koyar).
        // DİKKAT: Modüller alfabetik yüklenir; Marketing'den sonra gelen modüllerin /api dışı GET rotaları bu desenin
        // gölgesinde kalır. Kalıcı çözüm için çekirdekte 404 kancası önerildi (bkz. rapor).
        $r->get('/(?!api(?:/|$)|app(?:/|$)).+', fn(Request $q) => SiteController::notFound($q), $none);
    }
}
