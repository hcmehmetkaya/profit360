<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\App;
use Profit360\Core\Auth\Session;
use Profit360\Core\Config;
use Profit360\Core\Http\Request;
use Profit360\Modules\Marketplace\Http\FakeHttpClient;
use Profit360\Modules\Marketplace\MarketplaceRegistry;

/** Pazaryeri / mağaza / aktarım entegrasyon testleri için ortak yardımcılar (fikstür HTTP — gerçek ağ yok). */
abstract class MarketplaceTestCase extends ApiTestCase
{
    public const TY_CRED = ['seller_id' => '123456', 'api_key' => 'TYKEY-abcdef', 'api_secret' => 'TYSECRET-zyx987-GIZLI'];
    public const HB_CRED = ['merchant_id' => 'm-42', 'service_key' => 'HBKEY-s3cr3t-GIZLI', 'integrator_user' => 'kobifix_dev'];

    protected function tearDown(): void { MarketplaceRegistry::useHttpClient(null); parent::tearDown(); }

    public static function fixture(string $name): array { return json_decode((string)file_get_contents(__DIR__ . '/../Fixtures/marketplace/' . $name), true); }

    protected function tyFake(?array &$state = null): FakeHttpClient
    {
        $orders = self::fixture('trendyol_orders.json'); $fin = self::fixture('trendyol_finance.json');
        return (new FakeHttpClient())
            ->on('GET', '#/integration/order/sellers/123456/v2/orders$#', function (array $q) use ($orders, &$state) { return $state['orders'] ?? $orders; })
            ->on('GET', '#/integration/finance/che/sellers/123456/(settlements|otherfinancials)$#', function (array $q) use ($fin) {
                $ep = str_ends_with($q['path'], 'settlements') ? 'settlements' : 'otherfinancials';
                $rows = array_values(array_filter($fin[$ep], fn($x) => $x['transactionType'] === $q['query']['transactionType']));
                return ['content' => $rows, 'totalPages' => $rows ? 1 : 0, 'page' => 0];
            });
    }

    protected function hbFake(array &$state): FakeHttpClient
    {
        $fx = self::fixture('hepsiburada.json');
        $pick = function (string $k, $default) use (&$state) { return function (array $q) use (&$state, $k, $default) { return $state[$k] ?? $default; }; };
        return (new FakeHttpClient())
            ->on('GET', '#/orders/merchantid/m-42$#', $pick('open', $fx['open']))
            ->on('GET', '#/packages/merchantid/m-42$#', $pick('packages', []))
            ->on('GET', '#/packages/merchantid/m-42/delivered$#', function (array $q) use (&$state, $fx) { return ($state['delivered'] ?? false) ? $fx['delivered'] : []; })
            ->on('GET', '#/packages/merchantid/m-42/(shipped|undelivered)$#', [])
            ->on('GET', '#/orders/merchantid/m-42/cancelled$#', [])
            ->on('GET', '#/transactions/merchantid/m-42$#', function (array $q) use (&$state) { return $state['transactions'] ?? []; });
    }

    /** multipart dosya yüklemesi (Request'i doğrudan kurar). */
    protected function upload(array &$session, string $kind, string $filename, string $content, array $post = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'p360up');
        file_put_contents($tmp, $content);
        Session::swap($session);
        $req = new Request('POST', '/api/v1/imports', [], ['kind' => $kind] + $post, ['x-csrf-token' => Session::csrf()], '',
            ['file' => ['name' => $filename, 'tmp_name' => $tmp, 'size' => strlen($content), 'error' => UPLOAD_ERR_OK]], '127.0.0.' . random_int(1, 250));
        $res = App::get()->handle($req);
        $session = Session::swap(null) ?? [];
        @unlink($tmp);
        return [$res->status, json_decode($res->body, true) ?? ['raw' => $res->body]];
    }

    protected function logContents(): string
    {
        $out = '';
        foreach (glob(Config::get('storage') . '/logs/*.log') ?: [] as $f) $out .= (string)file_get_contents($f);
        return $out;
    }
}
