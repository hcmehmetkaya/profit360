<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

/** Pazaryeri hatası. Mesaj kullanıcıya gösterilebilir Türkçe metindir; kimlik bilgisi ASLA içermez. */
final class MarketplaceError extends \RuntimeException
{
    public const AUTH = 'auth';
    public const RATE_LIMIT = 'rate_limit';
    public const NETWORK = 'network';
    public const HTTP = 'http';
    public const CONFIG = 'config';

    public function __construct(public readonly string $kind, string $message, public readonly int $httpStatus = 0)
    {
        parent::__construct($message);
    }

    public function isAuth(): bool { return $this->kind === self::AUTH; }
}
