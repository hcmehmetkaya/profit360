<?php
declare(strict_types=1);

namespace Profit360\Core;

use RuntimeException;

/** Bağımlılıksız SMTP istemcisi: SSL (465) ya da STARTTLS (587), AUTH LOGIN, UTF-8 multipart/alternative. */
final class SmtpClient
{
    /** @var resource|null */
    private $s = null;

    public function __construct(private array $c) {}

    public function send(string $from, string $fromName, string $to, string $subject, string $html, string $text): void
    {
        $host = (string)($this->c['host'] ?? ''); $port = (int)($this->c['port'] ?? 587); $enc = (string)($this->c['encryption'] ?? ($port === 465 ? 'ssl' : 'tls'));
        if ($host === '') throw new RuntimeException('SMTP sunucusu tanımlı değil.');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Geçersiz alıcı.');
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $this->s = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException("SMTP bağlantısı kurulamadı: $errstr");
        stream_set_timeout($this->s, 20);
        $this->expect(220);
        $ehlo = 'EHLO ' . (parse_url((string)Config::get('app_url'), PHP_URL_HOST) ?: 'localhost');
        $this->cmd($ehlo, 250);
        if ($enc === 'tls') {
            $this->cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('STARTTLS başarısız.');
            $this->cmd($ehlo, 250);
        }
        if (!empty($this->c['username'])) {
            $this->cmd('AUTH LOGIN', 334);
            $this->cmd(base64_encode((string)$this->c['username']), 334);
            $this->cmd(base64_encode((string)($this->c['password'] ?? '')), 235);
        }
        $this->cmd("MAIL FROM:<$from>", 250);
        $this->cmd("RCPT TO:<$to>", [250, 251]);
        $this->cmd('DATA', 354);
        $b = 'b' . bin2hex(random_bytes(8));
        $enc8 = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $msg = "Date: " . date('r') . "\r\nFrom: " . $enc8($fromName) . " <$from>\r\nTo: <$to>\r\nSubject: " . $enc8($subject) . "\r\nMIME-Version: 1.0\r\n"
            . "Message-ID: <" . bin2hex(random_bytes(12)) . "@" . (explode('@', $from)[1] ?? 'localhost') . ">\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n"
            . "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
            . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
        fwrite($this->s, str_replace("\n.", "\n..", $msg) . "\r\n.\r\n");
        $this->expect(250);
        $this->cmd('QUIT', 221);
        fclose($this->s);
    }

    private function cmd(string $c, int|array $code): void { fwrite($this->s, $c . "\r\n"); $this->expect($code); }
    private function expect(int|array $code): void
    {
        $resp = '';
        while (($line = fgets($this->s, 515)) !== false) { $resp .= $line; if (isset($line[3]) && $line[3] === ' ') break; }
        if (!in_array((int)substr($resp, 0, 3), (array)$code, true)) throw new RuntimeException('SMTP: ' . trim(substr($resp, 0, 200)));
    }
}
