<?php
declare(strict_types=1);

namespace Profit360\Core;

use Profit360\Core\Db\Database;

/**
 * E-posta: önce mail_outbox'a yazılır (işlemle birlikte), worker gönderir. Sürücüler: log (geliştirme) | smtp.
 * Şablonlar sade, marka renkli HTML + düz metin.
 */
final class Mailer
{
    public static function queue(string $to, string $subject, string $heading, string $bodyHtml, ?string $ctaUrl = null, ?string $ctaLabel = null): void
    {
        $brand = 'KOBIFIX PROFIT360';
        $cta = $ctaUrl ? '<p style="margin:28px 0"><a href="' . htmlspecialchars($ctaUrl) . '" style="background:#059669;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">' . htmlspecialchars((string)$ctaLabel) . '</a></p><p style="color:#64748b;font-size:12px">Düğme çalışmazsa bu adresi tarayıcınıza yapıştırın:<br>' . htmlspecialchars($ctaUrl) . '</p>' : '';
        $html = '<!doctype html><html lang="tr"><body style="margin:0;background:#f1f5f9;font-family:Inter,Segoe UI,Arial,sans-serif;color:#0f172a">'
            . '<div style="max-width:560px;margin:32px auto;background:#fff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0">'
            . '<div style="background:#0b1324;color:#fff;padding:20px 28px;font-weight:700;letter-spacing:.3px">' . $brand . '</div>'
            . '<div style="padding:28px"><h1 style="font-size:20px;margin:0 0 16px">' . htmlspecialchars($heading) . '</h1>' . $bodyHtml . $cta . '</div>'
            . '<div style="padding:16px 28px;background:#f8fafc;color:#64748b;font-size:12px">Bu e-posta ' . $brand . ' hesabınızla ilgili olarak gönderildi.</div></div></body></html>';
        $text = $heading . "\n\n" . trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $bodyHtml)))) . ($ctaUrl ? "\n\n$ctaLabel: $ctaUrl" : '');
        Database::platform()->insert('mail_outbox', ['to_email' => $to, 'subject' => $subject, 'body_html' => $html, 'body_text' => $text, 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s')]);
    }

    /** Worker: bekleyen e-postaları gönderir. */
    public static function flush(int $limit = 50): int
    {
        $db = Database::platform(); $n = 0;
        foreach ($db->all("SELECT * FROM mail_outbox WHERE status='pending' AND attempts < 5 ORDER BY id LIMIT $limit") as $m) {
            try {
                self::send($m['to_email'], $m['subject'], $m['body_html'], (string)$m['body_text']);
                $db->q("UPDATE mail_outbox SET status='sent', sent_at=NOW(), attempts=attempts+1 WHERE id=?", [$m['id']]);
                $n++;
            } catch (\Throwable $e) {
                $db->q("UPDATE mail_outbox SET attempts=attempts+1, last_error=?, status=IF(attempts+1>=5,'failed','pending') WHERE id=?", [mb_substr($e->getMessage(), 0, 500), $m['id']]);
            }
        }
        return $n;
    }

    private static function send(string $to, string $subject, string $html, string $text): void
    {
        $driver = Config::get('mail.driver');
        if ($driver === 'log') {
            $dir = Config::get('storage') . '/logs';
            @file_put_contents("$dir/mail.log", json_encode(['t' => date('c'), 'to' => $to, 'subject' => $subject, 'text' => $text], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            return;
        }
        if ($driver === 'smtp') { (new SmtpClient((array)Config::get('mail.smtp')))->send((string)Config::get('mail.from'), (string)Config::get('mail.from_name'), $to, $subject, $html, $text); return; }
        throw new \RuntimeException("Bilinmeyen e-posta sürücüsü: $driver");
    }
}
