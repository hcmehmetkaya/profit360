<?php
declare(strict_types=1);

namespace Profit360\Core;

/** Merkezi JSON satır günlüğü: storage/logs/app-YYYY-MM-DD.log. Şifre, anahtar, token, kart bilgisi gibi alanlar temizlenir. */
final class Log
{
    private const SENSITIVE = '/pass|secret|token|api[_-]?key|authorization|cookie|card|cvv|iban|credential|signature|hash|session/i';

    public static function info(string $msg, array $ctx = []): void { self::write('info', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::write('warning', $msg, $ctx); }
    public static function error(string $msg, array $ctx = []): void { self::write('error', $msg, $ctx); }

    public static function redact(mixed $v, string $key = ''): mixed
    {
        if ($key !== '' && preg_match(self::SENSITIVE, $key)) return '[gizli]';
        if (is_array($v)) { $o = []; foreach ($v as $k => $x) $o[$k] = self::redact($x, (string)$k); return $o; }
        if (is_string($v)) {
            $v = preg_replace('/(Basic|Bearer)\s+[A-Za-z0-9+\/=._-]+/i', '$1 [gizli]', $v);
            // serbest metindeki "api_secret=...", "password: ...", "?apiKey=..." biçimleri
            $v = preg_replace('/\b([a-z_-]*(?:pass(?:word)?|secret|token|api[_-]?key|apikey|salt|signature)[a-z_-]*)(["\']?\s*[=:]\s*["\']?)[^\s&"\',;}]+/i', '$1$2[gizli]', (string)$v);
            $v = preg_replace('/\b\d{13,19}\b/', '[kart?]', (string)$v);
        }
        return $v;
    }

    private static function write(string $level, string $msg, array $ctx): void
    {
        $line = json_encode(['t' => date('c'), 'level' => $level, 'msg' => $msg, 'company' => Tenant::id(), 'ctx' => self::redact($ctx)], JSON_UNESCAPED_UNICODE) . "\n";
        $dir = Config::get('storage') . '/logs';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        @file_put_contents("$dir/app-" . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        if (Config::get('env') === 'development' && PHP_SAPI === 'cli' && $level === 'error') fwrite(STDERR, $line);
    }
}
