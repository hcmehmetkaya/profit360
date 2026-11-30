<?php
/** @var array $plans Billing::publicPlans() — canlı veritabanından */
use Profit360\Modules\Marketing\Pages;
use Profit360\Modules\Marketing\View;

$e = [View::class, 'e'];
$fmtInt = fn($n) => number_format((int)$n, 0, ',', '.');
?>
<?php if (!$plans): ?>
  <div class="notice" role="status">
    <p>Paket bilgileri şu anda yüklenemedi. Güncel fiyatlar için lütfen biraz sonra tekrar deneyin ya da <a href="/iletisim">bize yazın</a>.</p>
  </div>
<?php else: ?>
  <div class="pricing-grid">
    <?php foreach ($plans as $p):
        $featured = $p['code'] === 'pro';
        $custom = $p['is_custom_quote'] || $p['price_monthly'] === null;
    ?>
    <article class="price-card<?= $featured ? ' is-featured' : '' ?>" aria-labelledby="plan-<?= $e($p['code']) ?>">
      <?php if ($featured): ?><p class="price-badge">Fiyatlandırma motoru dahil</p><?php endif; ?>
      <h3 id="plan-<?= $e($p['code']) ?>" class="plan-name"><?= $e($p['name']) ?></h3>
      <?php if ($p['description']): ?><p class="plan-desc"><?= $e($p['description']) ?></p><?php endif; ?>
      <div class="plan-price">
        <?php if ($custom): ?>
          <span class="amount amount-text">Özel teklif</span>
          <span class="per">İhtiyacınıza göre fiyatlandırılır</span>
        <?php else: ?>
          <span class="amount"><span class="cur">₺</span><?= $e(View::price($p['price_monthly'])) ?></span>
          <span class="per">/ ay · KDV hariç</span>
        <?php endif; ?>
      </div>
      <ul class="plan-features">
        <?php foreach ($p['highlights'] as $h): ?><li><?= $e($h) ?></li><?php endforeach; ?>
        <?php if (!empty($p['limits']['users'])): ?><li><?= $e($fmtInt($p['limits']['users'])) ?> kullanıcıya kadar</li><?php endif; ?>
      </ul>
      <?php if ($custom): ?>
        <a class="btn btn-outline btn-block" href="/iletisim?konu=enterprise#form">Teklif isteyin</a>
        <p class="plan-note">Görüşme sonrası size özel limit ve fiyat</p>
      <?php else: ?>
        <a class="btn <?= $featured ? 'btn-primary' : 'btn-dark' ?> btn-block" href="<?= $e(Pages::REGISTER_URL . '?plan=' . rawurlencode($p['code'])) ?>">14 gün ücretsiz dene</a>
        <p class="plan-note">14 gün ücretsiz deneme · Kart bilgisi gerekmez</p>
      <?php endif; ?>
    </article>
    <?php endforeach; ?>
  </div>
  <p class="pricing-footnote">Fiyatlara KDV dahil değildir. Tüm paketlerde 14 gün ücretsiz deneme vardır; deneme sonunda paket seçmezseniz ücretlendirilmezsiniz.</p>
<?php endif; ?>
