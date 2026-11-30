<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use Profit360\Core\App;
use Profit360\Core\Auth\Session;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\Request;
use Profit360\Core\Http\Response;
use Profit360\Modules\Marketing\Pages;
use Profit360\Modules\Marketing\View;

/** Satış sitesi: rotalar, SEO, canlı fiyatlar, iletişim formu güvenliği, yasal taslak uyarıları, iddia koruması. */
final class MarketingTest extends ApiTestCase
{
    private const SLOGAN = 'Ne Kadar Sattığını Değil, Ne Kadar Kazandığını Bil.';
    private const SUB = 'Tüm pazaryerlerinizi tek panelden yönetin. Gerçek maliyetlerinizi, giderlerinizi ve kârlılığınızı analiz ederek işletmenizin geleceğine doğru kararlarla yön verin.';

    private function req(array &$session, string $method, string $path, array $post = [], string $ip = '10.0.0.1', array $query = []): Response
    {
        Session::swap($session);
        $res = App::get()->handle(new Request($method, $path, $query, $post, [], '', [], $ip));
        $session = Session::swap(null) ?? [];
        return $res;
    }

    private function get(string $path): Response { $s = []; return $this->req($s, 'GET', $path); }

    private function validPost(string $csrf, array $over = []): array
    {
        return $over + ['_csrf' => $csrf, 'name' => 'Ayşe Deneme', 'email' => 'ayse@ornek-firma.test', 'phone' => '+90 555 000 00 00',
            'company' => 'Örnek Ticaret', 'kind' => 'enterprise', 'message' => 'Kurumsal paket için teklif almak istiyoruz.', 'kvkk' => '1', 'website' => ''];
    }

    public function testEveryPageRendersWithUniqueTitleCanonicalAndCsp(): void
    {
        $titles = [];
        foreach (Pages::ALL as $path => $page) {
            $r = $this->get($path);
            $this->assertSame(200, $r->status, $path);
            $this->assertStringContainsString('<title>' . View::e($page['title']) . '</title>', $r->body, $path);
            $this->assertStringContainsString('<meta name="description" content="' . View::e($page['description']) . '">', $r->body, $path);
            $this->assertStringContainsString('<link rel="canonical" href="' . View::e(View::url($path)) . '">', $r->body, $path);
            $this->assertStringContainsString('property="og:title"', $r->body);
            $this->assertStringContainsString("script-src 'self'", $r->headers['Content-Security-Policy']);
            $this->assertStringNotContainsString("unsafe-inline", $r->headers['Content-Security-Policy']);
            // Satır içi çalıştırılabilir betik ve stil yok (yalnız JSON-LD veri bloğu)
            $this->assertSame(0, preg_match('/<script(?![^>]*type="application\/ld\+json")/i', $r->body), "$path satır içi betik içeriyor");
            $this->assertSame(0, preg_match('/\sstyle="/i', $r->body), "$path style özniteliği içeriyor");
            $titles[] = $page['title'];
        }
        $this->assertSame(count($titles), count(array_unique($titles)));
    }

    public function testHomeHasExactSlogansAndJsonLd(): void
    {
        $r = $this->get('/');
        $this->assertStringContainsString(self::SLOGAN, $r->body);
        $this->assertStringContainsString(self::SUB, $r->body);
        $this->assertStringContainsString('Temsili görseldir', $r->body);
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $r->body, $m);
        $types = array_map(fn($j) => json_decode($j, true)['@type'] ?? null, $m[1]);
        $this->assertContains('Organization', $types);
        $this->assertContains('SoftwareApplication', $types);
        $app = json_decode($m[1][array_search('SoftwareApplication', $types)], true);
        $this->assertSame('TRY', $app['offers'][0]['priceCurrency']);
        $this->assertSame('399.00', $app['offers'][0]['price']);
    }

    public function testPricingIsRenderedLiveFromPlansTable(): void
    {
        $r = $this->get('/fiyatlandirma');
        foreach (['START', 'PRO', 'BUSINESS', 'ENTERPRISE'] as $n) $this->assertStringContainsString('>' . $n . '</h3>', $r->body);
        $this->assertStringContainsString('399', $r->body);
        $this->assertStringContainsString('1.499', $r->body);
        $this->assertStringContainsString('14 gün ücretsiz deneme', $r->body);
        $this->assertStringContainsString('Fiyatlara KDV dahil değildir', $r->body);
        $this->assertStringContainsString('/iletisim?konu=enterprise', $r->body);

        // DB'deki değişiklik sayfaya yansır (sabit yazılmamış)
        $db = Database::platform();
        $db->q("UPDATE plans SET name='PRO PLUS', price_monthly=88800 WHERE code='pro'");
        try {
            $r = $this->get('/fiyatlandirma');
            $this->assertStringContainsString('PRO PLUS', $r->body);
            $this->assertStringContainsString('888', $r->body);
        } finally {
            $db->q("UPDATE plans SET name='PRO', price_monthly=79900 WHERE code='pro'");
        }
    }

    public function testIntegrationsAreHonestAndDataDriven(): void
    {
        $r = $this->get('/entegrasyonlar');
        $this->assertMatchesRegularExpression('#data-integration="trendyol" data-status="beta">.*?Beta — bağlantı altyapısı hazır, canlı mağaza doğrulaması sürüyor#s', $r->body);
        $this->assertMatchesRegularExpression('#data-integration="hepsiburada" data-status="beta"#', $r->body);
        $this->assertMatchesRegularExpression('#data-integration="excel_csv" data-status="available"#', $r->body);
        foreach (['amazon_tr', 'amazon_global', 'n11', 'pazarama', 'ciceksepeti', 'ikas', 'ideasoft', 'ticimax', 'woocommerce', 'shopify'] as $k)
            $this->assertMatchesRegularExpression('#data-integration="' . $k . '" data-status="soon">.*?Yakında#s', $r->body, $k);
        $this->assertDoesNotMatchRegularExpression('#<img#i', $r->body, 'Üçüncü taraf logo görseli kullanılmamalı');
    }

    public function testRedirectsSeoFilesAnd404(): void
    {
        $this->assertSame('/app/login', $this->get('/giris')->headers['Location']);
        $this->assertSame(302, $this->get('/giris')->status);
        $this->assertSame('/app/register', $this->get('/ucretsiz-dene')->headers['Location']);

        $sm = $this->get('/sitemap.xml');
        $this->assertSame(200, $sm->status);
        $this->assertStringStartsWith('application/xml', $sm->headers['Content-Type']);
        $this->assertNotFalse(simplexml_load_string($sm->body), 'Geçerli XML');
        preg_match_all('#<loc>(.*?)</loc>#', $sm->body, $m);
        $locs = array_map('html_entity_decode', $m[1]);
        foreach (array_keys(Pages::ALL) as $p) $this->assertContains(View::url($p), $locs, $p);

        $rb = $this->get('/robots.txt');
        $this->assertStringContainsString('Sitemap: ' . View::url('/sitemap.xml'), $rb->body);

        $nf = $this->get('/boyle-bir-sayfa-yok');
        $this->assertSame(404, $nf->status);
        $this->assertStringContainsString('Aradığınız sayfa bulunamadı', $nf->body);
        $this->assertStringContainsString('noindex', $nf->body);
        // API 404'leri JSON kalır, API rotaları gölgelenmez
        $api = $this->get('/api/v1/yok');
        $this->assertSame(404, $api->status);
        $this->assertStringContainsString('"not_found"', $api->body);
        $this->assertSame(200, $this->get('/api/v1/health')->status);
        $this->assertSame(200, $this->get('/api/v1/billing/plans')->status);
    }

    public function testLegalPagesShowDraftBanner(): void
    {
        foreach (Pages::ALL as $path => $p) {
            if (empty($p['legal'])) continue;
            $r = $this->get($path);
            $this->assertStringContainsString('TASLAK — Yayından önce hukuki inceleme gerektirir', $r->body, $path);
            $this->assertStringContainsString('[ŞİRKET UNVANI]', $r->body, $path);
        }
        $k = $this->get('/kvkk-aydinlatma-metni')->body;
        foreach (['Veri sorumlusu', 'hukuki sebep', 'Aktarım', 'Saklama', '11. madde'] as $needle) $this->assertStringContainsStringIgnoringCase($needle, $k);
    }

    public function testNoFakeSocialProofOrUnverifiedClaims(): void
    {
        $banned = ['/müşterimiz/iu', '/müşterilerimiz/iu', '/mutlu müşteri/iu', '/binlerce (satıcı|firma|işletme|kullanıcı)/iu', '/\d[\d.]*\+?\s*(satıcı|firma|işletme|kullanıcı)\s+(bize güveniyor|tarafından kullanılıyor)/iu',
            '/%\s*\d+\s*(daha fazla|daha çok)\s*kâr/iu', '/\d+\s*%\s*(daha fazla|daha çok)\s*kâr/iu', '/kârınızı\s*(%\s*\d+|\d+\s*(kat|%))/iu', '/referanslarımız/iu', '/yorumlar(ı)?\s*(ne diyor|neler söylüyor)/iu', '/testimonial/iu'];
        foreach (array_keys(Pages::ALL) as $path) {
            $body = $this->get($path)->body;
            foreach ($banned as $re) $this->assertSame(0, preg_match($re, $body), "$path yasaklı ifade içeriyor: $re");
        }
    }

    public function testContactFormShowsCsrfAndHoneypot(): void
    {
        $s = [];
        $r = $this->req($s, 'GET', '/iletisim', [], '10.0.0.1', ['konu' => 'enterprise']);
        $this->assertSame(200, $r->status);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertStringContainsString('name="_csrf" value="' . $s['csrf'] . '"', $r->body);
        $this->assertStringContainsString('name="website"', $r->body);
        $this->assertStringContainsString('<option value="enterprise" selected>', $r->body);
    }

    public function testContactPostWithoutCsrfIsRejected(): void
    {
        $s = [];
        $this->req($s, 'GET', '/iletisim');
        $before = (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests");
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost('', ['_csrf' => '']), '10.1.0.1');
        $this->assertSame(419, $r->status);
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost('yanlis-anahtar'), '10.1.0.1');
        $this->assertSame(419, $r->status);
        $this->assertStringContainsString('güvenlik anahtarı geçersiz', $r->body);
        $this->assertSame($before, (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests"));
    }

    public function testHoneypotSubmissionIsNotStored(): void
    {
        $s = [];
        $this->req($s, 'GET', '/iletisim');
        $before = (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests");
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf'], ['website' => 'http://spam.test']), '10.2.0.1');
        $this->assertSame(303, $r->status);
        $this->assertSame($before, (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests"));
    }

    public function testValidationErrorsAreInlineAndInputKept(): void
    {
        $s = [];
        $this->req($s, 'GET', '/iletisim');
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf'], ['email' => 'gecersiz', 'message' => 'kısa', 'kvkk' => '', 'name' => 'Ali <b>Veli</b>']), '10.3.0.1');
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Geçerli bir e-posta adresi yazın', $r->body);
        $this->assertStringContainsString('en az 10 karakter', $r->body);
        $this->assertStringContainsString('aydınlatma metnini okuduğunuzu onaylayın', $r->body);
        $this->assertStringContainsString('aria-invalid="true" aria-describedby="err-email"', $r->body);
        $this->assertStringContainsString('value="Ali &lt;b&gt;Veli&lt;/b&gt;"', $r->body, 'Girdi korunmalı ve kaçışlanmalı');
    }

    public function testValidContactIsStoredAndRateLimited(): void
    {
        $s = [];
        $this->req($s, 'GET', '/iletisim');
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf']), '10.4.0.1');
        $this->assertSame(303, $r->status);
        $this->assertStringStartsWith('/iletisim?gonderildi=1', $r->headers['Location']);
        $row = Database::platform()->one("SELECT * FROM contact_requests ORDER BY id DESC LIMIT 1");
        $this->assertSame('ayse@ornek-firma.test', $row['email']);
        $this->assertSame('enterprise', $row['kind']);
        $this->assertSame('Örnek Ticaret', $row['company']);
        $this->assertSame('10.4.0.1', $row['ip']);

        $ok = $this->req($s, 'GET', '/iletisim');
        $this->assertStringContainsString('Mesajınız alındı', $ok->body);
        $again = $this->req($s, 'GET', '/iletisim');
        $this->assertStringNotContainsString('Mesajınız alındı', $again->body, 'Başarı mesajı tek seferlik');

        // 5/saat/IP: 4 gönderim daha kabul, 6. reddedilir
        for ($i = 0; $i < 4; $i++) $this->assertSame(303, $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf']), '10.4.0.1')->status);
        $r = $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf']), '10.4.0.1');
        $this->assertSame(429, $r->status);
        $this->assertStringContainsString('çok fazla mesaj', $r->body);
        $this->assertSame(5, (int)Database::platform()->val("SELECT COUNT(*) FROM contact_requests WHERE ip='10.4.0.1'"));
        // Başka IP etkilenmez
        $this->assertSame(303, $this->req($s, 'POST', '/iletisim', $this->validPost($s['csrf']), '10.4.0.2')->status);
    }
}
