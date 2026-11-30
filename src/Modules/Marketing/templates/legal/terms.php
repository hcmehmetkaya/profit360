<?= Profit360\Modules\Marketing\View::partial('partials/legal-head', [
    'title' => 'Kullanım Koşulları',
    'intro' => 'PROFIT360 hizmetini kullanan firmalar ve kullanıcılar ile [ŞİRKET UNVANI] arasındaki temel kuralları belirler.',
]) ?>
<article class="section legal">
  <div class="container narrow legal-body">
    <p class="legal-meta">Sürüm: Taslak v0.1 · Son güncelleme: [YAYIN TARİHİ]</p>

    <h2 id="t1">1. Taraflar ve kabul</h2>
    <p>Bu Kullanım Koşulları (“Koşullar”), [ŞİRKET UNVANI], [ŞİRKET ADRESİ], MERSİS No: [MERSİS NO] (“PROFIT360”, “Hizmet Sağlayıcı”) ile PROFIT360’a kayıt olan tüzel kişi veya tacir (“Abone”) ve Abone adına sistemi kullanan gerçek kişiler (“Kullanıcı”) arasında uygulanır. Kayıt sırasında Koşulları onaylayan kişi, Abone adına bağlayıcı işlem yapmaya yetkili olduğunu beyan eder.</p>
    <p>PROFIT360 ticari bir yazılım hizmetidir ve <strong>işletmelere (B2B)</strong> yöneliktir. <span class="legal-flag">Hukuki inceleme: şahıs işletmesi / gerçek kişi tacir aboneler ile tüketici sıfatı taşıyabilecek kişilerin kaydının nasıl ele alınacağı.</span></p>

    <h2 id="t2">2. Hizmetin tanımı</h2>
    <p>PROFIT360; pazaryeri ve e-ticaret satış verilerini, maliyet ve gider bilgilerini bir araya getirerek sipariş, ürün ve dönem bazında kârlılık analizi, fiyatlandırma hesaplamaları, hakediş karşılaştırmaları, raporlar ve uyarılar sunan, internet üzerinden abonelikle sağlanan bir yazılım hizmetidir (SaaS). Paketlerin kapsamı ve limitleri <a href="/fiyatlandirma">Fiyatlandırma</a> sayfasında ve uygulama içinde gösterilir.</p>

    <h2 id="t3">3. Hesaplamaların niteliği — önemli</h2>
    <ul>
      <li>PROFIT360’ın ürettiği kâr, maliyet, vergi ve fiyat hesapları <strong>yönetimsel bilgi</strong> amaçlıdır; muhasebe kaydı, resmî mali tablo, vergi beyannamesi veya mali müşavirlik/hukuki danışmanlık hizmeti yerine geçmez.</li>
      <li>Hesapların doğruluğu, pazaryerlerinden alınan verilerin ve Abone’nin girdiği maliyet, kural ve giderlerin doğruluğuna bağlıdır. Gerçek finans hareketi bulunmayan kalemler Abone’nin kurallarıyla <strong>tahmin</strong> edilir ve “Tahmini” olarak işaretlenir.</li>
      <li>Pazaryerlerinin API’lerindeki gecikme, kesinti, eksik veya hatalı veri ya da kural değişikliklerinden PROFIT360 sorumlu tutulamaz; bu durumlarda verinin düzeltilmesi için makul çaba gösterilir.</li>
      <li>Abone, fiyatlandırma ve iş kararlarını kendi değerlendirmesiyle verir.</li>
    </ul>

    <h2 id="t4">4. Hesap güvenliği ve kullanıcılar</h2>
    <ul>
      <li>Abone, kullanıcılarının giriş bilgilerini gizli tutmaktan ve kullanıcılarına verdiği rol ve yetkilerden sorumludur.</li>
      <li>Hesapta yetkisiz bir kullanım fark edildiğinde PROFIT360’a derhâl bildirim yapılmalıdır.</li>
      <li>Abone, PROFIT360’a girdiği pazaryeri API anahtarlarının kendisine ait olduğunu ve bu kullanım için ilgili pazaryerinin koşullarına uygun yetkiye sahip olduğunu beyan eder.</li>
    </ul>

    <h2 id="t5">5. Kabul edilemez kullanım</h2>
    <p>Hizmet; hukuka aykırı amaçlarla, başkasına ait hesap veya API bilgileriyle, sistemin güvenliğini test etmek veya aşmak amacıyla izinsiz tarama/saldırı yaparak, aşırı otomatik istekle altyapıyı zorlayarak, yazılımı tersine mühendislikle çözerek ya da hizmeti üçüncü kişilere yeniden satarak kullanılamaz. Bu durumlarda PROFIT360 hesabı askıya alabilir.</p>

    <h2 id="t6">6. Veriler ve fikrî mülkiyet</h2>
    <ul>
      <li>Abone’nin yüklediği ve pazaryerlerinden aktarılan veriler <strong>Abone’ye aittir</strong>. PROFIT360 bu verileri yalnız hizmeti sunmak için işler.</li>
      <li>Abone, aboneliği süresince ve sona ermesinden sonra <a href="/abonelik-ve-iptal-kosullari">Abonelik ve İptal Koşulları</a>’nda belirtilen süre içinde verilerini dışa aktarabilir.</li>
      <li>Yazılım, arayüz, hesaplama yöntemleri, marka ve içerikler üzerindeki tüm haklar [ŞİRKET UNVANI]’na aittir. Abone’ye abonelik süresince devredilemez, münhasır olmayan bir kullanım hakkı tanınır.</li>
      <li>Kişisel verilerin işlenmesi <a href="/kvkk-aydinlatma-metni">KVKK Aydınlatma Metni</a> ve <a href="/gizlilik-politikasi">Gizlilik Politikası</a>’na tabidir. Abone’nin alıcılarına ait kişisel veriler bakımından PROFIT360 veri işleyendir. <span class="legal-flag">Hukuki inceleme: ayrı Veri İşleme Eki.</span></li>
    </ul>

    <h2 id="t7">7. Hizmet sürekliliği</h2>
    <p>PROFIT360 hizmeti makul özenle kesintisiz sunmaya çalışır; ancak planlı bakım, altyapı sağlayıcısı kaynaklı arızalar ve mücbir sebepler nedeniyle kesinti yaşanabilir. Planlı bakımlar mümkün olduğunca önceden duyurulur. Bu taslak, belirli bir erişilebilirlik oranı (SLA) taahhüdü içermez; ENTERPRISE sözleşmelerinde ayrıca kararlaştırılabilir.</p>

    <h2 id="t8">8. Sorumluluğun sınırlandırılması</h2>
    <p>Mevzuatın izin verdiği ölçüde PROFIT360’ın Abone’ye karşı toplam sorumluluğu, zararın doğduğu tarihten önceki [12 ay] içinde Abone tarafından fiilen ödenen abonelik bedeli ile sınırlıdır. Kâr kaybı, ciro kaybı, itibar kaybı gibi dolaylı zararlardan sorumluluk kabul edilmez. Kast ve ağır kusur hâlleri saklıdır. <span class="legal-flag">Hukuki inceleme: Türk Borçlar Kanunu m.115 ve genel işlem koşulları (m.20–25) bakımından sınırlamanın geçerliliği ve kabul yöntemi.</span></p>

    <h2 id="t9">9. Değişiklikler</h2>
    <p>PROFIT360 bu Koşulları ve paket içeriklerini değiştirebilir. Abone aleyhine esaslı değişiklikler yürürlükten en az [30 gün] önce e-posta veya uygulama içi bildirimle duyurulur; Abone değişikliği kabul etmezse aboneliğini mevcut dönem sonunda sona erdirebilir.</p>

    <h2 id="t10">10. Fesih</h2>
    <p>Abone aboneliğini <a href="/abonelik-ve-iptal-kosullari">Abonelik ve İptal Koşulları</a> uyarınca dilediği zaman sona erdirebilir. PROFIT360, Koşullar’ın esaslı ihlali hâlinde yazılı bildirimle hesabı askıya alabilir veya sözleşmeyi feshedebilir.</p>

    <h2 id="t11">11. Uygulanacak hukuk ve yetki</h2>
    <p>Bu Koşullar Türkiye Cumhuriyeti hukukuna tabidir. Uyuşmazlıklarda [İSTANBUL (ÇAĞLAYAN)] mahkemeleri ve icra daireleri yetkilidir. PROFIT360’ın elektronik kayıtları, HMK m.193 kapsamında delil teşkil eder. <span class="legal-flag">Hukuki inceleme: yetki şartının tacirler arası geçerliliği (HMK m.17), delil sözleşmesi hükmünün genel işlem koşulu olarak geçerliliği.</span></p>

    <h2 id="t12">12. İletişim</h2>
    <p>[ŞİRKET UNVANI] · [ŞİRKET ADRESİ] · [KEP ADRESİ] · <a href="/iletisim">İletişim formu</a></p>
  </div>
</article>
