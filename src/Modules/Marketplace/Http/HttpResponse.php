<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

final class HttpResponse
{
    public function __construct(public readonly int $status, public readonly string $body, public readonly array $headers = []) {}

    /** JSON gövde (dizi değilse boş dizi). */
    public function json(): array { $d = json_decode($this->body, true); return is_array($d) ? $d : []; }
    public function ok(): bool { return $this->status >= 200 && $this->status < 300; }
    public function header(string $k): ?string { return $this->headers[strtolower($k)] ?? null; }
}
