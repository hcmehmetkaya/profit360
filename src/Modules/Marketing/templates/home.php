<?php
use Profit360\Modules\Marketing\View;

$icon = fn(string $n) => View::partial('partials/icon', ['name' => $n]);
$features = [
    ['receipt', 'Sipariş bazlı gerçek kâr', 'Her siparişin komisyon, kargo, hizmet bedeli, iade, ambalaj, reklam ve ürün maliyeti sonrası katkı kârını görün.'],
    ['layers', 'Tarihsel maliyet merkezi', 'Ürün maliyetlerini geçerlilik tarihiyle sürümleyin; her sipariş, kendi tarihindeki maliyetle hesaplanır.'],
    ['truck', 'Komisyon, kargo, iade, reklam', 'Pazaryeri kesintilerini ve reklam harcamalarını tek yerde toplayın; nereden ne kadar kaybettiğinizi bilin.'],
    ['tag', 'Fiyatlandırma motoru', 'Hedef kâr marjınıza göre satış fiyatı hesaplayın; komisyon ve kargo değişince fiyatınızın ne olması gerektiğini görün.'],
    ['scale', 'Hakediş ve mutabakat', 'Pazaryerinin yatırması gereken tutarla yatan tutarı karşılaştırın; eksik ya da fazla ödemeleri yakalayın.'],
    ['chart', 'Raporlar', 'Ürün, kategori, mağaza ve dönem bazında kârlılık raporları; Excel’e aktarın.'],
    ['bell', 'Uyarılar', 'Zarar eden sipariş, düşük marjlı ürün ya da eksik maliyet olduğunda haberdar olun.'],
    ['store', 'Çoklu mağaza', 'Birden fazla pazaryeri hesabınızı ve mağazanızı tek panelden karşılaştırın.'],
];
?>
<section class="hero">
  <div class="container hero-grid">
    <div class="hero-copy">
      <p class="eyebrow">Pazaryeri ve e-ticaret satıcıları için kârlılık paneli</p>
      <h1 class="hero-title">Ne Kadar Sattığını Değil, Ne Kadar Kazandığını Bil.</h1>
      <p class="hero-sub">Tüm pazaryerlerinizi tek panelden yönetin. Gerçek maliyetlerinizi, giderlerinizi ve kârlılığınızı analiz ederek işletmenizin geleceğine doğru kararlarla yön verin.</p>
      <div class="hero-actions">
        <a class="btn btn-primary btn-lg" href="/ucretsiz-dene">14 Gün Ücretsiz Dene</a>
        <a class="btn btn-ghost-light btn-lg" href="/demo">Demoyu incele</a>
      </div>
      <ul class="hero-points">
        <li><?= $icon('check') ?>Kart bilgisi gerekmez</li>
        <li><?= $icon('check') ?>KDV hariç gerçek kâr</li>
        <li><?= $icon('check') ?>Firmanıza özel ayrı veritabanı</li>
      </ul>
    </div>
    <div class="hero-visual">
      <?= View::partial('partials/dashboard-mockup') ?>
    </div>
  </div>
</section>

<section class="section" aria-labelledby="problem-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow eyebrow-dark">Neden PROFIT360?</p>
      <h2 id="problem-title">Ciro artıyor ama kâr nereye gidiyor?</h2>
      <p class="lead">Pazaryeri panelleri size ne kadar sattığınızı söyler. Komisyon, kargo, iade, reklam ve değişen ürün maliyetleri düşüldükten sonra elinizde ne kaldığını ise çoğu zaman bir tablo dosyasında, tahminle hesaplarsınız.</p>
    </div>
    <div class="problem-grid">
      <div class="problem-card">
        <h3>Kesintiler dağınık</h3>
        <p>Komisyon, kargo, hizmet bedeli ve iade kesintileri farklı raporlarda, farklı tarihlerde görünür. Tek bir siparişin gerçek kârını bulmak saatler alır.</p>
      </div>
      <div class="problem-card">
        <h3>Maliyetler değişiyor</h3>
        <p>Tedarik fiyatınız değiştiğinde eski siparişleri yeni maliyetle hesaplamak geçmiş kârınızı bozar; güncel maliyeti unutmak ise bugünkü kârınızı.</p>
      </div>
      <div class="problem-card">
        <h3>Hakediş tutmuyor</h3>
        <p>Hesabınıza yatan tutarın neden beklediğinizden farklı olduğunu açıklamak için her ödemeyi sipariş sipariş eşleştirmeniz gerekir.</p>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt" aria-labelledby="features-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow eyebrow-dark">Neler yapar?</p>
      <h2 id="features-title">Satıştan kâra giden her kalem, tek panelde</h2>
      <p class="lead">PROFIT360, siparişlerinizi ve finans hareketlerinizi birleştirir; her tutarın nereden geldiğini gösteren izlenebilir bir kâr hesabı üretir.</p>
    </div>
    <div class="feature-grid">
      <?php foreach ($features as [$ic, $t, $d]): ?>
      <article class="feature-card">
        <span class="feature-icon"><?= $icon($ic) ?></span>
        <h3><?= View::e($t) ?></h3>
        <p><?= View::e($d) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
    <p class="section-more"><a class="link-arrow" href="/ozellikler">Tüm özellikleri inceleyin</a></p>
  </div>
</section>

<section class="section" aria-labelledby="how-title">
  <div class="container split">
    <div>
      <p class="eyebrow eyebrow-dark">Nasıl çalışır?</p>
      <h2 id="how-title">Üç adımda gerçek kârınızı görün</h2>
      <ol class="steps">
        <li><span class="step-no">1</span><div><h3>Verinizi bağlayın</h3><p>Pazaryeri API bilgilerinizi girin ya da sipariş ve finans verinizi Excel/CSV şablonuyla yükleyin.</p></div></li>
        <li><span class="step-no">2</span><div><h3>Maliyetlerinizi tanımlayın</h3><p>Ürün maliyetlerini, ambalaj ve genel giderleri geçerlilik tarihleriyle girin. Eksik maliyetler açıkça işaretlenir.</p></div></li>
        <li><span class="step-no">3</span><div><h3>Kâra göre karar verin</h3><p>Zarar eden ürünleri, düşük marjlı kanalları ve fiyat güncellemesi gereken ürünleri raporlardan görün.</p></div></li>
      </ol>
    </div>
    <div>
      <?= View::partial('partials/waterfall') ?>
    </div>
  </div>
</section>

<section class="section section-dark" aria-labelledby="status-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">Şeffaf hesap</p>
      <h2 id="status-title">Tahmin mi, kesin mi? Her zaman bilirsiniz</h2>
      <p class="lead">Pazaryeri faturaları gecikebilir. PROFIT360 o ana kadar kurallarınızla tahmin yapar, gerçek hareket gelince hesabı kendiliğinden yeniler ve her siparişin durumunu açıkça gösterir.</p>
    </div>
    <ol class="status-flow">
      <li class="sf-est"><span class="badge badge-est">Tahmini</span><p>Gerçek kesinti henüz gelmedi; komisyon ve kargo sizin kurallarınızla tahmin edildi.</p></li>
      <li class="sf-ok"><span class="badge badge-ok">Kesinleşmiş</span><p>Tüm giderler pazaryerinin gerçek finans hareketlerinden alındı.</p></li>
      <li class="sf-rec"><span class="badge badge-rec">Mutabakatı tamamlanmış</span><p>Ödeme hesabınıza yattı ve beklenen tutarla eşleşti.</p></li>
      <li class="sf-miss"><span class="badge badge-miss">Eksik verili</span><p>Ürün maliyeti bilinmiyor; sıfır kabul edilmez, kâr toplamına eklenmez.</p></li>
    </ol>
  </div>
</section>

<section class="section" aria-labelledby="int-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow eyebrow-dark">Entegrasyonlar</p>
      <h2 id="int-title">Satış kanallarınızla bağlantı</h2>
      <p class="lead">Entegrasyon durumlarını olduğu gibi paylaşıyoruz. Her durumda verilerinizi Excel/CSV ile yükleyerek hemen başlayabilirsiniz.</p>
    </div>
    <?= View::partial('partials/integration-list', ['integrations' => $integrations, 'only' => ['active', 'beta', 'available'], 'compact' => true]) ?>
    <p class="section-more"><a class="link-arrow" href="/entegrasyonlar">Yakında gelecek entegrasyonlar dahil tüm liste</a></p>
  </div>
</section>

<section class="section section-alt" aria-labelledby="pricing-title" id="fiyatlar">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow eyebrow-dark">Fiyatlandırma</p>
      <h2 id="pricing-title">İşletmenizin ölçeğine uygun paket</h2>
      <p class="lead">Tüm paketlerde 14 gün ücretsiz deneme. Fiyatlara KDV dahil değildir.</p>
    </div>
    <?= View::partial('partials/pricing-cards', ['plans' => $plans]) ?>
  </div>
</section>

<section class="section" aria-labelledby="sec-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow eyebrow-dark">Güvenlik</p>
      <h2 id="sec-title">Finansal veriniz yalnız size ait</h2>
    </div>
    <div class="trust-grid">
      <div class="trust-item"><?= $icon('database') ?><div><h3>Firma başına ayrı veritabanı</h3><p>Sipariş, maliyet ve finans verileriniz başka firmalarla aynı tabloda tutulmaz.</p></div></div>
      <div class="trust-item"><?= $icon('key') ?><div><h3>Şifreli API anahtarları</h3><p>Pazaryeri bağlantı bilgileriniz şifrelenerek saklanır, panelde yalnız maskeli gösterilir.</p></div></div>
      <div class="trust-item"><?= $icon('users') ?><div><h3>Rol tabanlı yetki</h3><p>Ekip arkadaşlarınıza yalnız ihtiyaç duydukları ekranları açın; önemli işlemler kayıt altına alınır.</p></div></div>
      <div class="trust-item"><?= $icon('shield') ?><div><h3>Kart bilgisi saklanmaz</h3><p>Ödeme bilgileriniz PROFIT360 sunucularında tutulmaz.</p></div></div>
    </div>
  </div>
</section>

<?= View::partial('partials/cta') ?>
