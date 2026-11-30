<?php
use Profit360\Modules\Marketing\View;
/** @var array $faq */
?>
<section class="page-hero section-dark">
  <div class="container narrow">
    <p class="eyebrow">SSS</p>
    <h1>Sıkça sorulan sorular</h1>
    <p class="lead">Kâr hesabının mantığı, vergiler, veri güvenliği ve abonelik hakkında en çok sorulanlar. Yanıtını bulamadığınız sorular için <a href="/iletisim">bize yazın</a>.</p>
  </div>
</section>

<section class="section" aria-label="Sorular ve yanıtlar">
  <div class="container narrow">
    <div class="faq-list">
      <?php foreach ($faq as $i => $f): ?>
      <details class="faq-item" id="<?= View::e($f['id']) ?>"<?= $i === 0 ? ' open' : '' ?>>
        <summary><h2 class="faq-q"><?= View::e($f['q']) ?></h2></summary>
        <div class="faq-a"><?= $f['a'] ?></div>
      </details>
      <?php endforeach; ?>
    </div>
    <p class="fine-print">Bu sayfadaki vergi açıklamaları genel bilgilendirme amaçlıdır ve mali müşavirlik hizmeti yerine geçmez.</p>
  </div>
</section>

<?= View::partial('partials/cta') ?>
