<?php
declare(strict_types=1);

namespace Profit360\Core\Http;

use RuntimeException;

/** API hatası: { "error": { "code", "message", "fields"? } } olarak döner. Mesajlar kullanıcıya gösterilebilir Türkçe metindir. */
final class HttpError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [], public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function validation(array $fields, string $message = 'Lütfen işaretli alanları kontrol edin.'): self { return new self(422, 'validation_failed', $message, $fields); }
    public static function notFound(string $what = 'Kayıt'): self { return new self(404, 'not_found', "$what bulunamadı."); }
    public static function forbidden(string $message = 'Bu işlem için yetkiniz yok.'): self { return new self(403, 'forbidden', $message); }
    public static function planLimit(string $message, array $extra = []): self { return new self(402, 'plan_limit', $message, [], $extra); }
}
