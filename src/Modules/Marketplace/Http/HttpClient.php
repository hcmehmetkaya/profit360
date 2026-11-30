<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

/**
 * Pazaryeri HTTP taşıyıcısı. Uygulamalar: CurlHttpClient (gerçek), FakeHttpClient (testler, fikstür),
 * ResilientHttpClient (yeniden deneme + mağaza bazlı hız düzenleme; diğerlerini sarar).
 * Başlıklar (Authorization dahil) hiçbir uygulamada LOGLANMAZ.
 */
interface HttpClient
{
    /**
     * @param array<string,string> $headers  ad => değer
     * @param array<string,mixed>  $query
     * @param array{timeout?:int, connect_timeout?:int, pacing_key?:string, min_interval_ms?:int} $opts
     * @throws TransportError bağlantı kurulamazsa
     */
    public function request(string $method, string $url, array $headers = [], array $query = [], ?string $body = null, array $opts = []): HttpResponse;
}
