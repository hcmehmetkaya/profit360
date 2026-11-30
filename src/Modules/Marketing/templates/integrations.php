<?php
use Profit360\Modules\Marketing\View;

$groups = [
    'live' => ['Bağlantı ve veri aktarımı', ['active', 'beta', 'available']],
    'soon' => ['Yakında', ['soon']],
];
?>
<section class="page-hero section-dark">
  <div class="container narrow">
    <p class="eyebrow">Entegrasyonlar</p>
    <h1>Satış kanallarınızı PROFIT360’a bağlayın</h1>
    <p class="lead">Entegrasyonlarımızın durumunu olduğu gibi paylaşıyoruz. Bir kanal henüz doğrudan bağlanamıyorsa verinizi Excel/CSV ile yükleyerek bugün başlayabilirsiniz.</p>
  </div>
</section>

<section class="section" aria-labelledby="int-live">
  <div class="container">
    <div class="section-head">
      <h2 id="int-live"><?= View::e($groups['live'][0]) ?></h2>
      <p class="lead">Beta durumundaki entegrasyonlarda bağlantı altyapısı hazırdır; canlı mağazalarla doğrulama tamamlandığında bu sayfada “Aktif” olarak güncellenecektir.</p>
    </div>
    <?= View::partial('partials/integration-list', ['integrations' => $integrations, 'only' => $groups['live'][1]]) ?>
  </div>
</section>

<section class="section section-alt" aria-labelledby="int-soon">
  <div class="container">
    <div class="section-head">
      <h2 id="int-soon">Yakında</h2>
      <p class="lead">Aşağıdaki kanallar yol haritamızda. Öncelik sıralamasında sizin ihtiyacınız belirleyici; kullandığınız kanalı <a href="/iletisim">bize yazın</a>.</p>
    </div>
    <?= View::partial('partials/integration-list', ['integrations' => $integrations, 'only' => $groups['soon'][1]]) ?>
  </div>
</section>

<section class="section" aria-labelledby="int-how">
  <div class="container split">
    <div>
      <h2 id="int-how">Bağlantı nasıl çalışır?</h2>
      <p class="lead">Pazaryerinin satıcı paneli üzerinden oluşturduğunuz API bilgilerini PROFIT360’a girersiniz; siparişler, ürünler ve finans hareketleri düzenli olarak çekilir.</p>
    </div>
    <ul class="check-list">
      <li><?= View::partial('partials/icon', ['name' => 'key']) ?><span>API anahtarlarınız şifrelenerek saklanır, panelde yalnız maskeli gösterilir.</span></li>
      <li><?= View::partial('partials/icon', ['name' => 'link']) ?><span>Kaydetmeden önce bağlantı test edilir; hatalı bilgiler kaydedilmez.</span></li>
      <li><?= View::partial('partials/icon', ['name' => 'clock']) ?><span>Her senkronizasyonun sonucu ve olası hataları panelde görünür; isterseniz elle başlatabilirsiniz.</span></li>
      <li><?= View::partial('partials/icon', ['name' => 'layers']) ?><span>Gelen ham veri değiştirilmeden saklanır; aynı kayıt ikinci kez işlenmez.</span></li>
    </ul>
  </div>
</section>

<p class="container fine-print">Pazaryeri ve platform adları ilgili sahiplerinin ticari markalarıdır; yalnız entegrasyon kapsamını belirtmek amacıyla anılmıştır. PROFIT360 bu kuruluşların resmî iş ortağı olduğunu beyan etmez.</p>

<?= View::partial('partials/cta') ?>
