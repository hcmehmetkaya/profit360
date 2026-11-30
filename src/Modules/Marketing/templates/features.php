<?php
use Profit360\Modules\Marketing\View;

$icon = fn(string $n) => View::partial('partials/icon', ['name' => $n]);
$blocks = [
    ['siparis-bazli-kar', 'receipt', 'Sipariş bazlı gerçek kâr', 'Her siparişin KDV hariç satış tutarından tüm doğrudan giderler düşülür ve katkı kârı hesaplanır.', [
        'Komisyon, kargo, hizmet bedeli, iade, ambalaj, reklam payı ve ürün maliyeti ayrı ayrı gösterilir.',
        'Her tutarın kaynağı hesap izinde görünür: hangi finans hareketi ya da hangi kural.',
        'Kâr hesabı KDV hariç esasa göre yapılır; stopaj gider değil, mahsup edilebilir vergi alacağı olarak ayrıca izlenir.',
        'Sipariş durumu açıkça işaretlenir: Tahmini, Kesinleşmiş, Mutabakatı tamamlanmış ya da Eksik verili.',
    ]],
    ['maliyet-merkezi', 'layers', 'Tarihsel maliyet merkezi', 'Maliyetleriniz değiştikçe geçmiş kârınız bozulmaz.', [
        'Ürün maliyetleri geçerlilik tarihiyle sürümlenir; sipariş kendi tarihindeki maliyetle hesaplanır.',
        'Maliyeti girilmemiş ürün sıfır kabul edilmez; ilgili siparişler “Eksik verili” olarak listelenir.',
        'Maliyetleri toplu olarak Excel/CSV ile yükleyebilir ya da tek tek güncelleyebilirsiniz.',
        'Genel giderlerinizi (kira, personel, yazılım vb.) kategorilere ayırarak dönem kârınızı görün.',
    ]],
    ['kesintiler', 'truck', 'Komisyon, kargo, iade ve reklam', 'Pazaryeri kesintilerinin tamamını tek ekranda toplayın.', [
        'Gerçek kesinti henüz gelmediyse firma kurallarınızla tahmin yapılır ve “Tahmini” olarak işaretlenir.',
        'İade edilen siparişlerde dönüş kargosu ve işlem maliyeti kâra yansıtılır; ürünün yeniden satılabilir olup olmadığını kurallarınız belirler.',
        'Reklam harcamalarını dönem ve kanal bazında girerek reklam sonrası kârınızı görün.',
    ]],
    ['fiyatlandirma-motoru', 'tag', 'Fiyatlandırma motoru', 'Fiyatınızı ciroya göre değil, hedef kârınıza göre belirleyin.', [
        'Hedef kâr marjı ya da tutarına göre olması gereken satış fiyatını hesaplayın.',
        'Komisyon oranı, kargo ve maliyet değiştiğinde kârın nasıl değişeceğini önceden görün.',
        'Mevcut fiyatı hedefin altında kalan ürünleri listeleyin.',
    ]],
    ['hakedis-mutabakat', 'scale', 'Hakediş ve mutabakat', 'Hesabınıza yatması gereken ile yatan tutarı karşılaştırın.', [
        'Sipariş bazında beklenen hakediş ve gerçekleşen ödeme yan yana gösterilir.',
        'Eksik, fazla ya da gecikmiş ödemeler ayrıca listelenir.',
        'Ödeme beklenenle eşleştiğinde sipariş “Mutabakatı tamamlanmış” durumuna geçer.',
    ]],
    ['raporlar', 'chart', 'Raporlar', 'Kararlarınızı ciroya değil kâra göre verin.', [
        'Ürün, kategori, marka, mağaza, pazaryeri ve dönem bazında kârlılık.',
        'En çok kazandıran ve zarar ettiren ürünler.',
        'Raporları Excel’e aktararak muhasebe ve yönetim ekibinizle paylaşın.',
    ]],
    ['uyarilar', 'bell', 'Uyarılar', 'Sorun büyümeden haberdar olun.', [
        'Zararına satılan siparişler ve düşük marjlı ürünler.',
        'Maliyeti eksik ürünler ve senkronizasyon hataları.',
        'Düşük marj eşiğini firmanıza göre ayarlayın.',
    ]],
    ['coklu-magaza', 'store', 'Çoklu mağaza ve ekip', 'Tüm satış kanallarınızı tek panelde birleştirin.', [
        'Birden fazla pazaryeri hesabını ve mağazayı aynı firmada yönetin.',
        'Kanallar arası kârlılığı karşılaştırın.',
        'Ekip üyelerine rol bazlı yetki verin: firma sahibi, yönetici, finans, operasyon ve izleyici.',
    ]],
];
?>
<section class="page-hero section-dark">
  <div class="container narrow">
    <p class="eyebrow">Özellikler</p>
    <h1>Gerçek kârınızı görmek için ihtiyacınız olan her şey</h1>
    <p class="lead">PROFIT360, siparişlerinizi, finans hareketlerinizi ve maliyetlerinizi birleştirir; her sipariş için izlenebilir bir kâr hesabı üretir.</p>
    <div class="hero-actions"><a class="btn btn-primary btn-lg" href="/ucretsiz-dene">14 Gün Ücretsiz Dene</a><a class="btn btn-ghost-light btn-lg" href="/fiyatlandirma">Paketleri gör</a></div>
  </div>
</section>

<nav class="section subnav" aria-label="Özellik başlıkları">
  <div class="container">
    <ul class="chip-list">
      <?php foreach ($blocks as [$id, , $t]): ?><li><a class="chip" href="#<?= $id ?>"><?= View::e($t) ?></a></li><?php endforeach; ?>
    </ul>
  </div>
</nav>

<?php foreach ($blocks as $n => [$id, $ic, $t, $lead, $items]): ?>
<section class="section feature-detail<?= $n % 2 ? ' section-alt' : '' ?>" id="<?= $id ?>" aria-labelledby="<?= $id ?>-h">
  <div class="container split">
    <div>
      <span class="feature-icon feature-icon-lg"><?= $icon($ic) ?></span>
      <h2 id="<?= $id ?>-h"><?= View::e($t) ?></h2>
      <p class="lead"><?= View::e($lead) ?></p>
    </div>
    <div>
      <ul class="check-list">
        <?php foreach ($items as $it): ?><li><?= $icon('check') ?><span><?= View::e($it) ?></span></li><?php endforeach; ?>
      </ul>
      <?php if ($id === 'siparis-bazli-kar'): ?><?= View::partial('partials/waterfall') ?><?php endif; ?>
    </div>
  </div>
</section>
<?php endforeach; ?>

<section class="section" aria-labelledby="import-title">
  <div class="container split">
    <div>
      <span class="feature-icon feature-icon-lg"><?= $icon('upload') ?></span>
      <h2 id="import-title">Excel / CSV ile hemen başlayın</h2>
      <p class="lead">API entegrasyonu beklemeden sipariş, ürün, maliyet ve gider verilerinizi hazır şablonlarla yükleyin.</p>
    </div>
    <ul class="check-list">
      <li><?= $icon('check') ?><span>Her satır yüklenmeden önce doğrulanır; hatalı satırlar satır numarasıyla raporlanır.</span></li>
      <li><?= $icon('check') ?><span>Aynı kayıt ikinci kez yüklendiğinde mükerrer oluşmaz.</span></li>
      <li><?= $icon('check') ?><span>Yükleme geçmişi saklanır; hangi verinin ne zaman geldiğini görürsünüz.</span></li>
    </ul>
  </div>
</section>

<?= View::partial('partials/cta') ?>
