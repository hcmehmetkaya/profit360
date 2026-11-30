<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketing;

use Profit360\Core\Config;
use Profit360\Core\Http\Response;

/**
 * Satış sitesi şablon motoru: düz PHP şablonları + ortak yerleşim. Tüm çıktı e() ile kaçışlanır.
 * Satış sayfaları satır içi betik/stil KULLANMAZ; sıkı CSP başlığı bu sayede mümkündür.
 */
final class View
{
    /** Satış sayfaları için sıkı içerik güvenliği politikası (satır içi betik ve stil yok). */
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; "
        . "form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";

    public static function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    public static function baseUrl(): string { return rtrim((string)Config::get('app_url', ''), '/'); }

    public static function url(string $path): string { return self::baseUrl() . ($path === '/' ? '/' : $path); }

    /** Önbellek kırıcı sürümlü varlık yolu */
    public static function asset(string $rel): string
    {
        $f = dirname(__DIR__, 3) . '/public/assets/' . $rel;
        return '/assets/' . $rel . (is_file($f) ? '?v=' . substr(md5((string)filemtime($f) . filesize($f)), 0, 8) : '');
    }

    /** "1499.00" → "1.499" ; "399.50" → "399,50" (TL, Türkçe biçim) */
    public static function price(?string $decimal): string
    {
        if ($decimal === null) return '';
        $f = (float)$decimal;
        $dec = abs($f - floor($f)) > 0.001 ? 2 : 0;
        return number_format($f, $dec, ',', '.');
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }

    /** Şablonu yerleşim içinde işler. $vars: path, page(title, description, ...) + şablona özel veriler. */
    public static function render(string $template, array $vars = []): string
    {
        $vars['content'] = self::partial($template, $vars);
        return self::partial('layout', $vars);
    }

    public static function partial(string $template, array $vars = []): string
    {
        $file = __DIR__ . '/templates/' . $template . '.php';
        if (!preg_match('#^[a-z0-9/_-]+$#', $template) || !is_file($file)) throw new \RuntimeException("Şablon yok: $template");
        extract($vars, EXTR_SKIP);
        ob_start();
        try { require $file; return (string)ob_get_clean(); }
        catch (\Throwable $t) { ob_end_clean(); throw $t; }
    }

    public static function respond(string $html, int $status = 200, bool $cacheable = true): Response
    {
        $res = Response::html($html, $status);
        $res->headers['Content-Security-Policy'] = self::CSP;
        $res->headers['Cache-Control'] = $cacheable && $status === 200 ? 'public, max-age=300' : 'no-store';
        return $res;
    }
}
