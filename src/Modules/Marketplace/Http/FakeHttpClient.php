<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

/**
 * Fikstür HTTP istemcisi (testler — gerçek ağ YOK).
 * Kural: on(method, yol regex, yanıt) ; yanıt = HttpResponse | dizi (200 JSON) | callable(array $req): HttpResponse|array.
 * Eşleşen ilk kural kullanılır; `times` verilirse o kadar kullanımdan sonra devre dışı kalır. Eşleşme yoksa $fallback.
 */
final class FakeHttpClient implements HttpClient
{
    private array $rules = [];
    /** @var array<int,array{method:string,url:string,path:string,query:array,headers:array,body:?string}> */
    public array $requests = [];
    /** @var callable */
    public $fallback;

    public function __construct(?callable $fallback = null)
    {
        $this->fallback = $fallback ?? fn(array $r) => new HttpResponse(404, '{"message":"fixture not found"}');
    }

    public function on(string $method, string $pathRegex, HttpResponse|array|\Closure $response, ?int $times = null): self
    {
        $this->rules[] = ['m' => strtoupper($method), 're' => $pathRegex, 'r' => $response, 'left' => $times];
        return $this;
    }

    public function request(string $method, string $url, array $headers = [], array $query = [], ?string $body = null, array $opts = []): HttpResponse
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $req = ['method' => strtoupper($method), 'url' => $url, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body];
        $this->requests[] = $req;
        foreach ($this->rules as $i => $rule) {
            if ($rule['m'] !== $req['method'] || !preg_match($rule['re'], $path)) continue;
            if ($rule['left'] !== null) { if ($rule['left'] <= 0) continue; $this->rules[$i]['left']--; }
            return self::wrap($rule['r'] instanceof \Closure ? ($rule['r'])($req) : $rule['r']);
        }
        return self::wrap(($this->fallback)($req));
    }

    private static function wrap(HttpResponse|array $r): HttpResponse
    {
        return $r instanceof HttpResponse ? $r : new HttpResponse(200, json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    /** Belirli yola yapılan istekler */
    public function requestsTo(string $pathRegex): array { return array_values(array_filter($this->requests, fn($r) => preg_match($pathRegex, $r['path']))); }
}
