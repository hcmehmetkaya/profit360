<?= Profit360\Modules\Marketing\View::partial('partials/legal-head', [
    'title' => 'Abonelik ve İptal Koşulları',
    'intro' => 'Ücretsiz deneme, ödeme, yenileme, paket değişikliği, iptal ve iade kurallarını açıklar. Bu koşullar Kullanım Koşulları’nın ayrılmaz parçasıdır.',
]) ?>
<article class="section legal">
  <div class="container narrow legal-body">
    <p class="legal-meta">Sürüm: Taslak v0.1 · Son güncelleme: [YAYIN TARİHİ]</p>

    <h2 id="a1">1. Ücretsiz deneme</h2>
    <ul>
      <li>Her yeni firma hesabı için <strong>14 günlük</strong> ücretsiz deneme süresi, kaydın tamamlandığı anda başlar.</li>
      <li>Deneme için kart veya ödeme bilgisi istenmez; deneme sonunda <strong>otomatik ücretlendirme yapılmaz</strong>.</li>
      <li>Deneme süresi dolduğunda ve ücretli bir paket başlatılmadığında hesap <strong>salt okunur</strong> hâle gelir: verilerinizi görüntüleyebilir ve dışa aktarabilirsiniz, yeni veri ekleyemez ve değişiklik yapamazsınız.</li>
      <li>Deneme hakkı firma başına bir kez kullanılabilir. Kötüye kullanım (ör. aynı firma için tekrar tekrar hesap açılması) hâlinde deneme hakkı tanınmayabilir.</li>
      <li>Demo firması (örnek verili) deneme süresinden ve paket limitlerinden bağımsızdır, gerçek veri içermez.</li>
    </ul>

    <h2 id="a2">2. Paketler ve fiyatlar</h2>
    <ul>
      <li>Güncel paketler, limitler ve fiyatlar <a href="/fiyatlandirma">Fiyatlandırma</a> sayfasında yayımlanır. Fiyatlar aylık olup <strong>KDV hariçtir</strong>; faturada yürürlükteki KDV ayrıca eklenir.</li>
      <li>ENTERPRISE paketi için fiyat ve limitler Abone ile ayrıca yapılan teklif/sözleşmede belirlenir.</li>
      <li>Fiyat değişiklikleri en az [30 gün] önceden duyurulur ve ödemesi yapılmış dönemi etkilemez; yeni fiyat bir sonraki dönemden itibaren uygulanır.</li>
      <li>İndirim kuponları, kupon koşullarında belirtildiği şekilde (ör. yalnız ilk ödeme) uygulanır ve nakde çevrilemez.</li>
    </ul>

    <h2 id="a3">3. Ödeme ve faturalandırma</h2>
    <ul>
      <li>Ödeme, banka havalesi/EFT ile ya da yetkili ödeme kuruluşu aracılığıyla kartla, <strong>dönem başında peşin</strong> yapılır. Havale ödemelerinde abonelik, ödemenin hesaplarımıza ulaştığının doğrulanmasıyla başlar.</li>
      <li>Kart bilgileri PROFIT360 tarafından saklanmaz.</li>
      <li>Her ödeme için Abone’nin firma bilgilerine e-fatura veya e-arşiv fatura düzenlenir. Fatura bilgilerinin doğruluğundan Abone sorumludur.</li>
    </ul>

    <h2 id="a4">4. Dönem ve yenileme</h2>
    <ul>
      <li>Abonelik dönemi, ödemenin onaylandığı günden başlayarak bir ay (ya da yıllık seçenek sunulduğunda bir yıl) sürer.</li>
      <li><strong>Otomatik yenileme:</strong> Tekrarlayan ödeme altyapısı devreye alınana kadar abonelikler otomatik olarak kartınızdan çekim yapılarak yenilenmez; her yeni dönem için ödeme yapmanız gerekir. Dönem bitişinden önce e-posta ve uygulama içi bildirimle hatırlatma yapılır.</li>
      <li>Otomatik yenileme ileride sunulursa, yalnız Abone’nin açık talimatıyla etkinleştirilir; Abone bu talimatı dilediği zaman geri alabilir.</li>
      <li>Dönem bitiminden sonra ödeme yapılmazsa [3 günlük] ek süre tanınır; ek süre sonunda hesap salt okunur hâle gelir.</li>
    </ul>
    <p><span class="legal-flag">Hukuki inceleme: ileride otomatik yenileme açıldığında yenileme öncesi bildirim süresi, talimat metni ve ödeme kuruluşu sözleşmesiyle uyum.</span></p>

    <h2 id="a5">5. Paket değişikliği</h2>
    <ul>
      <li><strong>Yükseltme:</strong> Yeni paketin ödemesi onaylandığında yeni paket ve limitler hemen geçerli olur. Kalan dönem için kıst hesaplama yapılıp yapılmayacağı ödeme ekranında gösterilir. <span class="legal-flag">Hukuki inceleme / ürün kararı: kıst (pro-rata) iade veya mahsup kuralı netleştirilmeli.</span></li>
      <li><strong>Düşürme:</strong> Mevcut dönemin sonunda uygulanır. Yeni paketin limitlerini aşan kullanım (ör. mağaza sayısı) varsa, düşürme öncesi bu kullanımın azaltılması istenebilir; mevcut veriler silinmez.</li>
    </ul>

    <h2 id="a6">6. İptal</h2>
    <ul>
      <li>Abone, aboneliğini uygulamadaki abonelik ekranından <strong>dilediği zaman</strong> iptal edebilir. Yetki yalnız firma sahibindedir.</li>
      <li>İptal, ödemesi yapılmış dönemin <strong>sonunda</strong> geçerli olur. Dönem bitene kadar tüm özellikler kullanılmaya devam eder; dönem bitmeden iptal geri alınabilir.</li>
      <li>Dönem sonunda hesap salt okunur hâle gelir.</li>
    </ul>

    <h2 id="a7">7. İade</h2>
    <p>PROFIT360 yalnız işletmelere yönelik bir hizmettir. Abonelik bedelleri, ödemesi yapılmış dönem için kural olarak <strong>iade edilmez</strong>; dönem ortasında yapılan iptallerde kalan gün için kıst iade yapılmaz. Aşağıdaki hâllerde ödenen bedel iade edilir veya sonraki döneme mahsup edilir:</p>
    <ul>
      <li>Mükerrer veya hatalı tahsilat,</li>
      <li>Hizmetin PROFIT360 kaynaklı nedenlerle dönem boyunca kesintisiz olarak [7 gün] veya daha uzun süre kullanılamaması,</li>
      <li>PROFIT360’ın esaslı bir yükümlülüğünü yerine getirmemesi nedeniyle Abone’nin sözleşmeyi feshetmesi.</li>
    </ul>
    <p>İade, ödemenin yapıldığı yönteme (kart ise aynı karta, havale ise Abone’nin firma adına kayıtlı banka hesabına) [14 gün] içinde yapılır.</p>
    <div class="legal-flag-block">
      <strong>Hukuki inceleme gerektiren konu — cayma hakkı:</strong>
      <p>6502 sayılı Tüketicinin Korunması Hakkında Kanun ve Mesafeli Sözleşmeler Yönetmeliği <em>tüketici</em> işlemlerine uygulanır; tacirler arası (B2B) aboneliklerde cayma hakkı kural olarak bulunmaz. Ancak gerçek kişi bir kullanıcının ticari veya mesleki amaç dışında abone olması hâlinde 14 günlük cayma hakkı ve Yönetmelik m.15’teki istisnalar (ör. elektronik ortamda anında ifa edilen hizmetler, ifaya tüketicinin onayıyla başlanması) gündeme gelebilir. Kayıt akışında abonenin tacir/işletme olduğunun beyanı, ön bilgilendirme formu ve mesafeli satış sözleşmesi gerekip gerekmediği, 14 günlük ücretsiz denemenin bu değerlendirmeye etkisi hukukçu tarafından netleştirilmelidir.</p>
    </div>

    <h2 id="a8">8. Abonelik sona erdikten sonra verileriniz</h2>
    <ul>
      <li>Abonelik veya deneme sona erdikten sonra veriler [90 gün] boyunca salt okunur olarak saklanır; bu sürede yeniden abone olarak kaldığınız yerden devam edebilir veya verilerinizi dışa aktarabilirsiniz.</li>
      <li>Bu sürenin sonunda, önceden e-posta ile bildirim yapılarak firma veritabanı silinir. Yasal saklama yükümlülüğü bulunan fatura ve abonelik kayıtları bu sürenin dışındadır.</li>
      <li>Firma sahibi, hesabının ve verilerinin daha erken silinmesini talep edebilir.</li>
    </ul>
    <p><span class="legal-flag">Hukuki inceleme / ürün kararı: 90 günlük saklama süresi ve silme bildirimi süreci kesinleştirilmeli; KVKK saklama-imha politikası ile uyumlu olmalı.</span></p>

    <h2 id="a9">9. Askıya alma</h2>
    <p>Kullanım Koşulları’nın esaslı ihlali, ödeme işleminin hileli olduğunun tespiti veya yetkili makam talebi hâlinde hesap askıya alınabilir. Askı süresince veriler silinmez; Abone’ye gerekçe bildirilir.</p>

    <h2 id="a10">10. İletişim</h2>
    <p>[ŞİRKET UNVANI] · [ŞİRKET ADRESİ]. Abonelik ve fatura soruları için <a href="/iletisim">iletişim formu</a> ya da [DESTEK E-POSTASI].</p>
  </div>
</article>
