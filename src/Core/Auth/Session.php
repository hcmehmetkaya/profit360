<?php
declare(strict_types=1);

namespace Profit360\Core\Auth;

use Profit360\Core\Config;
use Profit360\Core\Security\Crypto;

/**
 * Güvenli oturum: HttpOnly + SameSite=Lax + Secure çerez, girişte kimlik yenileme, boşta ve mutlak zaman aşımı,
 * oturum başına CSRF anahtarı. Testlerde (CLI) bellek içi dizi kullanılır.
 */
final class Session
{
    private static ?array $mem = null;   // CLI/test

    public static function start(): void
    {
        if (PHP_SAPI === 'cli') { self::$mem ??= []; return; }
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $c = Config::get('session');
        session_name($c['name']);
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => (bool)$c['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
        $now = time();
        if (isset($_SESSION['uid'])) {
            $idle = (int)$c['idle_minutes'] * 60; $abs = (int)$c['absolute_hours'] * 3600;
            if ($now - (int)($_SESSION['last'] ?? 0) > $idle || $now - (int)($_SESSION['born'] ?? 0) > $abs) { self::destroy(); session_start(); }
        }
        $_SESSION['last'] = $now;
    }

    public static function &data(): array
    {
        self::start();
        if (PHP_SAPI === 'cli') return self::$mem;
        return $_SESSION;
    }

    public static function get(string $k): mixed { $d = &self::data(); return $d[$k] ?? null; }
    public static function set(string $k, mixed $v): void { $d = &self::data(); $d[$k] = $v; }

    public static function login(int $userId, ?int $companyId): void
    {
        self::start();
        if (PHP_SAPI !== 'cli') session_regenerate_id(true);
        $d = &self::data();
        $d = ['uid' => $userId, 'cid' => $companyId, 'born' => time(), 'last' => time(), 'csrf' => Crypto::token(24)];
    }

    public static function destroy(): void
    {
        if (PHP_SAPI === 'cli') { self::$mem = []; return; }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
        }
    }

    public static function csrf(): string
    {
        $t = self::get('csrf');
        if (!$t) { $t = Crypto::token(24); self::set('csrf', $t); }
        return $t;
    }

    public static function checkCsrf(?string $token): bool { $t = self::get('csrf'); return is_string($t) && is_string($token) && hash_equals($t, $token); }

    /** Testler için: CLI oturumunu değiştir. */
    public static function swap(?array $data): ?array { $old = self::$mem; self::$mem = $data; return $old; }
}
