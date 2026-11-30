<?php
declare(strict_types=1);

namespace Profit360\Core\Security;

use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;

/** Sabit pencereli hız sınırı (platform DB). Ölçek büyüdüğünde Redis'e taşınabilir; arayüz aynı kalır. */
final class RateLimiter
{
    public static function hit(string $key, int $max, int $seconds): void
    {
        $win = intdiv(time(), $seconds) * $seconds;
        $k = substr(hash('sha256', $key), 0, 40);
        $db = Database::platform();
        $db->q("INSERT INTO rate_limits(k, window_start, hits) VALUES(?,?,1) ON DUPLICATE KEY UPDATE hits = hits + 1", [$k, $win]);
        $hits = (int)$db->val("SELECT hits FROM rate_limits WHERE k=? AND window_start=?", [$k, $win]);
        if (random_int(1, 200) === 1) $db->q("DELETE FROM rate_limits WHERE window_start < ?", [time() - 86400]);
        if ($hits > $max) throw new HttpError(429, 'rate_limited', 'Çok fazla deneme yaptınız. Lütfen biraz sonra tekrar deneyin.', [], ['retry_after' => $win + $seconds - time()]);
    }
}
