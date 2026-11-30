<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

/**
 * Yeniden deneme ve hız düzenleme sarmalayıcısı:
 *  - 429 ve 5xx yanıtlarında üstel bekleme ile yeniden dener (Retry-After başlığına uyar, üst sınır 30 sn).
 *  - Bağlantı hatalarında (TransportError) aynı şekilde yeniden dener.
 *  - pacing_key (mağaza) başına iki istek arasında en az min_interval_ms bekler.
 * Son denemenin yanıtı (429/5xx dahil) çağırana döner; yorumlamak adaptörün işidir.
 */
final class ResilientHttpClient implements HttpClient
{
    /** @var array<string,float> */
    private static array $lastAt = [];
    /** @var callable(int):void mikro saniye uyku — testlerde no-op */
    private $sleeper;
    public int $calls = 0;
    public int $retries = 0;

    public function __construct(private HttpClient $inner, private int $maxAttempts = 4, private int $baseDelayMs = 1200, ?callable $sleeper = null)
    {
        $this->sleeper = $sleeper ?? fn(int $us) => usleep($us);
    }

    public function request(string $method, string $url, array $headers = [], array $query = [], ?string $body = null, array $opts = []): HttpResponse
    {
        $key = (string)($opts['pacing_key'] ?? ''); $min = (int)($opts['min_interval_ms'] ?? 0);
        $last = null;
        for ($i = 1; $i <= $this->maxAttempts; $i++) {
            if ($key !== '' && $min > 0 && isset(self::$lastAt[$key])) {
                $wait = (int)(($min / 1000 - (microtime(true) - self::$lastAt[$key])) * 1_000_000);
                if ($wait > 0) ($this->sleeper)($wait);
            }
            if ($key !== '') self::$lastAt[$key] = microtime(true);
            $this->calls++;
            try {
                $res = $this->inner->request($method, $url, $headers, $query, $body, $opts);
            } catch (TransportError $e) {
                if ($i >= $this->maxAttempts) throw $e;
                $this->retries++;
                ($this->sleeper)($this->delayUs($i, null));
                continue;
            }
            $last = $res;
            if ($res->status !== 429 && $res->status < 500) return $res;
            if ($i < $this->maxAttempts) { $this->retries++; ($this->sleeper)($this->delayUs($i, $res->header('retry-after'))); }
        }
        return $last;
    }

    private function delayUs(int $attempt, ?string $retryAfter): int
    {
        if ($retryAfter !== null && ctype_digit(trim($retryAfter))) return min(30, (int)$retryAfter) * 1_000_000;
        return min(30_000, $this->baseDelayMs * (2 ** ($attempt - 1))) * 1000;
    }
}
