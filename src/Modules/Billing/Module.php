<?php
declare(strict_types=1);

namespace Profit360\Modules\Billing;

use Profit360\Core\App;
use Profit360\Core\Audit;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Core\Http\Router;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Module as BaseModule;
use Profit360\Core\Money;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Providers\PaytrProvider;

final class Module extends BaseModule
{
    public function routes(Router $r): void
    {
        $r->get('/api/v1/billing/plans', fn() => ['plans' => self::publicPlans()], ['auth' => 'none']);
        $r->get('/api/v1/billing/subscription', fn() => Entitlements::summary(Tenant::require()), ['perm' => 'dashboard.view']);

        // Abonelik yönetimi: süresi dolmuş (salt okunur) abonelikte de çalışmalı → write_requires_active=false
        $b = ['perm' => 'billing.manage', 'write_requires_active' => false];
        $r->get('/api/v1/billing/overview', fn() => BillingService::overview(Tenant::require()), $b);
        $r->get('/api/v1/billing/payments', fn() => ['data' => BillingService::payments((int)Tenant::id(), 200)], $b);
        $r->get('/api/v1/billing/events', fn() => ['data' => BillingService::events((int)Tenant::id(), 200)], $b);

        $r->post('/api/v1/billing/checkout', fn(Request $q) => BillingService::checkout(Tenant::require(), $q->user, $q->json(), $q->ip), $b + ['rate' => ['checkout', 20, 3600]]);

        $r->post('/api/v1/billing/coupon/validate', function (Request $q) {
            $quote = BillingService::quote((string)$q->input('plan_code', ''), (string)$q->input('billing_period', 'monthly'), (string)$q->input('code', ''), Tenant::id());
            return ['valid' => true] + BillingService::presentQuote($quote);
        }, $b + ['rate' => ['coupon', 30, 600]]);

        $r->post('/api/v1/billing/quote', function (Request $q) {
            $c = $q->input('coupon_code');
            return BillingService::presentQuote(BillingService::quote((string)$q->input('plan_code', ''), (string)$q->input('billing_period', 'monthly'), $c === null ? null : (string)$c, Tenant::id()));
        }, $b);

        $r->post('/api/v1/billing/change-plan', fn(Request $q) => BillingService::changePlan(Tenant::require(), $q->user, $q->json(), $q->ip), $b + ['rate' => ['checkout', 20, 3600]]);

        $r->post('/api/v1/billing/cancel', function (Request $q) {
            try { SubscriptionService::cancelAtPeriodEnd((int)Tenant::id(), (int)$q->user['id'], (string)$q->input('reason', '')); }
            catch (\DomainException $e) { throw HttpError::validation(['subscription' => $e->getMessage()], $e->getMessage()); }
            return ['ok' => true, 'subscription' => Entitlements::summary(Tenant::require())];
        }, $b);

        $r->post('/api/v1/billing/resume', function (Request $q) {
            try { SubscriptionService::resume((int)Tenant::id(), (int)$q->user['id']); }
            catch (\DomainException $e) { throw HttpError::validation(['subscription' => $e->getMessage()], $e->getMessage()); }
            return ['ok' => true, 'subscription' => Entitlements::summary(Tenant::require())];
        }, $b);

        $r->post('/api/v1/billing/enterprise-request', fn(Request $q) => BillingService::enterpriseRequest(Tenant::require(), $q->user, $q->json(), $q->ip), $b + ['rate' => ['enterprise', 5, 3600]]);

        // PayTR bildirimi: sunucudan sunucuya; oturum/CSRF yok, imza doğrulanır. Yanıt PayTR protokolü gereği düz metin "OK".
        $r->post('/api/v1/billing/paytr/callback', function (Request $q) {
            Audit::context(null, 'system', $q->ip, 'paytr');
            return new Response(200, PaytrProvider::handleCallback(self::formBody($q)), ['Content-Type' => 'text/plain; charset=utf-8']);
        }, ['auth' => 'webhook', 'csrf' => false, 'rate' => ['paytr_cb', 600, 60]]);
    }

    /** PayTR application/x-www-form-urlencoded gönderir; JSON da kabul edilir. */
    private static function formBody(Request $q): array
    {
        if ($q->post) return $q->post;
        if ($q->rawBody === '') return [];
        if (str_contains((string)$q->header('content-type'), 'json')) return $q->json();
        parse_str($q->rawBody, $out);
        return $out;
    }

    public function boot(): void
    {
        App::$featureCheck = fn(array $company, string $f) => Entitlements::hasFeature($company, $f);
        App::$writeCheck = fn(array $company) => Entitlements::canWrite($company);
        Queue::handle('billing.housekeeping', fn() => SubscriptionService::housekeeping());
    }

    public static function publicPlans(): array
    {
        return array_map(fn($p) => [
            'code' => $p['code'], 'name' => $p['name'], 'description' => $p['description'],
            'price_monthly' => Money::toDecimal($p['price_monthly'] === null ? null : (int)$p['price_monthly']),
            'price_yearly' => Money::toDecimal($p['price_yearly'] === null ? null : (int)$p['price_yearly']),
            'currency' => $p['currency'], 'limits' => json_decode($p['limits'], true), 'features' => json_decode($p['features'], true),
            'highlights' => json_decode((string)$p['highlights'], true) ?: [], 'is_custom_quote' => (bool)$p['is_custom_quote'],
        ], Database::platform()->all("SELECT * FROM plans WHERE active=1 AND is_public=1 ORDER BY sort"));
    }
}
