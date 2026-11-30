<?php
use Profit360\Modules\Marketing\View;
?>
<section class="page-hero section-dark">
  <div class="container narrow center">
    <p class="eyebrow">Fiyatlandırma</p>
    <h1>Sade fiyatlar, 14 gün ücretsiz deneme</h1>
    <p class="lead">İşletmenizin büyüklüğüne uygun paketi seçin; ihtiyacınız büyüdükçe paketinizi yükseltin. Fiyatlara KDV dahil değildir.</p>
  </div>
</section>

<section class="section section-alt pricing-section" aria-labelledby="plans-title">
  <div class="container">
    <h2 id="plans-title" class="sr-only">Paketler</h2>
    <?= View::partial('partials/pricing-cards', ['plans' => $plans]) ?>
  </div>
</section>

<section class="section" aria-labelledby="pf-title">
  <div class="container">
    <div class="section-head">
      <h2 id="pf-title">Fiyatlandırma hakkında</h2>
    </div>
    <div class="faq-mini">
      <div>
        <h3>Deneme sonunda ne olur?</h3>
        <p>14 günlük deneme bittiğinde otomatik ücretlendirme yapılmaz. Paket seçip ödemenizi tamamladığınızda aboneliğiniz başlar; aksi hâlde verileriniz salt okunur olarak kalır.</p>
      </div>
      <div>
        <h3>Paket değiştirebilir miyim?</h3>
        <p>Paket yükseltmesi, yeni paketin ödemesi onaylandığında geçerli olur. Paket düşürme ise mevcut dönemin sonunda uygulanır.</p>
      </div>
      <div>
        <h3>İptal nasıl yapılır?</h3>
        <p>Aboneliğinizi panelden iptal edebilirsiniz; iptal, ödemesi yapılmış dönemin sonunda geçerli olur. <a href="/abonelik-ve-iptal-kosullari">Abonelik ve iptal koşulları</a></p>
      </div>
      <div>
        <h3>Daha yüksek limitlere mi ihtiyacınız var?</h3>
        <p>Çok sayıda mağaza, yüksek sipariş hacmi, çoklu firma ya da özel entegrasyon için <a href="/iletisim?konu=enterprise#form">ENTERPRISE teklifi isteyin</a>.</p>
      </div>
    </div>
    <p class="pricing-footnote">Fiyatlara KDV dahil değildir. Gösterilen tutarlar aylık abonelik ücretidir.</p>
  </div>
</section>

<?= View::partial('partials/cta', ['title' => 'Önce deneyin, sonra karar verin']) ?>
