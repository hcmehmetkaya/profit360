# Yasal metinler — hukuki inceleme listesi

Satış sitesindeki dört yasal sayfa **TASLAK**tır ve her birinde “TASLAK — Yayından önce hukuki inceleme gerektirir” uyarısı görünür.
Metinler: `src/Modules/Marketing/templates/legal/{kvkk,privacy,terms,subscription}.php`. Sayfa içinde ⚑ işaretli “Hukuki inceleme” notları aşağıdaki maddelere karşılık gelir.
Yayına almadan önce: aşağıdaki maddeler kapatılmalı, köşeli parantezli alanlar doldurulmalı, ⚑ notları ve taslak uyarısı (`partials/legal-head.php`) kaldırılmalıdır.

## 0. Doldurulacak alanlar (tüm sayfalar)
- [ŞİRKET UNVANI], [ŞİRKET ADRESİ], [MERSİS NO], [VERGİ DAİRESİ / NO], [KEP ADRESİ], [KVKK BAŞVURU E-POSTASI], [DESTEK E-POSTASI], [YAYIN TARİHİ]
- [HOSTING SAĞLAYICI ADI, ÜLKE], [E-POSTA SAĞLAYICI ADI, ÜLKE], [ÖDEME KURULUŞU ADI] (PayTR / iyzico — hangisi canlıya alınırsa)
- Yetkili mahkeme: [İSTANBUL (ÇAĞLAYAN)] önerisi
- `config.php` içinde `support_email` tanımlanırsa sitede gösterilir; şu an hiçbir kişisel e-posta sabit yazılı değildir.

## 1. KVKK Aydınlatma Metni (`/kvkk-aydinlatma-metni`)
1. **VERBİS**: kayıt yükümlülüğü / istisna değerlendirmesi (çalışan sayısı, yıllık bilanço, ana faaliyet konusu özel nitelikli veri işleme değil).
2. **Hukuki sebeplerin eşleştirilmesi**: her işleme amacı için m.5/2 bendinin doğruluğu (özellikle iletişim formunda (c) + (f) birlikte kullanımı).
3. **İletişim formundaki onay kutusu**: “aydınlatıldım” beyanı olarak tasarlandı, açık rıza değildir. Aydınlatma ile rızanın aynı metinde birleştirilmemesi ilkesine uygunluk; kutunun gerekli olup olmadığı.
4. **Yurt dışına aktarım (m.9, 2024 değişikliği)**: hosting/e-posta sağlayıcıların sunucu konumu; yurt dışındaysa standart sözleşme imzalanması ve 5 iş günü içinde Kurum’a bildirim.
5. **Saklama süreleri**: hesap/fatura için 10 yıl (TTK m.82, VUK m.253), finans verisi için hesap kapanışı sonrası 30 gün dışa aktarma + 90 gün yedek silme, iletişim formu 2 yıl, log 1–2 yıl önerileri. 5651 sayılı Kanun kapsamında (yer sağlayıcı?) trafik kaydı yükümlülüğü olup olmadığı.
6. **Saklama ve imha politikası** hazırlanması (Silme/Yok Etme/Anonimleştirme Yönetmeliği).
7. **Veri işleyen sıfatı**: satıcıların alıcı verileri (ad, şehir vb.) için PROFIT360 veri işleyen; satıcılarla **Veri İşleme Sözleşmesi/Eki** (m.12/2) gerekliliği, alt işleyenlerin (hosting) listelenmesi, alıcı verilerinin asgarileştirilmesi/maskelenmesi.
8. **Ticari elektronik ileti**: 6563 sayılı Kanun ve İYS kaydı — şu an pazarlama iletisi planlanmıyor; planlanırsa ayrı onay akışı.
9. **Başvuru yolları**: Veri Sorumlusuna Başvuru Usul ve Esasları Tebliği ile uyum; kayıtlı e-posta adresinden başvurunun kabulü.

## 2. Gizlilik Politikası (`/gizlilik-politikasi`)
10. **Çerezler**: yalnız zorunlu `p360_sid` oturum çerezi (HttpOnly, SameSite=Lax). KVK Kurumu Çerez Uygulamaları Rehberi’ne göre zorunlu çerez için rıza aranmaması ve bilgilendirmenin yeterliliği. Analitik/izleme eklenirse onay mekanizması gerekecek.
11. **Toplulaştırılmış/anonim istatistik** (ör. sektör ortalaması) ileride üretilecekse politikaya eklenmesi ve anonimleştirme yeterliliği.
12. **Veri ihlali bildirimi**: “mevzuatın öngördüğü süre” ifadesi — Kurul kararı uyarınca 72 saat; metne açık yazılıp yazılmayacağı.
13. Gizlilik Politikası ile Aydınlatma Metni arasındaki öncelik hükmünün uygunluğu.

## 3. Kullanım Koşulları (`/kullanim-kosullari`)
14. **B2B kapsam**: hizmet işletmelere yönelik. Şahıs işletmesi / gerçek kişi tacirler ve tüketici sıfatı taşıyabilecek kayıtların nasıl ele alınacağı (kayıt formuna “ticari amaçla kullanıyorum” beyanı eklenmesi önerilir — bu, Platform modülünde değişiklik gerektirir).
15. **Sorumluluk sınırı** (son 12 ay ödenen bedel; dolaylı zarar hariç): TBK m.115 (ağır kusur/kast), genel işlem koşulları (TBK m.20–25) — kayıt sırasında onay kutusu ile kabulün yeterliliği.
16. **Hesaplamaların niteliği** (yönetimsel bilgi, mali müşavirlik değildir) uyarısının yeterliliği; SSS’deki vergi açıklamalarının (KDV hariç kâr, stopajın mahsup edilebilir vergi alacağı olarak ele alınması) bir mali müşavir tarafından teyidi.
17. **Yetki şartı** (HMK m.17, yalnız tacirler arasında) ve **delil sözleşmesi** (HMK m.193) hükümlerinin genel işlem koşulu olarak geçerliliği.
18. **Değişiklik bildirimi** süresi [30 gün] ve tek taraflı değişiklik hakkının sınırları.
19. **Pazaryeri API kullanımı**: abonenin kendi API anahtarlarını üçüncü taraf yazılıma vermesinin pazaryeri satıcı sözleşmeleriyle uyumu (Trendyol/Hepsiburada entegratör koşulları).
20. Marka kullanımı: entegrasyon sayfasında pazaryeri adları yalnız metin olarak, “resmî iş ortaklığı beyan edilmez” notuyla anılıyor — yeterliliği.

## 4. Abonelik ve İptal Koşulları (`/abonelik-ve-iptal-kosullari`)
21. **Cayma hakkı / Mesafeli Sözleşmeler Yönetmeliği**: B2B aboneliklerde uygulanmadığı varsayımı; tüketici sıfatlı kayıt ihtimalinde 14 günlük cayma hakkı, m.15/1-ğ istisnası (elektronik ortamda anında ifa edilen hizmetler) için ön onay alınması, ön bilgilendirme formu ve mesafeli satış sözleşmesi gerekip gerekmediği; 14 günlük ücretsiz denemenin bu değerlendirmeye etkisi.
22. **İade politikası**: dönem bedeli kural olarak iade edilmez; istisnalar (mükerrer tahsilat, PROFIT360 kaynaklı [7 gün]+ kesinti, esaslı ihlal nedeniyle fesih). İade süresi [14 gün]. Geçerlilik ve sürelerin teyidi.
23. **Otomatik yenileme**: şu an kapalı (ARCHITECTURE P-009: tekrarlayan ödeme doğrulanana kadar). Açıldığında talimat metni, yenileme öncesi bildirim süresi ve ödeme kuruluşu sözleşmesiyle uyum.
24. **Paket yükseltmede kıst (pro-rata)** iade/mahsup kuralı — ürün kararı + hukuki metin.
25. **Ek süre** [3 gün] (kodda `Entitlements::GRACE_DAYS = 3`) ve süresi dolan hesabın salt okunur kalması — metinle kod uyumlu; değişirse birlikte güncellenmeli.
26. **Sona erme sonrası veri saklama** [90 gün] ve silme öncesi e-posta bildirimi — henüz kodda otomatik silme yok; ürün kararı + KVKK saklama-imha politikasıyla uyum.
27. **Fatura**: e-fatura / e-arşiv mükellefiyet durumu ve fatura düzenleme anı (havale onayı / kart tahsilatı).
28. **Fiyat değişikliği** bildirim süresi [30 gün].

## 5. Satış sitesi genel
29. Sitedeki tüm iddialar doğrulanabilir özellik açıklamalarıdır; müşteri sayısı, referans, yorum ve “%X daha fazla kâr” türü ifade yoktur (test ile korunur: `MarketingTest::testNoFakeSocialProofOrUnverifiedClaims`). Temsili görseller “Temsili görseldir” etiketlidir. Reklam Kurulu / Ticari Reklam ve Haksız Ticari Uygulamalar Yönetmeliği açısından “Kart bilgisi gerekmez”, “Firmanıza özel ayrı veritabanı”, “şifreli API anahtarları” ifadelerinin teyidi.
30. Fiyatların “KDV hariç” gösterimi: B2B için uygun; tüketiciye yönelik ilanda KDV dahil fiyat gösterimi zorunluluğu (Fiyat Etiketi Yönetmeliği) — B2B sınıflandırmasıyla birlikte değerlendirilmeli.
