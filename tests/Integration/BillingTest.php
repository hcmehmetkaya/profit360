<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Modules\Billing\Providers\PaytrProvider;
use Profit360\Modules\Billing\SubscriptionService;

/** Abonelik ödemeleri: manuel havale onayı, PayTR imza / test modu / idempotentlik, kuponlar, paket değişikliği, iptal. */
final class BillingTest extends ApiTestCase
{
    use CommercialHelpers;

    protected function tearDown(): void { PaytrProvider::$http = null; Config::set('billing.paytr', []); }

    public function testManualPaymentActivatesOnlyAfterSuperAdminApproval(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'manual@bill.test', 'Havale Firma');
        $cid = $j['company_id'];
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'start', 'billing_period' => 'monthly', 'provider' => 'manual']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('pending', $r['status']);
        $this->assertMatchesRegularExpression('/^P360-[A-Z2-9]{6}$/', $r['reference']);
        // 399,00 + %20 KDV = 478,80
        $this->assertSame('399.00', $r['payment']['amount']);
        $this->assertSame('79.80', $r['payment']['vat']);
        $this->assertSame('478.80', $r['payment']['total']);
        $this->assertSame('trialing', $this->sub($cid)['status'], 'onaysız havale aboneliği aktive etmez');

        // müşteri kendi ödemesini onaylayamaz (admin uçları)
        [$st] = $this->call($o, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/approve');
        $this->assertSame(403, $st);

        $sa = $this->superadmin('sa-manual@bill.test');
        [$st, $a] = $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/approve', ['note' => 'Banka ekstresinde görüldü']);
        $this->assertSame(200, $st, json_encode($a, JSON_UNESCAPED_UNICODE));
        $this->assertSame('activated', $a['result']);
        $s = $this->sub($cid);
        $this->assertSame('active', $s['status']);
        $this->assertSame('start', $s['plan_code']);
        $p = Database::platform()->one("SELECT * FROM payments WHERE id=?", [$r['payment_id']]);
        $this->assertSame('paid', $p['status']);
        $this->assertNotNull($p['approved_by']);
        // deneme süresi yanmaz: dönem deneme bitiminden başlar
        $this->assertSame(substr((string)$s['current_period_start'], 0, 10), substr((string)Database::platform()->val("SELECT trial_ends_at FROM subscriptions WHERE company_id=?", [$cid]), 0, 10));
        $this->assertSame('superadmin', Database::platform()->val("SELECT actor_type FROM audit_log WHERE action='admin.payment_approved' AND target=?", ['payment:' . $r['payment_id']]));

        // ikinci onay reddedilir, dönem uzamaz
        $end = $s['current_period_end'];
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/approve');
        $this->assertSame(422, $st);
        $this->assertSame($end, $this->sub($cid)['current_period_end']);

        // overview: ödeme geçmişi + sağlayıcılar (paytr kimlik bilgisi yok → yalnız manual)
        [$st, $ov] = $this->call($o, 'GET', '/api/v1/billing/overview');
        $this->assertSame(200, $st);
        $this->assertSame(['manual'], $ov['providers']);
        $this->assertSame('paid', $ov['payments'][0]['status']);
        $this->assertSame('active', $ov['subscription']['status']);
    }

    public function testRejectedManualPaymentDoesNotActivate(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'reject@bill.test', 'Ret Firma');
        [, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'yearly', 'provider' => 'manual']);
        $this->assertSame('9588.00', $r['payment']['amount'], 'yıllık fiyat tanımsız → 12 × aylık');
        $sa = $this->superadmin('sa-reject@bill.test');
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/reject', ['reason' => 'Ödeme hesaba ulaşmadı']);
        $this->assertSame(200, $st);
        $this->assertSame('trialing', $this->sub($j['company_id'])['status']);
        [$st] = $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/approve');
        $this->assertSame(422, $st, 'reddedilen ödeme onaylanamaz');
    }

    public function testPaytrTestModeCallbackNeverActivates(): void
    {
        $this->paytrConfig(true);
        $o = $this->browser();
        $j = $this->register($o, 'paytr-test@bill.test', 'PayTR Test');
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'paytr']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($r['iframe_token']);
        $this->assertTrue($r['is_test']);
        $this->assertMatchesRegularExpression('/^P360\d+X[0-9A-F]{10}$/', $r['reference']);
        [$st, $body] = $this->paytrCallback(['merchant_oid' => $r['reference'], 'status' => 'success', 'total_amount' => '95880', 'payment_amount' => '95880', 'test_mode' => '1']);
        $this->assertSame(200, $st);
        $this->assertSame('OK', $body);
        $p = Database::platform()->one("SELECT * FROM payments WHERE id=?", [$r['payment_id']]);
        $this->assertSame(1, (int)$p['is_test']);
        $this->assertSame('trialing', $this->sub($j['company_id'])['status'], 'test ödemesi aboneliği ASLA aktive etmez');

        // canlı modda açılmış ödeme + bildirimde test_mode=1 → yine aktive edilmez
        $this->paytrConfig(false);
        [, $r2] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'paytr']);
        $this->assertFalse($r2['is_test']);
        [$st, $body] = $this->paytrCallback(['merchant_oid' => $r2['reference'], 'status' => 'success', 'total_amount' => '95880', 'test_mode' => '1']);
        $this->assertSame('OK', $body);
        $this->assertSame(1, (int)Database::platform()->val("SELECT is_test FROM payments WHERE id=?", [$r2['payment_id']]));
        $this->assertSame('trialing', $this->sub($j['company_id'])['status']);
        // SubscriptionService de test ödemesini reddeder (ikinci savunma hattı)
        $this->expectException(\DomainException::class);
        SubscriptionService::activateFromPayment(Database::platform()->one("SELECT * FROM payments WHERE id=?", [$r2['payment_id']]));
    }

    public function testPaytrBadHashRejectedAndNothingChanges(): void
    {
        $this->paytrConfig(false);
        $o = $this->browser();
        $j = $this->register($o, 'paytr-bad@bill.test', 'PayTR Bad');
        [, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'start', 'billing_period' => 'monthly', 'provider' => 'paytr']);
        [$st, $body] = $this->paytrCallback(['merchant_oid' => $r['reference'], 'status' => 'success', 'total_amount' => '47880'], base64_encode(str_repeat('x', 32)));
        $this->assertSame(400, $st);
        $this->assertStringNotContainsString('"OK"', $body);
        // tutarı değiştirilmiş (imza tutmayan) bildirim
        $good = PaytrProvider::callbackHash($r['reference'], 'success', '47880', 'TESTSALT987654321', 'TESTKEY0123456789');
        [$st] = $this->paytrCallback(['merchant_oid' => $r['reference'], 'status' => 'success', 'total_amount' => '100'], $good);
        $this->assertSame(400, $st);
        $this->assertSame('pending', Database::platform()->val("SELECT status FROM payments WHERE id=?", [$r['payment_id']]));
        $this->assertSame('trialing', $this->sub($j['company_id'])['status']);
        // kimlik bilgisi yoksa sağlayıcı kapalı: bildirim de reddedilir
        Config::set('billing.paytr', []);
        [$st] = $this->paytrCallback(['merchant_oid' => $r['reference'], 'status' => 'success', 'total_amount' => '47880'], $good);
        $this->assertSame(400, $st);
    }

    public function testPaytrDuplicateCallbackIsIdempotent(): void
    {
        $this->paytrConfig(false);
        $o = $this->browser();
        $j = $this->register($o, 'paytr-dup@bill.test', 'PayTR Dup');
        $cid = $j['company_id'];
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'start', 'billing_period' => 'monthly', 'provider' => 'paytr']);
        $this->assertSame(200, $st);
        $f = ['merchant_oid' => $r['reference'], 'status' => 'success', 'total_amount' => '47880', 'payment_amount' => '47880', 'test_mode' => '0'];
        [$st, $body] = $this->paytrCallback($f);
        $this->assertSame([200, 'OK'], [$st, $body]);
        $s1 = $this->sub($cid);
        $this->assertSame('active', $s1['status']);
        $this->assertSame('start', $s1['plan_code']);
        [$st, $body] = $this->paytrCallback($f);
        $this->assertSame([200, 'OK'], [$st, $body], 'tekrar eden bildirim yine OK');
        $this->assertSame($s1['current_period_end'], $this->sub($cid)['current_period_end'], 'ikinci bildirim dönemi uzatmaz');
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM subscription_events WHERE company_id=? AND type IN ('activated','renewed','upgraded')", [$cid]));
        // sonradan gelen "failed" bildirimi ödenmiş ödemeyi bozmaz
        [, $body] = $this->paytrCallback(['merchant_oid' => $r['reference'], 'status' => 'failed', 'total_amount' => '47880']);
        $this->assertSame('OK', $body);
        $this->assertSame('paid', Database::platform()->val("SELECT status FROM payments WHERE id=?", [$r['payment_id']]));
        // bilinmeyen sipariş: OK (PayTR tekrar denemesin), hiçbir şey değişmez
        [$st, $body] = $this->paytrCallback(['merchant_oid' => 'P360999X0000000000', 'status' => 'success', 'total_amount' => '1']);
        $this->assertSame([200, 'OK'], [$st, $body]);
        // eksik tutar: aktive etmez
        [, $r2] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'business', 'billing_period' => 'monthly', 'provider' => 'paytr']);
        $this->paytrCallback(['merchant_oid' => $r2['reference'], 'status' => 'success', 'total_amount' => '100']);
        $this->assertSame('failed', Database::platform()->val("SELECT status FROM payments WHERE id=?", [$r2['payment_id']]));
        $this->assertSame('start', $this->sub($cid)['plan_code']);
    }

    public function testCouponRulesAndAtomicLimit(): void
    {
        $sa = $this->superadmin('sa-coupon@bill.test');
        [$st, $c] = $this->call($sa, 'POST', '/api/v1/admin/coupons', ['code' => 'yari50', 'kind' => 'percent', 'value' => '50', 'plan_codes' => ['pro'], 'max_redemptions' => 1]);
        $this->assertSame(200, $st, json_encode($c, JSON_UNESCAPED_UNICODE));
        $this->assertSame('YARI50', $c['coupon']['code']);
        $this->call($sa, 'POST', '/api/v1/admin/coupons', ['code' => 'GECMIS', 'kind' => 'amount', 'value' => '10', 'valid_until' => '2020-01-01']);
        $this->call($sa, 'POST', '/api/v1/admin/coupons', ['code' => 'BUYUK', 'kind' => 'amount', 'value' => '5000']);

        $a = $this->browser(); $this->register($a, 'coupon-a@bill.test', 'Kupon A');
        $b = $this->browser(); $this->register($b, 'coupon-b@bill.test', 'Kupon B');

        [$st, $e] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'YARI50', 'plan_code' => 'start']);
        $this->assertSame(422, $st, 'paket kısıtı');
        $this->assertArrayHasKey('coupon_code', $e['error']['fields']);
        [$st] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'GECMIS', 'plan_code' => 'start']);
        $this->assertSame(422, $st, 'süresi geçmiş');
        [$st] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'YOKBOYLE', 'plan_code' => 'start']);
        $this->assertSame(422, $st);
        [$st, $q] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'BUYUK', 'plan_code' => 'start']);
        $this->assertSame(['399.00', '0.00', '0.00'], [$q['discount'], $q['vat'], $q['total']], 'sabit indirim tutarı aşamaz');

        [$st, $q] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'yari50', 'plan_code' => 'pro']);
        $this->assertSame(200, $st);
        $this->assertSame(['799.00', '399.50', '79.90', '479.40'], [$q['amount'], $q['discount'], $q['vat'], $q['total']]);

        [$st, $pa] = $this->call($a, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'manual', 'coupon_code' => 'YARI50']);
        $this->assertSame(200, $st);
        $this->assertSame(1, (int)Database::platform()->val("SELECT redeemed FROM coupons WHERE code='YARI50'"));
        // limit doldu: B kullanamaz
        [$st, $e] = $this->call($b, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'manual', 'coupon_code' => 'YARI50']);
        $this->assertSame(422, $st);
        $this->assertSame(0, (int)Database::platform()->val("SELECT COUNT(*) FROM payments p JOIN memberships m ON m.company_id=p.company_id JOIN users u ON u.id=m.user_id WHERE u.email='coupon-b@bill.test'"));
        // A aynı kuponu ikinci kez kullanamaz
        [$st] = $this->call($a, 'POST', '/api/v1/billing/coupon/validate', ['code' => 'YARI50', 'plan_code' => 'pro']);
        $this->assertSame(422, $st);
        // A'nın ödemesi reddedilirse rezervasyon geri alınır → B kullanabilir
        $this->call($sa, 'POST', '/api/v1/admin/payments/' . $pa['payment_id'] . '/reject', ['reason' => 'Test reddi']);
        $this->assertSame(0, (int)Database::platform()->val("SELECT redeemed FROM coupons WHERE code='YARI50'"));
        [$st, $pb] = $this->call($b, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'manual', 'coupon_code' => 'YARI50']);
        $this->assertSame(200, $st, json_encode($pb, JSON_UNESCAPED_UNICODE));
        $this->assertSame('479.40', $pb['payment']['total']);
        // onaylanınca kalıcı kullanım
        $this->call($sa, 'POST', '/api/v1/admin/payments/' . $pb['payment_id'] . '/approve');
        $this->assertSame('redeemed', Database::platform()->val("SELECT status FROM coupon_redemptions WHERE payment_id=?", [$pb['payment_id']]));
        $this->assertSame(1, (int)Database::platform()->val("SELECT redeemed FROM coupons WHERE code='YARI50'"));
    }

    public function testDowngradeScheduledAndAppliedAtPeriodEnd(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'downgrade@bill.test', 'Düşürme');
        $cid = $j['company_id'];
        $this->setSub($cid, ['plan_code' => 'business', 'status' => 'active', 'current_period_start' => date('Y-m-d H:i:s', strtotime('-10 days')), 'current_period_end' => date('Y-m-d H:i:s', strtotime('+20 days'))]);
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/change-plan', ['plan_code' => 'start']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('downgrade_scheduled', $r['action']);
        $this->assertSame('start', $r['subscription']['pending_plan']);
        $this->assertSame('business', $this->sub($cid)['plan_code'], 'dönem bitene kadar mevcut paket');
        $this->assertSame(0, (int)Database::platform()->val("SELECT COUNT(*) FROM payments WHERE company_id=?", [$cid]), 'düşürme ödeme gerektirmez');

        SubscriptionService::housekeeping();
        $this->assertSame('business', $this->sub($cid)['plan_code'], 'dönem sonu gelmeden uygulanmaz');

        $this->setSub($cid, ['current_period_end' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        $res = SubscriptionService::housekeeping();
        $this->assertSame(1, $res['downgraded']);
        $s = $this->sub($cid);
        $this->assertSame('start', $s['plan_code']);
        $this->assertNull($s['pending_plan_code']);
        $this->assertSame('past_due', $s['status'], 'yeni dönem için ödeme bekleniyor');
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM subscription_events WHERE company_id=? AND type='downgraded'", [$cid]));
    }

    public function testUpgradeCreatesPaymentStartingNow(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'upgrade@bill.test', 'Yükseltme');
        $cid = $j['company_id'];
        $this->setSub($cid, ['plan_code' => 'start', 'status' => 'active', 'current_period_start' => date('Y-m-d H:i:s', strtotime('-5 days')), 'current_period_end' => date('Y-m-d H:i:s', strtotime('+25 days')), 'pending_plan_code' => null]);
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/change-plan', ['plan_code' => 'pro', 'provider' => 'manual']);
        $this->assertSame(200, $st, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('upgrade', $r['action']);
        $this->assertSame('upgrade', $r['purpose']);
        $this->assertSame('start', $this->sub($cid)['plan_code'], 'ödeme onaylanana kadar paket değişmez');
        $sa = $this->superadmin('sa-upgrade@bill.test');
        $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r['payment_id'] . '/approve');
        $s = $this->sub($cid);
        $this->assertSame('pro', $s['plan_code']);
        $this->assertEqualsWithDelta(time(), strtotime((string)$s['current_period_start']), 120, 'yükseltme şimdi başlar');
        // aynı paket için checkout → yenileme (dönem sonuna eklenir)
        [, $r2] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'manual']);
        $this->assertSame('renewal', $r2['purpose']);
        $this->call($sa, 'POST', '/api/v1/admin/payments/' . $r2['payment_id'] . '/approve');
        $this->assertSame($s['current_period_end'], $this->sub($cid)['current_period_start'], 'yenileme mevcut dönemin bitiminden başlar');
        // alt paket checkout ile alınamaz (change-plan kullanılmalı)
        [$st, $e] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'start', 'billing_period' => 'monthly', 'provider' => 'manual']);
        $this->assertSame(422, $st);
        $this->assertSame('downgrade_requires_change_plan', $e['error']['code']);
    }

    public function testCancelAndResumeAndEnterprise(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'cancel@bill.test', 'İptal');
        $cid = $j['company_id'];
        $this->setSub($cid, ['plan_code' => 'pro', 'status' => 'active', 'current_period_start' => date('Y-m-d H:i:s'), 'current_period_end' => date('Y-m-d H:i:s', strtotime('+10 days'))]);
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/cancel', ['reason' => 'Deniyorum']);
        $this->assertSame(200, $st);
        $this->assertSame('cancelled_active', $r['subscription']['status']);
        $this->assertTrue($r['subscription']['cancel_at_period_end']);
        $this->assertTrue($r['subscription']['can_write'], 'dönem sonuna kadar kullanım devam eder');
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/resume');
        $this->assertSame(200, $st);
        $this->assertSame('active', $r['subscription']['status']);
        $this->assertFalse($r['subscription']['cancel_at_period_end']);

        [$st, $e] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'enterprise', 'billing_period' => 'monthly', 'provider' => 'manual']);
        $this->assertSame(422, $st);
        $this->assertSame('custom_quote', $e['error']['code']);
        [$st] = $this->call($o, 'POST', '/api/v1/billing/enterprise-request', ['message' => '20 mağaza ve 3 firma için teklif istiyoruz.', 'phone' => '0555 000 00 00']);
        $this->assertSame(200, $st);
        $this->assertSame(1, (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests WHERE kind='enterprise' AND email='cancel@bill.test'"));
        // iyzico doğrulanmadı: sunulmaz
        [$st, $e] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'pro', 'billing_period' => 'monthly', 'provider' => 'iyzico']);
        $this->assertSame(422, $st);
        $this->assertSame('provider_unavailable', $e['error']['code']);
    }

    public function testBillingWorksWhenExpiredAndRequiresPermission(): void
    {
        $o = $this->browser();
        $j = $this->register($o, 'expired-bill@bill.test', 'Süresi Dolmuş');
        $this->setSub($j['company_id'], ['trial_ends_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]);
        [$st, $r] = $this->call($o, 'POST', '/api/v1/billing/checkout', ['plan_code' => 'start', 'billing_period' => 'monthly', 'provider' => 'manual']);
        $this->assertSame(200, $st, 'süresi dolmuş abonelikte ödeme yapılabilmeli');
        $this->assertSame('subscribe', $r['purpose']);
        // izleyici rolü ödeme yapamaz
        $this->setSub($j['company_id'], ['trial_ends_at' => date('Y-m-d H:i:s', strtotime('+2 days'))]);
        [, $inv] = $this->call($o, 'POST', '/api/v1/invitations', ['email' => 'viewer-bill@bill.test', 'role' => 'viewer']);
        $v = $this->browser();
        $this->call($v, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'İzleyici', 'password' => 'GucluSifre456']);
        [$st] = $this->call($v, 'GET', '/api/v1/billing/overview');
        $this->assertSame(403, $st);
    }
}
