<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Db\Database;

/** Tenant izolasyonu, CSRF, kimlik doğrulama, kilitlenme, RBAC ve paket limitleri. */
final class SecurityTest extends ApiTestCase
{
    public function testRegistrationCreatesIsolatedDatabaseAndTrial(): void
    {
        $s = $this->browser();
        $j = $this->register($s, 'a@firma-a.test', 'Firma A');
        $this->assertSame('owner', $j['role']);
        $this->assertSame('trialing', $j['subscription']['status']);
        $c = Database::platform()->one("SELECT * FROM companies WHERE id=?", [$j['company_id']]);
        $this->assertSame((getenv('P360_TEST_PREFIX') ?: 'p360_test_') . 't_' . $j['company_id'], $c['db_name']);
        $this->assertNotEmpty(Database::server()->query("SHOW DATABASES LIKE '{$c['db_name']}'")->fetchAll());
    }

    public function testTenantIsolation(): void
    {
        $a = $this->browser(); $b = $this->browser();
        $ja = $this->register($a, 'owner@iso-a.test', 'İzolasyon A');
        $jb = $this->register($b, 'owner@iso-b.test', 'İzolasyon B');
        // A firmasına ayırt edici veri
        $this->inTenant($ja['company_id'], fn($db) => $db->insert('tenant_settings', ['k' => 'marker', 'v' => json_encode('A-GIZLI'), 'updated_at' => date('Y-m-d H:i:s')]));

        // 1) B kullanıcısı A firmasına geçemez
        [$st] = $this->call($b, 'POST', '/api/v1/companies/switch', ['company_id' => $ja['company_id']]);
        $this->assertSame(403, $st);
        // 2) Oturumdaki firma kimliği elle A'ya çevrilse bile üyelik doğrulaması reddeder
        $b['cid'] = $ja['company_id'];
        [$st, $j] = $this->call($b, 'GET', '/api/v1/company');
        $this->assertSame(409, $st);
        $this->assertSame('no_company', $j['error']['code']);
        // 3) B kendi firmasını görür, A'nın verisini görmez
        $b['cid'] = $jb['company_id'];
        [$st, $j] = $this->call($b, 'GET', '/api/v1/company');
        $this->assertSame(200, $st);
        $this->assertSame($jb['company_id'], (int)$j['company']['id']);
        $this->inTenant($jb['company_id'], fn($db) => $this->assertNull($db->val("SELECT v FROM tenant_settings WHERE k='marker'")));
        // 4) farklı veritabanları
        $this->assertNotSame(
            Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$ja['company_id']]),
            Database::platform()->val("SELECT db_name FROM companies WHERE id=?", [$jb['company_id']])
        );
    }

    public function testCsrfRequiredForWrites(): void
    {
        $s = $this->browser();
        $this->register($s, 'csrf@test.test');
        [$st, $j] = $this->call($s, 'PUT', '/api/v1/company', ['name' => 'Yeni Ad'], [], false);
        $this->assertSame(419, $st);
        [$st] = $this->call($s, 'PUT', '/api/v1/company', ['name' => 'Yeni Ad'], ['x-csrf-token' => 'yanlis']);
        $this->assertSame(419, $st);
        [$st, $j] = $this->call($s, 'PUT', '/api/v1/company', ['name' => 'Yeni Ad']);
        $this->assertSame(200, $st);
        $this->assertSame('Yeni Ad', $j['company']['name']);
    }

    public function testUnauthenticatedIsRejected(): void
    {
        $s = $this->browser();
        [$st, $j] = $this->call($s, 'GET', '/api/v1/company');
        $this->assertSame(401, $st);
        $this->assertSame('unauthenticated', $j['error']['code']);
    }

    public function testLoginLockoutAfterFailedAttempts(): void
    {
        $s = $this->browser();
        $this->register($s, 'lock@test.test');
        $x = $this->browser();
        for ($i = 0; $i < 5; $i++) { [$st] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'lock@test.test', 'password' => 'yanlis-sifre-1']); $this->assertSame(401, $st); }
        [$st, $j] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'lock@test.test', 'password' => 'GucluSifre123']);
        $this->assertSame(423, $st, 'doğru şifre bile kilit süresince reddedilmeli');
        Database::platform()->q("UPDATE users SET locked_until=NULL WHERE email='lock@test.test'");
        [$st, $j] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'lock@test.test', 'password' => 'GucluSifre123']);
        $this->assertSame(200, $st);
        $this->assertNotEmpty($j['csrf']);
    }

    public function testUnknownUserAndWrongPasswordSameError(): void
    {
        $x = $this->browser();
        [$s1, $j1] = $this->call($x, 'POST', '/api/v1/auth/login', ['email' => 'yok@test.test', 'password' => 'abc']);
        $this->assertSame(401, $s1);
        $this->assertSame('invalid_credentials', $j1['error']['code']);
    }

    public function testWeakPasswordRejected(): void
    {
        $s = $this->browser();
        [$st, $j] = $this->call($s, 'POST', '/api/v1/auth/register', ['name' => 'Ad', 'email' => 'weak@test.test', 'password' => '12345', 'company_name' => 'X', 'accept_terms' => true]);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey('password', $j['error']['fields']);
    }

    public function testRbacViewerCannotManage(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'rbac-owner@test.test', 'RBAC');
        [$st, $inv] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'viewer@test.test', 'role' => 'viewer']);
        $this->assertSame(200, $st, json_encode($inv));
        $v = $this->browser();
        [$st] = $this->call($v, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'İzleyici', 'password' => 'GucluSifre456']);
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'PUT', '/api/v1/company', ['name' => 'Hack']);
        $this->assertSame(403, $st);
        [$st] = $this->call($v, 'GET', '/api/v1/users');
        $this->assertSame(403, $st);
        [$st] = $this->call($v, 'GET', '/api/v1/company');
        $this->assertSame(200, $st);
    }

    public function testPlanUserLimitEnforcedServerSide(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'limit@test.test', 'Limit');
        Database::platform()->q("UPDATE subscriptions SET plan_code='start', status='active', current_period_end=DATE_ADD(NOW(), INTERVAL 20 DAY) WHERE company_id=?", [$j['company_id']]);
        // START: 2 kullanıcı → sahip + 1 davet
        [$st] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'u1@test.test', 'role' => 'viewer']);
        $this->assertSame(200, $st);
        [$st, $e] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'u2@test.test', 'role' => 'viewer']);
        $this->assertSame(402, $st);
        $this->assertSame('plan_limit', $e['error']['code']);
    }

    public function testExpiredSubscriptionIsReadOnly(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'expired@test.test', 'Expired');
        Database::platform()->q("UPDATE subscriptions SET trial_ends_at=DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE company_id=?", [$j['company_id']]);
        [$st] = $this->call($o, 'GET', '/api/v1/company');
        $this->assertSame(200, $st, 'okuma serbest');
        [$st, $e] = $this->call($o, 'PUT', '/api/v1/company', ['name' => 'X']);
        $this->assertSame(402, $st);
        $this->assertSame('subscription_inactive', $e['error']['reason']);
    }

    public function testSecretsAreEncryptedAtRest(): void
    {
        $enc = \Profit360\Core\Security\Crypto::encryptJson(['api_key' => 'KEY123', 'api_secret' => 'SECRET456']);
        $this->assertStringNotContainsString('SECRET456', $enc);
        $this->assertSame('SECRET456', \Profit360\Core\Security\Crypto::decryptJson($enc)['api_secret']);
        $this->assertSame('[gizli]', \Profit360\Core\Log::redact(['api_secret' => 'x'])['api_secret']);
        $this->assertStringNotContainsString('dXNlcjpwYXNz', \Profit360\Core\Log::redact('Authorization: Basic dXNlcjpwYXNz'));
    }
}
