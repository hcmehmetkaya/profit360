<?php
use Profit360\Modules\Marketing\Pages;
use Profit360\Modules\Marketing\View;

$icon = fn(string $n) => View::partial('partials/icon', ['name' => $n]);
?>
<section class="page-hero section-dark">
  <div class="container narrow">
    <p class="eyebrow">Demo modu</p>
    <h1>Mağazanızı bağlamadan önce örnek verilerle keşfedin</h1>
    <p class="lead">Demo modu, PROFIT360 panelini örnek siparişler, ürünler, maliyetler ve finans hareketleriyle dolu, size özel ve yalıtılmış bir demo firmasında açar. Tüm ekranları gerçek bir işletme verisi varmış gibi inceleyebilirsiniz.</p>
    <div class="hero-actions">
      <a class="btn btn-primary btn-lg" href="<?= View::e(Pages::REGISTER_URL) ?>">Ücretsiz hesap oluştur</a>
      <a class="btn btn-ghost-light btn-lg" href="/giris">Zaten hesabım var</a>
    </div>
  </div>
</section>

<section class="section" aria-labelledby="demo-steps">
  <div class="container split">
    <div>
      <h2 id="demo-steps">Demoya nasıl ulaşılır?</h2>
      <ol class="steps">
        <li><span class="step-no">1</span><div><h3>Ücretsiz hesap oluşturun</h3><p>Ad, e-posta ve firma adınızla kayıt olun. Kart bilgisi istenmez; firmanız için 14 günlük deneme başlar.</p></div></li>
        <li><span class="step-no">2</span><div><h3>“Demo verileriyle keşfet” seçeneğine tıklayın</h3><p>Panelde bu seçenek, örnek verilerle dolu ayrı bir demo firması açar ve sizi o firmaya geçirir.</p></div></li>
        <li><span class="step-no">3</span><div><h3>İnceleyin, sonra kendi verinize geçin</h3><p>Hazır olduğunuzda firma seçiciden kendi firmanıza dönün; mağazanızı bağlayın ya da Excel/CSV ile verinizi yükleyin.</p></div></li>
      </ol>
    </div>
    <div>
      <?= View::partial('partials/dashboard-mockup') ?>
    </div>
  </div>
</section>

<section class="section section-alt" aria-labelledby="demo-facts">
  <div class="container">
    <div class="section-head"><h2 id="demo-facts">Demo hakkında bilmeniz gerekenler</h2></div>
    <div class="trust-grid">
      <div class="trust-item"><?= $icon('database') ?><div><h3>Gerçek verinizle karışmaz</h3><p>Demo firması kendi ayrı veritabanında çalışır; gerçek firmanızın raporlarına, limitlerine ya da faturasına hiçbir etkisi olmaz.</p></div></div>
      <div class="trust-item"><?= $icon('eye') ?><div><h3>Tüm özellikler açık</h3><p>Demo firmasında paket sınırı olmadan fiyatlandırma motoru, hakediş, raporlar ve uyarılar dahil her ekranı deneyebilirsiniz.</p></div></div>
      <div class="trust-item"><?= $icon('clock') ?><div><h3>İstediğiniz zaman sıfırlayın</h3><p>Demo verisini bozduğunuzu düşünürseniz tek tıkla başlangıç hâline döndürebilirsiniz.</p></div></div>
      <div class="trust-item"><?= $icon('alert') ?><div><h3>Rakamlar örnektir</h3><p>Demo verileri tamamen kurgusaldır; gerçek bir işletmeye ya da pazaryeri performansına ait değildir.</p></div></div>
    </div>
  </div>
</section>

<?= View::partial('partials/cta', ['title' => 'Demo verileriyle keşfetmeye hazır mısınız?']) ?>
