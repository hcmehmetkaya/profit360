<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\App;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\Request;
use Profit360\Modules\Billing\Providers\PaytrProvider;

/** Billing / Admin / Integration testleri için ortak yardımcılar. */
trait CommercialHelpers
{
    /** Super admin oturumu (kullanıcı kaydı + bayrak). */
    protected function superadmin(string $email = 'root@profit360.test'): array
    {
        $s = $this->browser();
        $j = $this->register($s, $email, 'SA Firma ' . substr(md5($email), 0, 6));
        Database::platform()->q("UPDATE users SET is_superadmin=1 WHERE id=?", [$j['user']['id']]);
        return $s;
    }

    protected function paytrConfig(bool $testMode): void
    {
        Config::set('billing.paytr', ['merchant_id' => '123456', 'key' => 'TESTKEY0123456789', 'salt' => 'TESTSALT987654321', 'test_mode' => $testMode]);
        PaytrProvider::$http = fn(string $url, array $post) => json_encode(['status' => 'success', 'token' => 'tok_' . $post['merchant_oid']]);
    }

    /** PayTR sunucusunun göndereceği gibi form-urlencoded bildirim. */
    protected function paytrCallback(array $fields, ?string $hash = null): array
    {
        $c = Config::get('billing.paytr');
        $fields['hash'] = $hash ?? PaytrProvider::callbackHash((string)$fields['merchant_oid'], (string)$fields['status'], (string)$fields['total_amount'], (string)$c['salt'], (string)$c['key']);
        $body = http_build_query($fields);
        $parsed = []; parse_str($body, $parsed);
        $res = App::get()->handle(new Request('POST', '/api/v1/billing/paytr/callback', [], $parsed, ['content-type' => 'application/x-www-form-urlencoded'], $body, [], '185.0.0.' . random_int(1, 250)));
        return [$res->status, $res->body];
    }

    protected function setSub(int $cid, array $set): void
    {
        Database::platform()->update('subscriptions', $set, 'company_id=?', [$cid]);
    }

    protected function sub(int $cid): array
    {
        return Database::platform()->one("SELECT * FROM subscriptions WHERE company_id=?", [$cid]);
    }
}
