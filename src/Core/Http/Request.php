<?php
declare(strict_types=1);

namespace Profit360\Core\Http;

use Profit360\Core\Config;

final class Request
{
    public array $params = [];      // yol parametreleri
    public ?array $user = null;     // giriş yapmış kullanıcı (platform users satırı)
    public ?array $membership = null;
    private ?array $jsonCache = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        public readonly string $rawBody = '',
        public readonly array $files = [],
        public readonly string $ip = '0.0.0.0',
    ) {}

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) if (str_starts_with($k, 'HTTP_')) $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        if (isset($_SERVER['CONTENT_TYPE'])) $headers['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        $path = '/' . trim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (in_array($ip, (array)Config::get('trusted_proxies', []), true) && !empty($headers['x-forwarded-for'])) $ip = trim(explode(',', $headers['x-forwarded-for'])[0]);
        return new self(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), $path, $_GET, $_POST, $headers, (string)file_get_contents('php://input'), $_FILES, $ip);
    }

    public function json(): array
    {
        if ($this->jsonCache !== null) return $this->jsonCache;
        if ($this->rawBody === '') return $this->jsonCache = $this->post;
        $d = json_decode($this->rawBody, true);
        if (!is_array($d)) throw new HttpError(400, 'invalid_json', 'Geçersiz JSON gövdesi.');
        return $this->jsonCache = $d;
    }

    public function input(string $k, mixed $default = null): mixed { return $this->json()[$k] ?? $this->query[$k] ?? $default; }
    public function header(string $k): ?string { return $this->headers[strtolower($k)] ?? null; }
    public function param(string $k): string { return (string)($this->params[$k] ?? ''); }
    public function intParam(string $k): int { $v = $this->param($k); if (!ctype_digit($v)) throw new HttpError(404, 'not_found', 'Kayıt bulunamadı.'); return (int)$v; }
    public function isWrite(): bool { return !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true); }
    public function userAgent(): string { return mb_substr((string)$this->header('user-agent'), 0, 255); }

    /** Sayfalama: ?page=1&per_page=50 (en fazla 200) */
    public function paging(int $max = 200): array
    {
        $page = max(1, (int)($this->query['page'] ?? 1));
        $per = min($max, max(1, (int)($this->query['per_page'] ?? 50)));
        return [$page, $per, ($page - 1) * $per];
    }
}
