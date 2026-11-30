<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

use Profit360\Core\Config;

/** Gerçek HTTP taşıyıcısı (curl). Zaman aşımları config `marketplace.http_timeout` (60) / `marketplace.connect_timeout` (12) — KOBIFIX360 ile aynı. */
final class CurlHttpClient implements HttpClient
{
    public function request(string $method, string $url, array $headers = [], array $query = [], ?string $body = null, array $opts = []): HttpResponse
    {
        if ($query) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        $h = [];
        foreach ($headers as $k => $v) $h[] = "$k: $v";
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int)($opts['timeout'] ?? Config::get('marketplace.http_timeout', 60)),
            CURLOPT_CONNECTTIMEOUT => (int)($opts['connect_timeout'] ?? Config::get('marketplace.connect_timeout', 12)),
            CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$respHeaders) {
                $p = explode(':', $line, 2);
                if (count($p) === 2) $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
                return strlen($line);
            },
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) throw new TransportError('Bağlantı kurulamadı' . ($err ? " ($err)" : '') . '.');
        return new HttpResponse($code, (string)$raw, $respHeaders);
    }
}
