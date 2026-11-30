<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

final class ImportRegistry
{
    /** @var array<string, ImportHandler> */
    private static array $h = [];

    public static function register(ImportHandler $handler): void { self::$h[$handler->kind()] = $handler; }
    public static function get(string $kind): ?ImportHandler { return self::$h[$kind] ?? null; }
    /** @return array<string, ImportHandler> */
    public static function all(): array { return self::$h; }
}
