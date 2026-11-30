<?= Profit360\Modules\Marketing\View::partial('partials/legal-head', [
    'title' => 'Gizlilik Politikası',
    'intro' => 'PROFIT360 web sitesini ve uygulamasını kullanırken hangi bilgileri neden topladığımızı, nasıl koruduğumuzu ve çerez kullanımımızı açıklar.',
]) ?>
<article class="section legal">
  <div class="container narrow legal-body">
    <p class="legal-meta">Sürüm: Taslak v0.1 · Son güncelleme: [YAYIN TARİHİ]</p>

    <h2 id="p1">1. Kapsam</h2>
    <p>Bu politika, [ŞİRKET UNVANI] (“PROFIT360”) tarafından işletilen satış sitesi ve PROFIT360 uygulaması için geçerlidir. Kişisel verilerin işlenmesine ilişkin yasal aydınlatma, <a href="/kvkk-aydinlatma-metni">KVKK Aydınlatma Metni</a>’nde yer alır; bu politika onu tamamlar ve onunla çelişmesi hâlinde Aydınlatma Metni esas alınır.</p>

    <h2 id="p2">2. Topladığımız bilgiler</h2>
    <ul>
      <li><strong>Sizin verdiğiniz bilgiler:</strong> kayıt, firma bilgileri, iletişim formu ve destek talepleri.</li>
      <li><strong>Sizin bağladığınız kaynaklardan gelen bilgiler:</strong> pazaryeri API bağlantıları ve yüklediğiniz dosyalardaki sipariş, ürün, maliyet, gider ve finans verileri.</li>
      <li><strong>Teknik bilgiler:</strong> IP adresi, tarayıcı türü, istek zamanı ve adresi gibi sunucu kayıtları; güvenlik amaçlı hız sınırı sayaçları.</li>
    </ul>
    <p>Kredi/banka kartı bilgileriniz PROFIT360 sunucularında <strong>saklanmaz</strong>; kartlı ödemeler yetkili ödeme kuruluşunun ekranında gerçekleşir.</p>

    <h2 id="p3">3. Bilgileri nasıl kullanıyoruz?</h2>
    <ul>
      <li>Hizmeti sunmak, kârlılık hesaplarını yapmak ve raporlamak,</li>
      <li>Hesabınızı ve aboneliğinizi yönetmek, faturalandırmak,</li>
      <li>Sorularınızı ve destek taleplerinizi yanıtlamak,</li>
      <li>Hizmetin güvenliğini sağlamak ve kötüye kullanımı önlemek,</li>
      <li>Yasal yükümlülüklerimizi yerine getirmek.</li>
    </ul>
    <p>Finansal verilerinizi <strong>satmayız</strong>, reklam amacıyla üçüncü kişilerle paylaşmayız ve başka firmaların raporlarında kullanmayız. <span class="legal-flag">Hukuki inceleme: ileride anonim/toplulaştırılmış istatistik (ör. sektör ortalaması) üretilecekse bu politikaya açıkça eklenmeli.</span></p>

    <h2 id="p4">4. Çerezler</h2>
    <p>Satış sitesinde ve uygulamada yalnız <strong>zorunlu bir oturum çerezi</strong> kullanılır:</p>
    <div class="table-wrap">
    <table class="legal-table">
      <thead><tr><th scope="col">Çerez</th><th scope="col">Amaç</th><th scope="col">Süre</th><th scope="col">Tür</th></tr></thead>
      <tbody>
        <tr><td><code>p360_sid</code></td><td>Oturumu sürdürmek, giriş durumunu ve form güvenlik anahtarını (CSRF) tutmak</td><td>Tarayıcı kapanana kadar; sunucu tarafında boşta kalma ve en fazla 7 gün mutlak süre</td><td>Birinci taraf, zorunlu, HttpOnly</td></tr>
      </tbody>
    </table>
    </div>
    <p>Satış sitesinde bu çerez yalnız iletişim formunu açtığınızda oluşturulur. Analitik, reklam veya sosyal medya çerezi ya da üçüncü taraf izleme kodu <strong>kullanılmaz</strong>. Zorunlu çerezler hizmetin çalışması için gerekli olduğundan açık rıza aranmaz; tarayıcınızdan çerezleri engelleyebilirsiniz, ancak bu durumda giriş yapamaz ve formu gönderemezsiniz. İleride zorunlu olmayan bir çerez eklenirse önceden onayınız alınacak ve bu politika güncellenecektir. <span class="legal-flag">Hukuki inceleme: KVK Kurumu Çerez Uygulamaları Hakkında Rehber ile uyum teyidi.</span></p>

    <h2 id="p5">5. Verilerinizi nasıl koruyoruz?</h2>
    <ul>
      <li>Her firmanın finansal verisi kendine ait <strong>ayrı bir veritabanında</strong> tutulur.</li>
      <li>Pazaryeri API anahtarları veritabanında <strong>şifrelenmiş</strong> olarak saklanır, arayüzde yalnız maskeli gösterilir.</li>
      <li>Şifreler geri döndürülemez biçimde özetlenerek (hash) saklanır.</li>
      <li>Bağlantılar HTTPS ile şifrelenir; oturum çerezi HttpOnly ve SameSite özelliklidir.</li>
      <li>Rol tabanlı yetkilendirme, hatalı giriş denemelerinde hesap kilitleme ve hız sınırlama uygulanır.</li>
      <li>Önemli işlemler denetim kaydına yazılır; kayıtlarda şifre ve anahtar gibi hassas alanlar otomatik temizlenir.</li>
    </ul>
    <p>Hiçbir sistem mutlak güvenlik garantisi veremez. Bir veri ihlali tespit edilmesi hâlinde mevzuatın öngördüğü sürede Kurul’a ve etkilenen kişilere bildirim yapılır.</p>

    <h2 id="p6">6. Verilerinizin kontrolü</h2>
    <p>Firma sahibi olarak verilerinizi uygulama içinden dışa aktarabilir, hesabınızın kapatılmasını ve verilerinizin silinmesini talep edebilirsiniz. Ayrıntılar ve KVKK kapsamındaki haklarınız için <a href="/kvkk-aydinlatma-metni#k8">Aydınlatma Metni</a>’ne bakınız.</p>

    <h2 id="p7">7. Değişiklikler</h2>
    <p>Bu politikayı güncelleyebiliriz. Önemli değişiklikleri yürürlükten önce e-posta veya uygulama içi bildirimle duyururuz. Güncel sürüm her zaman bu sayfada yayımlanır.</p>

    <h2 id="p8">8. İletişim</h2>
    <p>Sorularınız için [ŞİRKET UNVANI], [ŞİRKET ADRESİ], [KVKK BAŞVURU E-POSTASI] ya da <a href="/iletisim">iletişim formu</a>.</p>
  </div>
</article>
