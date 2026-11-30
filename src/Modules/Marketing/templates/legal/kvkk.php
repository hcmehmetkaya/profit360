<?= Profit360\Modules\Marketing\View::partial('partials/legal-head', [
    'title' => 'KVKK Aydınlatma Metni',
    'intro' => '6698 sayılı Kişisel Verilerin Korunması Kanunu’nun 10. maddesi ve Aydınlatma Yükümlülüğünün Yerine Getirilmesinde Uyulacak Usul ve Esaslar Hakkında Tebliğ kapsamında hazırlanmıştır.',
]) ?>
<article class="section legal">
  <div class="container narrow legal-body">
    <p class="legal-meta">Sürüm: Taslak v0.1 · Son güncelleme: [YAYIN TARİHİ]</p>

    <nav class="legal-toc" aria-label="İçindekiler">
      <ol>
        <li><a href="#k1">Veri sorumlusu</a></li>
        <li><a href="#k2">Kimlerin hangi verilerini işliyoruz?</a></li>
        <li><a href="#k3">İşleme amaçları</a></li>
        <li><a href="#k4">Toplama yöntemi ve hukuki sebepler</a></li>
        <li><a href="#k5">Aktarım</a></li>
        <li><a href="#k6">Saklama süreleri</a></li>
        <li><a href="#k7">Satıcıların alıcı verileri (veri işleyen sıfatı)</a></li>
        <li><a href="#k8">KVKK 11. madde kapsamındaki haklarınız</a></li>
        <li><a href="#k9">Başvuru yöntemi ve iletişim</a></li>
      </ol>
    </nav>

    <h2 id="k1">1. Veri sorumlusu</h2>
    <p>Kişisel verileriniz, veri sorumlusu sıfatıyla <strong>[ŞİRKET UNVANI]</strong> (“Şirket”, “PROFIT360”) tarafından aşağıda açıklanan kapsamda işlenmektedir.</p>
    <ul>
      <li>Adres: [ŞİRKET ADRESİ]</li>
      <li>MERSİS No: [MERSİS NO] · Vergi dairesi / No: [VERGİ DAİRESİ / NO]</li>
      <li>KEP adresi: [KEP ADRESİ]</li>
      <li>Başvuru e-posta adresi: [KVKK BAŞVURU E-POSTASI]</li>
      <li>VERBİS kaydı: [VERBİS KAYIT DURUMU / İSTİSNA DEĞERLENDİRMESİ]</li>
    </ul>

    <h2 id="k2">2. Kimlerin hangi verilerini işliyoruz?</h2>
    <div class="table-wrap">
    <table class="legal-table">
      <thead><tr><th scope="col">İlgili kişi grubu</th><th scope="col">Veri kategorileri</th></tr></thead>
      <tbody>
        <tr><th scope="row">Web sitesi ziyaretçileri</th><td>İşlem güvenliği: IP adresi, tarayıcı/cihaz bilgisi, istek zamanı ve adresi (sunucu kayıtları); oturum çerezi.</td></tr>
        <tr><th scope="row">İletişim formunu dolduranlar</th><td>Kimlik: ad soyad. İletişim: e-posta, telefon (isteğe bağlı). Müşteri işlem: firma adı, talep konusu ve mesaj içeriği. İşlem güvenliği: IP adresi, gönderim zamanı.</td></tr>
        <tr><th scope="row">Hesap sahipleri ve firma kullanıcıları</th><td>Kimlik: ad soyad. İletişim: e-posta, telefon. Müşteri işlem: firma unvanı, vergi dairesi/numarası, adres, abonelik ve ödeme kayıtları (kart bilgisi hariç), destek talepleri. İşlem güvenliği: şifre özeti (şifrenin kendisi saklanmaz), giriş kayıtları, IP adresi, tarayıcı bilgisi, denetim (audit) kayıtları. Finans: fatura bilgileri.</td></tr>
        <tr><th scope="row">Davet edilen ekip üyeleri</th><td>Kimlik ve iletişim: ad soyad, e-posta; rol ve yetki bilgisi.</td></tr>
      </tbody>
    </table>
    </div>
    <p>Pazaryeri hesaplarınızdan aktarılan sipariş verilerinde yer alan alıcılara ait kişisel veriler hakkında 7. bölüme bakınız.</p>

    <h2 id="k3">3. İşleme amaçları</h2>
    <ul>
      <li>Üyelik kaydının oluşturulması, kimlik doğrulama ve hesabın yönetilmesi,</li>
      <li>PROFIT360 hizmetinin sunulması: pazaryeri ve dosya verilerinin aktarılması, kârlılık hesaplarının yapılması, raporlama,</li>
      <li>Abonelik, ödeme ve faturalandırma süreçlerinin yürütülmesi,</li>
      <li>İletişim, teklif ve destek taleplerinin yanıtlanması,</li>
      <li>Bilgi güvenliği süreçlerinin yürütülmesi: kötüye kullanımın, yetkisiz erişimin ve otomatik saldırıların önlenmesi (ör. hız sınırlaması, giriş denemesi takibi),</li>
      <li>Hizmetle ilgili zorunlu bilgilendirmelerin (şifre sıfırlama, abonelik süresi, güvenlik bildirimleri) gönderilmesi,</li>
      <li>Mevzuattan kaynaklanan yükümlülüklerin yerine getirilmesi ve yetkili kurum taleplerinin karşılanması,</li>
      <li>Hukuki uyuşmazlıklarda hakların tesisi, kullanılması ve korunması.</li>
    </ul>
    <p>Ticari elektronik ileti (kampanya, bülten) gönderimi yalnız ayrıca alınacak onayınız ile yapılır. <span class="legal-flag">Hukuki inceleme: 6563 sayılı Kanun ve İYS kaydı gerekliliği; şu an pazarlama iletisi gönderimi planlanmamaktadır.</span></p>

    <h2 id="k4">4. Toplama yöntemi ve hukuki sebepler</h2>
    <p>Kişisel verileriniz; web sitesi formları, uygulama içi ekranlar, pazaryeri API bağlantıları, yüklediğiniz Excel/CSV dosyaları, e-posta yazışmaları ve sunucu kayıtları aracılığıyla, kısmen otomatik yollarla elektronik ortamda toplanır. Verileriniz KVKK’nın 5. maddesinin 2. fıkrasında yer alan şu hukuki sebeplere dayanılarak işlenir:</p>
    <ul>
      <li><strong>(c) Sözleşmenin kurulması veya ifası:</strong> üyelik, abonelik, hizmetin sunulması, destek,</li>
      <li><strong>(ç) Hukuki yükümlülüğün yerine getirilmesi:</strong> faturalandırma, vergi ve ticaret mevzuatı kapsamındaki saklama yükümlülükleri, yetkili makam talepleri,</li>
      <li><strong>(e) Bir hakkın tesisi, kullanılması veya korunması:</strong> uyuşmazlık durumunda delil olarak kullanılacak kayıtlar,</li>
      <li><strong>(f) Meşru menfaat:</strong> bilgi güvenliği, kötüye kullanımın önlenmesi, hizmet kalitesinin ölçülmesi; iletişim formu taleplerinin yanıtlanması (sözleşme öncesi görüşmeler bakımından ayrıca (c) bendi).</li>
    </ul>
    <p>Açık rıza gerektiren bir işleme faaliyeti (ör. pazarlama iletisi) ortaya çıkarsa, ayrıca açık rızanız alınacaktır. <span class="legal-flag">Hukuki inceleme: iletişim formunda işaretlenen onay kutusu “aydınlatıldım” beyanıdır, açık rıza değildir; bu ayrımın yeterliliği.</span></p>

    <h2 id="k5">5. Kişisel verilerin aktarılması</h2>
    <p>Kişisel verileriniz, yukarıdaki amaçlarla sınırlı ve ölçülü olarak aşağıdaki alıcı gruplarına aktarılabilir:</p>
    <ul>
      <li><strong>Barındırma (hosting) ve altyapı hizmet sağlayıcısı:</strong> [HOSTING SAĞLAYICI ADI, ÜLKE] — sunucu ve veritabanı hizmeti,</li>
      <li><strong>E-posta gönderim hizmet sağlayıcısı:</strong> [E-POSTA SAĞLAYICI ADI, ÜLKE] — hesap doğrulama, şifre sıfırlama ve bildirim e-postaları,</li>
      <li><strong>Ödeme kuruluşu:</strong> [ÖDEME KURULUŞU ADI] — kartlı ödemelerde ödeme işleminin gerçekleştirilmesi; kart bilgileri doğrudan ödeme kuruluşunun ekranında girilir, PROFIT360 tarafından saklanmaz,</li>
      <li><strong>Mali müşavir / muhasebe ve hukuk danışmanları:</strong> yasal yükümlülükler ve hakların korunması,</li>
      <li><strong>Yetkili kamu kurum ve kuruluşları:</strong> mevzuatın gerektirdiği hâllerde ve talep üzerine,</li>
      <li><strong>Bağladığınız pazaryerleri:</strong> yalnız sizin talimatınızla ve verinizi çekmek amacıyla yapılan API istekleri kapsamında.</li>
    </ul>
    <p><strong>Yurt dışına aktarım:</strong> Yukarıdaki hizmet sağlayıcılardan herhangi birinin sunucuları yurt dışında bulunuyorsa aktarım, KVKK’nın 9. maddesinde öngörülen şartlara (yeterlilik kararı, uygun güvenceler — ör. Kurul’un ilan ettiği standart sözleşmelerin imzalanması ve Kurum’a bildirilmesi — ya da arızi istisnalar) uygun olarak yapılır. <span class="legal-flag">Hukuki inceleme: sağlayıcıların sunucu konumları kesinleşince yurt dışı aktarım dayanağı ve standart sözleşme bildirimi belirlenmelidir.</span></p>

    <h2 id="k6">6. Saklama süreleri</h2>
    <div class="table-wrap">
    <table class="legal-table">
      <thead><tr><th scope="col">Veri</th><th scope="col">Süre</th></tr></thead>
      <tbody>
        <tr><td>Hesap ve abonelik kayıtları, faturalar</td><td>Sözleşme süresince ve sona ermesinden itibaren [10 yıl] (Türk Ticaret Kanunu ve Vergi Usul Kanunu saklama yükümlülükleri)</td></tr>
        <tr><td>Firma finans verileri (siparişler, maliyetler, raporlar)</td><td>Abonelik süresince; hesabın kapatılmasından sonra [30 gün] içinde dışa aktarma imkânı tanınır, ardından silinir ya da anonim hâle getirilir. Yedeklerden silinme [en geç 90 gün]</td></tr>
        <tr><td>İletişim formu kayıtları</td><td>Talebin sonuçlanmasından itibaren [2 yıl]</td></tr>
        <tr><td>Güvenlik ve erişim kayıtları (log)</td><td>[1–2 yıl]</td></tr>
        <tr><td>Oturum çerezi</td><td>Tarayıcı oturumu süresince; en fazla [7 gün] mutlak oturum süresi</td></tr>
      </tbody>
    </table>
    </div>
    <p>Süreler dolduğunda veriler, Kişisel Verilerin Silinmesi, Yok Edilmesi veya Anonim Hale Getirilmesi Hakkında Yönetmelik’e uygun olarak silinir, yok edilir veya anonim hâle getirilir. <span class="legal-flag">Hukuki inceleme: köşeli parantezli sürelerin kesinleştirilmesi, kişisel veri saklama ve imha politikası hazırlanması.</span></p>

    <h2 id="k7">7. Satıcıların alıcı verileri (veri işleyen sıfatı)</h2>
    <p>PROFIT360’a pazaryeri hesabınızı bağladığınızda ya da sipariş dosyası yüklediğinizde, siparişlerde yer alan alıcı adı, teslimat şehri ve benzeri bilgiler sisteme aktarılabilir. Bu veriler bakımından <strong>veri sorumlusu satıcı firmadır</strong>; PROFIT360 bu verileri yalnız satıcının talimatıyla ve kârlılık hesabı amacıyla, satıcı adına <strong>veri işleyen</strong> sıfatıyla işler. Alıcı verileri her firmaya ait ayrı veritabanında tutulur ve başka hiçbir firmayla paylaşılmaz. Hizmet için gerekmeyen alıcı verilerinin aktarımı asgari düzeyde tutulur.</p>
    <p><span class="legal-flag">Hukuki inceleme: satıcılarla veri işleme sözleşmesi (KVKK m.12/2) yapılması; kullanım koşullarına ek olarak ayrı bir “Veri İşleme Eki” gerekliliği; alıcı verilerinin maskelenmesi/asgarileştirilmesi.</span></p>

    <h2 id="k8">8. KVKK 11. madde kapsamındaki haklarınız</h2>
    <p>Veri sorumlusuna başvurarak;</p>
    <ol class="alpha-list">
      <li>Kişisel verilerinizin işlenip işlenmediğini öğrenme,</li>
      <li>Kişisel verileriniz işlenmişse buna ilişkin bilgi talep etme,</li>
      <li>Kişisel verilerinizin işlenme amacını ve bunların amacına uygun kullanılıp kullanılmadığını öğrenme,</li>
      <li>Yurt içinde veya yurt dışında kişisel verilerinizin aktarıldığı üçüncü kişileri bilme,</li>
      <li>Kişisel verilerinizin eksik veya yanlış işlenmiş olması hâlinde bunların düzeltilmesini isteme ve bu kapsamda yapılan işlemin aktarıldığı üçüncü kişilere bildirilmesini isteme,</li>
      <li>KVKK’nın 7. maddesinde öngörülen şartlar çerçevesinde kişisel verilerinizin silinmesini veya yok edilmesini isteme ve bu kapsamda yapılan işlemin aktarıldığı üçüncü kişilere bildirilmesini isteme,</li>
      <li>İşlenen verilerinizin münhasıran otomatik sistemler vasıtasıyla analiz edilmesi suretiyle aleyhinize bir sonucun ortaya çıkmasına itiraz etme,</li>
      <li>Kişisel verilerinizin kanuna aykırı olarak işlenmesi sebebiyle zarara uğramanız hâlinde zararın giderilmesini talep etme</li>
    </ol>
    <p>haklarına sahipsiniz.</p>

    <h2 id="k9">9. Başvuru yöntemi ve iletişim</h2>
    <p>Haklarınıza ilişkin taleplerinizi, Veri Sorumlusuna Başvuru Usul ve Esasları Hakkında Tebliğ’e uygun olarak; kimliğinizi tespit edici bilgilerle birlikte yazılı olarak [ŞİRKET ADRESİ] adresine, [KEP ADRESİ] kayıtlı elektronik posta adresine, güvenli elektronik imza ile ya da sistemimizde kayıtlı e-posta adresinizden [KVKK BAŞVURU E-POSTASI] adresine iletebilirsiniz. Başvurunuz, talebin niteliğine göre en kısa sürede ve en geç <strong>30 gün</strong> içinde ücretsiz olarak sonuçlandırılır; işlemin ayrıca bir maliyet gerektirmesi hâlinde Kurul’ca belirlenen tarifedeki ücret alınabilir.</p>
    <p>Başvurunuzun reddedilmesi, verilen cevabın yetersiz bulunması veya süresinde cevap verilmemesi hâlinde Kişisel Verileri Koruma Kurulu’na şikâyette bulunma hakkınız saklıdır.</p>
  </div>
</article>
