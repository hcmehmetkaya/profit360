<?php
declare(strict_types=1);

namespace Profit360\Core\Security;

use Profit360\Core\Config;
use RuntimeException;

/**
 * Pazaryeri API anahtarları gibi sırların şifrelenmesi: libsodium XSalsa20-Poly1305 (kimlik doğrulamalı).
 * Anahtar: config app_key (base64, 32 bayt). Biçim: "v1:" + base64(nonce|ciphertext). Anahtar rotasyonu için sürüm öneki.
 */
final class Crypto
{
    private static function key(string $purpose): string
    {
        $raw = base64_decode((string)Config::get('app_key'), true);
        if (!$raw || strlen($raw) < 32) throw new RuntimeException('app_key tanımlı değil ya da 32 bayttan kısa (config/config.php).');
        return sodium_crypto_generichash($purpose, $raw, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public static function encrypt(string $plain, string $purpose = 'secrets'): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key($purpose)));
    }

    public static function decrypt(?string $enc, string $purpose = 'secrets'): ?string
    {
        if ($enc === null || $enc === '') return null;
        if (!str_starts_with($enc, 'v1:')) throw new RuntimeException('Bilinmeyen şifre biçimi.');
        $raw = base64_decode(substr($enc, 3), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 16) throw new RuntimeException('Bozuk şifreli veri.');
        $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key($purpose));
        if ($p === false) throw new RuntimeException('Şifre çözülemedi (app_key değişmiş olabilir).');
        return $p;
    }

    public static function encryptJson(array $data): string { return self::encrypt(json_encode($data, JSON_UNESCAPED_UNICODE)); }
    public static function decryptJson(?string $enc): array { $p = self::decrypt($enc); return $p === null ? [] : (array)json_decode($p, true); }

    public static function hmac(string $data, string $purpose = 'sign'): string { return hash_hmac('sha256', $data, self::key($purpose)); }
    public static function token(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
    public static function hashToken(string $token): string { return hash('sha256', $token); }

    /** Kullanıcıya gösterim: "abcd••••wxyz" */
    public static function mask(?string $s): string { $s = (string)$s; $n = strlen($s); return $n <= 8 ? str_repeat('•', $n) : substr($s, 0, 4) . '••••' . substr($s, -4); }
}
