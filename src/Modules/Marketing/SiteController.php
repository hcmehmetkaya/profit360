<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketing;

use Profit360\Core\Auth\Session;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Log;
use Profit360\Core\Security\RateLimiter;
use Profit360\Modules\Billing\Module as Billing;

final class SiteController
{
    public const CONTACT_KINDS = [
        'contact' => 'Genel soru',
        'demo' => 'Tanıtım / demo görüşmesi',
        'enterprise' => 'ENTERPRISE özel teklif',
    ];
    public const CONTACT_LIMIT = 5;          // IP başına
    public const CONTACT_WINDOW = 3600;      // saniye
    public const HONEYPOT = 'website';

    public static function page(Request $q, string $path): Response
    {
        $page = Pages::ALL[$path];
        $vars = ['path' => $path, 'page' => $page];
        if (in_array($page['template'], ['home', 'pricing'], true)) $vars['plans'] = self::plans();
        if (in_array($page['template'], ['home', 'integrations'], true)) $vars['integrations'] = self::integrations();
        if ($page['template'] === 'faq') $vars['faq'] = Faq::items();
        return View::respond(View::render($page['template'], $vars));
    }

    /** Paketler her zaman canlı `plans` tablosundan (Billing::publicPlans) okunur; asla sabit yazılmaz. */
    public static function plans(): array
    {
        try { return Billing::publicPlans(); }
        catch (\Throwable $e) { Log::error('marketing.plans_unavailable', ['err' => $e->getMessage()]); return []; }
    }

    public static function integrations(): array { return require __DIR__ . '/config/integrations.php'; }

    public static function supportEmail(): ?string
    {
        $e = Config::get('support_email');
        return is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    // ---------------------------------------------------------------- İletişim

    public static function contactForm(Request $q, array $old = [], array $errors = [], ?string $formError = null, int $status = 200): Response
    {
        $sent = false;
        if ($status === 200 && Session::get('contact_sent')) { $sent = true; Session::set('contact_sent', null); }
        $kind = (string)($old['kind'] ?? $q->query['konu'] ?? 'contact');
        if (!isset(self::CONTACT_KINDS[$kind])) $kind = 'contact';
        $vars = [
            'path' => '/iletisim', 'page' => Pages::ALL['/iletisim'],
            'csrf' => Session::csrf(), 'old' => $old + ['kind' => $kind], 'errors' => $errors, 'formError' => $formError, 'sent' => $sent,
        ];
        return View::respond(View::render('contact', $vars), $status, false);
    }

    public static function contactSubmit(Request $q): Response
    {
        $in = [];
        foreach (['name', 'email', 'phone', 'company', 'message', 'kind', 'kvkk', '_csrf', self::HONEYPOT] as $k)
            $in[$k] = is_string($q->post[$k] ?? null) ? trim($q->post[$k]) : '';
        $old = array_intersect_key($in, array_flip(['name', 'email', 'phone', 'company', 'message', 'kind', 'kvkk']));

        if (!Session::checkCsrf($in['_csrf']))
            return self::contactForm($q, $old, [], 'Oturum güvenlik anahtarı geçersiz ya da süresi dolmuş. Lütfen formu yeniden gönderin.', 419);

        // Bal küpü dolu → bot. Kayıt yapılmaz; bota ayırt edici yanıt verilmez.
        if ($in[self::HONEYPOT] !== '') {
            Log::warning('marketing.contact_honeypot', ['ip' => $q->ip]);
            Session::set('contact_sent', true);
            return Response::redirect('/iletisim?gonderildi=1#form', 303);
        }

        try { RateLimiter::hit('contact|' . $q->ip, self::CONTACT_LIMIT, self::CONTACT_WINDOW); }
        catch (HttpError $e) {
            return self::contactForm($q, $old, [], 'Kısa sürede çok fazla mesaj gönderildi. Lütfen bir saat sonra tekrar deneyin.', 429);
        }

        $errors = self::validateContact($in);
        if ($errors) return self::contactForm($q, $old, $errors, 'Lütfen işaretli alanları kontrol edin.', 422);

        Database::platform()->insert('contact_requests', [
            'name' => $in['name'], 'email' => mb_strtolower($in['email']), 'phone' => $in['phone'] !== '' ? $in['phone'] : null,
            'company' => $in['company'] !== '' ? $in['company'] : null, 'message' => $in['message'], 'kind' => $in['kind'],
            'ip' => mb_substr($q->ip, 0, 64), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        Session::set('contact_sent', true);
        return Response::redirect('/iletisim?gonderildi=1#form', 303);
    }

    /** @return array<string,string> alan → Türkçe hata */
    public static function validateContact(array $in): array
    {
        $e = [];
        $len = fn(string $k) => mb_strlen($in[$k] ?? '');
        if ($len('name') < 2) $e['name'] = 'Adınızı ve soyadınızı yazın.';
        elseif ($len('name') > 160) $e['name'] = 'Ad soyad en fazla 160 karakter olabilir.';
        if (($in['email'] ?? '') === '') $e['email'] = 'E-posta adresinizi yazın.';
        elseif ($len('email') > 190 || !filter_var($in['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Geçerli bir e-posta adresi yazın (ör. ad@firma.com).';
        if (($in['phone'] ?? '') !== '' && !preg_match('/^\+?[0-9 ()\-]{7,30}$/', $in['phone'])) $e['phone'] = 'Telefon numarası yalnız rakam, boşluk, +, ( ) ve - içerebilir.';
        if ($len('company') > 200) $e['company'] = 'Firma adı en fazla 200 karakter olabilir.';
        if ($len('message') < 10) $e['message'] = 'Mesajınız en az 10 karakter olmalı.';
        elseif ($len('message') > 5000) $e['message'] = 'Mesajınız en fazla 5.000 karakter olabilir.';
        if (!isset(self::CONTACT_KINDS[$in['kind'] ?? ''])) $e['kind'] = 'Bir konu seçin.';
        if (($in['kvkk'] ?? '') !== '1') $e['kvkk'] = 'Devam etmek için aydınlatma metnini okuduğunuzu onaylayın.';
        return $e;
    }

    // ---------------------------------------------------------------- SEO dosyaları

    public static function sitemap(): Response
    {
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (Pages::ALL as $path => $p)
            $x .= '  <url><loc>' . View::e(View::url($path)) . '</loc><changefreq>' . $p['changefreq'] . '</changefreq><priority>' . $p['priority'] . "</priority></url>\n";
        $x .= "</urlset>\n";
        return new Response(200, $x, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    public static function robots(): Response
    {
        $prod = Config::isProd();
        $t = "User-agent: *\n" . ($prod ? "Disallow: /api/\nDisallow: /app/\n" : "Disallow: /\n") . "\nSitemap: " . View::url('/sitemap.xml') . "\n";
        return new Response(200, $t, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    public static function notFound(Request $q): Response
    {
        $page = ['template' => '404', 'title' => 'Sayfa bulunamadı | PROFIT360', 'description' => 'Aradığınız sayfa bulunamadı.', 'noindex' => true];
        return View::respond(View::render('404', ['path' => $q->path, 'page' => $page]), 404, false);
    }
}
