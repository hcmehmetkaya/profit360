<?php
declare(strict_types=1);

namespace Profit360\Core\Http;

final class Response
{
    public function __construct(public int $status = 200, public string $body = '', public array $headers = []) {}

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json; charset=utf-8']);
    }
    public static function html(string $html, int $status = 200): self { return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']); }
    public static function redirect(string $to, int $status = 302): self { return new self($status, '', ['Location' => $to]); }
    public static function download(string $content, string $filename, string $mime): self
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        return new self(200, $content, ['Content-Type' => $mime, 'Content-Disposition' => "attachment; filename=\"$safe\"", 'X-Content-Type-Options' => 'nosniff']);
    }

    public function send(): void
    {
        http_response_code($this->status);
        $sec = [
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        foreach ($sec + $this->headers as $k => $v) header("$k: $v");
        echo $this->body;
    }
}
