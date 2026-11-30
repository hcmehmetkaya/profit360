<?php
/** @var string $path @var array $page @var string $content */
use Profit360\Modules\Marketing\Pages;
use Profit360\Modules\Marketing\SiteController;
use Profit360\Modules\Marketing\View;

$e = [View::class, 'e'];
$canonical = View::url($path);
$base = View::baseUrl();
$org = [
    '@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'KOBIFIX PROFIT360',
    'url' => $base . '/', 'logo' => $base . '/assets/img/logo.svg',
];
if ($mail = SiteController::supportEmail()) $org['email'] = $mail;
$ld = [$org];
if (!empty($plans)) {
    $offers = [];
    foreach ($plans as $p) {
        if ($p['is_custom_quote'] || $p['price_monthly'] === null) continue;
        $offers[] = [
            '@type' => 'Offer', 'name' => $p['name'], 'price' => $p['price_monthly'], 'priceCurrency' => $p['currency'] ?: 'TRY',
            'url' => $base . '/fiyatlandirma',
            'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'price' => $p['price_monthly'], 'priceCurrency' => $p['currency'] ?: 'TRY',
                'valueAddedTaxIncluded' => false, 'unitCode' => 'MON', 'referenceQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'MON']],
        ];
    }
    $ld[] = [
        '@context' => 'https://schema.org', '@type' => 'SoftwareApplication', 'name' => 'KOBIFIX PROFIT360',
        'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web', 'inLanguage' => 'tr',
        'description' => 'E-ticaret ve pazaryeri satıcıları için sipariş bazlı gerçek kârlılık analizi.',
        'url' => $base . '/', 'offers' => $offers,
    ];
}
if (!empty($faq)) {
    $ld[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => [
        '@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => trim(preg_replace('/\s+/', ' ', strip_tags($f['a'])))],
    ], $faq)];
}
$isActive = fn(string $p) => $path === $p ? ' aria-current="page"' : '';
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($page['title']) ?></title>
<meta name="description" content="<?= $e($page['description']) ?>">
<?php if (!empty($page['noindex'])): ?><meta name="robots" content="noindex">
<?php else: ?><link rel="canonical" href="<?= $e($canonical) ?>">
<?php endif; ?>
<meta name="theme-color" content="#0b1b33">
<meta property="og:type" content="website">
<meta property="og:locale" content="tr_TR">
<meta property="og:site_name" content="KOBIFIX PROFIT360">
<meta property="og:title" content="<?= $e($page['title']) ?>">
<meta property="og:description" content="<?= $e($page['description']) ?>">
<meta property="og:url" content="<?= $e($canonical) ?>">
<meta property="og:image" content="<?= $e($base . '/assets/img/og-image.svg') ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= $e(View::asset('site.css')) ?>">
<?php foreach ($ld as $block): ?>
<script type="application/ld+json"><?= View::json($block) ?></script>
<?php endforeach; ?>
</head>
<body>
<a class="skip-link" href="#icerik">İçeriğe geç</a>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="/" aria-label="KOBIFIX PROFIT360 ana sayfa">
      <?= View::partial('partials/logo-mark') ?>
      <span class="brand-text"><span class="brand-kobi">KOBIFIX</span> <span class="brand-name">PROFIT360</span></span>
    </a>
    <nav class="nav-desktop" aria-label="Ana menü">
      <ul>
        <?php foreach (Pages::NAV as $href => $label): ?>
        <li><a href="<?= $e($href) ?>"<?= $isActive($href) ?>><?= $e($label) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <div class="header-actions">
      <a class="link-login" href="/giris">Giriş yap</a>
      <a class="btn btn-primary btn-sm" href="/ucretsiz-dene">Ücretsiz Dene</a>
    </div>
    <details class="nav-mobile">
      <summary aria-label="Menüyü aç/kapat"><span class="burger" aria-hidden="true"></span><span class="sr-only">Menü</span></summary>
      <nav aria-label="Mobil menü">
        <ul>
          <?php foreach (Pages::NAV as $href => $label): ?>
          <li><a href="<?= $e($href) ?>"<?= $isActive($href) ?>><?= $e($label) ?></a></li>
          <?php endforeach; ?>
          <li><a href="/giris">Giriş yap</a></li>
        </ul>
        <a class="btn btn-primary btn-block" href="/ucretsiz-dene">Ücretsiz Dene</a>
      </nav>
    </details>
  </div>
</header>
<main id="icerik">
<?= $content ?>
</main>
<footer class="site-footer">
  <div class="container footer-grid">
    <div class="footer-brand">
      <a class="brand brand-invert" href="/">
        <?= View::partial('partials/logo-mark') ?>
        <span class="brand-text"><span class="brand-kobi">KOBIFIX</span> <span class="brand-name">PROFIT360</span></span>
      </a>
      <p>Ne kadar sattığınızı değil, ne kadar kazandığınızı gösteren kârlılık paneli.</p>
      <?php if ($mail = SiteController::supportEmail()): ?><p><a href="mailto:<?= $e($mail) ?>"><?= $e($mail) ?></a></p><?php endif; ?>
    </div>
    <nav aria-label="Ürün">
      <h2 class="footer-title">Ürün</h2>
      <ul>
        <?php foreach (Pages::NAV as $href => $label): ?><li><a href="<?= $e($href) ?>"><?= $e($label) ?></a></li><?php endforeach; ?>
      </ul>
    </nav>
    <nav aria-label="Hesap">
      <h2 class="footer-title">Hesap</h2>
      <ul>
        <li><a href="/ucretsiz-dene">14 gün ücretsiz dene</a></li>
        <li><a href="/giris">Giriş yap</a></li>
        <li><a href="/iletisim?konu=enterprise#form">Kurumsal teklif</a></li>
      </ul>
    </nav>
    <nav aria-label="Yasal">
      <h2 class="footer-title">Yasal</h2>
      <ul>
        <?php foreach (Pages::LEGAL_NAV as $href => $label): ?><li><a href="<?= $e($href) ?>"><?= $e($label) ?></a></li><?php endforeach; ?>
      </ul>
    </nav>
  </div>
  <div class="container footer-bottom">
    <p>© <?= date('Y') ?> KOBIFIX PROFIT360. Fiyatlara KDV dahil değildir.</p>
    <p>Bu sitede yalnız oturum için zorunlu çerez kullanılır.</p>
  </div>
</footer>
</body>
</html>
