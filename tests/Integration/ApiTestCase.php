<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Profit360\Core\App;
use Profit360\Core\Auth\Session;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Migrator;
use Profit360\Core\Http\Request;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Tenant;

/**
 * Gerçek çekirdeği (router + güvenlik hattı + veritabanı) süreç içinde çalıştıran test tabanı.
 * Ayrı test veritabanları kullanır: p360_test_platform + p360_test_t_<id>. Her test sınıfı temiz başlar.
 */
abstract class ApiTestCase extends TestCase
{
    protected static bool $booted = false;

    public static function setUpBeforeClass(): void
    {
        // Paralel çalışan test süreçleri birbirinin veritabanını silmesin: P360_TEST_PREFIX=p360_x1_ gibi
        $px = getenv('P360_TEST_PREFIX') ?: 'p360_test_';
        if (!preg_match('/^p360_[a-z0-9]+_$/', $px)) throw new \RuntimeException('P360_TEST_PREFIX biçimi: p360_<harf/rakam>_');
        Config::load(['env' => 'testing', 'db' => ['platform' => $px . 'platform', 'tenant_prefix' => $px . 't_'], 'mail' => ['driver' => 'log']]);
        App::resetForTests();
        $srv = Database::server();
        foreach ($srv->query("SHOW DATABASES")->fetchAll(\PDO::FETCH_COLUMN) as $db) if (str_starts_with($db, $px)) $srv->exec("DROP DATABASE `$db`");
        $srv->exec("CREATE DATABASE `{$px}platform` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        Database::reset();
        Migrator::run(Database::platform(), 'platform');
        App::get();
    }

    /** Yeni oturum (tarayıcı) — dizi olarak tutulur. */
    protected function browser(): array { return []; }

    /**
     * @return array{0:int,1:array} [status, json]
     */
    protected function call(array &$session, string $method, string $path, array $body = [], array $headers = [], bool $withCsrf = true): array
    {
        Session::swap($session);
        if ($withCsrf && !isset($headers['x-csrf-token'])) $headers['x-csrf-token'] = Session::csrf();
        $query = [];
        if ($method === 'GET' && $body) { $query = $body; $body = []; }
        $req = new Request($method, $path, $query, [], array_change_key_case($headers), $body ? json_encode($body) : '', [], '127.0.0.' . random_int(1, 250));
        $res = App::get()->handle($req);
        $session = Session::swap(null) ?? [];
        $json = json_decode($res->body, true);
        return [$res->status, is_array($json) ? $json : ['raw' => $res->body]];
    }

    protected function register(array &$s, string $email, string $company = 'Test Firma'): array
    {
        [$st, $j] = $this->call($s, 'POST', '/api/v1/auth/register', ['name' => 'Test Kişi', 'email' => $email, 'password' => 'GucluSifre123', 'company_name' => $company, 'accept_terms' => true]);
        $this->assertSame(200, $st, json_encode($j, JSON_UNESCAPED_UNICODE));
        return $j;
    }

    /** Firma bağlamında doğrudan DB işlemi (test verisi kurmak için). */
    protected function inTenant(int $companyId, callable $fn): mixed
    {
        Tenant::switchTo($companyId);
        try { return $fn(Database::tenant()); } finally { Tenant::set(null); }
    }

    protected function drainQueue(): void { Queue::drain(); }
}
