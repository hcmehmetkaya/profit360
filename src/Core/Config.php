<?php
declare(strict_types=1);

namespace Profit360\Core;

/** config/config.php (gitignore) → dizi. Ortam değişkenleri (P360_*) dosyayı ezer. */
final class Config
{
    private static ?array $c = null;

    public const DEFAULTS = [
        'env' => 'production',                // production | staging | development | testing
        'app_url' => 'http://localhost:8080',
        'app_key' => '',                      // base64 32 bayt: API anahtarı şifreleme + imzalar. KAYBEDİLİRSE ŞİFRELİ ANAHTARLAR AÇILAMAZ.
        'db' => ['host' => '127.0.0.1', 'port' => 3306, 'user' => 'root', 'pass' => '', 'platform' => 'p360_platform', 'tenant_prefix' => 'p360_t_'],
        'session' => ['name' => 'p360_sid', 'secure' => true, 'idle_minutes' => 480, 'absolute_hours' => 168],
        'mail' => ['driver' => 'log', 'from' => 'no-reply@profit360.local', 'from_name' => 'KOBIFIX PROFIT360', 'smtp' => []],
        'billing' => ['trial_days' => 14, 'providers' => ['manual'], 'paytr' => [], 'iyzico' => [], 'bank_info' => ''],
        'kobifix' => ['enabled' => false, 'base_url' => '', 'shared_secret' => ''],
        'marketplace' => ['trendyol_base' => 'https://apigw.trendyol.com', 'http_timeout' => 60],
        'storage' => null,
        'trusted_proxies' => [],
    ];

    public static function load(?array $override = null): void
    {
        $file = dirname(__DIR__, 2) . '/config/config.php';
        $c = self::DEFAULTS;
        if (is_file($file)) $c = array_replace_recursive($c, (array)require $file);
        foreach (['P360_ENV' => 'env', 'P360_APP_URL' => 'app_url', 'P360_APP_KEY' => 'app_key'] as $env => $k) if (($v = getenv($env)) !== false) $c[$k] = $v;
        foreach (['HOST' => 'host', 'PORT' => 'port', 'USER' => 'user', 'PASS' => 'pass', 'PLATFORM' => 'platform', 'TENANT_PREFIX' => 'tenant_prefix'] as $env => $k)
            if (($v = getenv('P360_DB_' . $env)) !== false) $c['db'][$k] = $v;
        if ($override) $c = array_replace_recursive($c, $override);
        $c['storage'] ??= dirname(__DIR__, 2) . '/storage';
        self::$c = $c;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        if (self::$c === null) self::load();
        $v = self::$c;
        foreach (explode('.', $path) as $p) { if (!is_array($v) || !array_key_exists($p, $v)) return $default; $v = $v[$p]; }
        return $v;
    }

    public static function isLoaded(): bool { return self::$c !== null; }

    public static function isProd(): bool { return self::get('env') === 'production'; }
    public static function set(string $path, mixed $value): void
    {
        if (self::$c === null) self::load();
        $ref = &self::$c; foreach (explode('.', $path) as $p) { $ref = &$ref[$p]; } $ref = $value;
    }
}
