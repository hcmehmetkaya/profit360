<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Import;

/** Satır doğrulama hatası (alan + Türkçe mesaj). */
final class FieldError extends \RuntimeException
{
    public function __construct(public readonly string $field, string $message) { parent::__construct($message); }
}
