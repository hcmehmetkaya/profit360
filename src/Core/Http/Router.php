<?php
declare(strict_types=1);

namespace Profit360\Core\Http;

/**
 * Basit yönlendirici. Her rota bir güvenlik profili taşır:
 *   auth    : 'none' | 'user' (giriş) | 'tenant' (giriş + etkin firma) | 'superadmin'
 *   perm    : rol izni (ör. 'costs.manage') — Permissions::ROLES
 *   feature : paket özelliği (ör. 'pricing') — Billing\Entitlements
 *   csrf    : yazma isteklerinde varsayılan true (çerez oturumu)
 *   rate    : [anahtar, max, saniye] — hız sınırı
 *   write_requires_active: abonelik süresi dolmuş firmada yazma kapalı (varsayılan true, tenant rotalarında)
 */
final class Router
{
    private array $routes = [];

    public function get(string $p, callable $h, array $o = []): void { $this->add('GET', $p, $h, $o); }
    public function post(string $p, callable $h, array $o = []): void { $this->add('POST', $p, $h, $o); }
    public function put(string $p, callable $h, array $o = []): void { $this->add('PUT', $p, $h, $o); }
    public function patch(string $p, callable $h, array $o = []): void { $this->add('PATCH', $p, $h, $o); }
    public function delete(string $p, callable $h, array $o = []): void { $this->add('DELETE', $p, $h, $o); }

    public function add(string $method, string $pattern, callable $handler, array $opts = []): void
    {
        $opts += ['auth' => 'tenant', 'perm' => null, 'feature' => null, 'csrf' => true, 'rate' => null, 'write_requires_active' => true];
        $re = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[^/]+)', rtrim($pattern, '/') ?: '/') . '$#';
        $this->routes[] = compact('method', 'pattern', 're', 'handler', 'opts');
    }

    /** @return array{0: array, 1: array}|null [route, params] ; 405 için ['__405'] */
    public function match(string $method, string $path): ?array
    {
        $allowed = false;
        foreach ($this->routes as $r) {
            if (!preg_match($r['re'], $path, $m)) continue;
            $allowed = true;
            if ($r['method'] !== $method && !($method === 'HEAD' && $r['method'] === 'GET')) continue;
            return [$r, array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY)];
        }
        return $allowed ? [['__405' => true], []] : null;
    }

    public function all(): array { return array_map(fn($r) => [$r['method'], $r['pattern'], $r['opts']], $this->routes); }
}
