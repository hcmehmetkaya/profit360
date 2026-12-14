# Değişiklik günlüğü

## [0.8.3] — 2026-12-14 · Panelden güncelleme (KOBIFIX360 / HİKWO yöntemi)
- **Yeni: Süper Yönetici → Sistem güncellemesi.** `profit360-guncelleme-<sürüm>.zip` (kökünde `GUNCELLEME.json`: uygulama, sürüm, sürüm notları, dosya başına SHA256) panelden yüklenir: önce yalnız özet (değişen / yeni / aynı dosya, notlar) → şifre onayı → bakım modu → **tüm veritabanlarının yedeği** (alınamazsa hiçbir şey değişmez) → değişen dosyaların yedeği → atomik yazım (hata olursa otomatik geri) → yeni istekte platform + tüm firma migration'ları → kâr yeniden hesabı → bakım kapanır. Migration hatasında bakım açık kalır, kurtarma kartı çıkar.
- **Geri al:** dosyalar güncelleme öncesine döner, yeni eklenenler silinir; istenirse veritabanları güncelleme öncesi yedeğe (`--clean`) döner. Daha yeni güncellemeler önce geri alınmalı. Son 5 kayıt saklanır.
- Başka uygulamanın paketi (ör. KOBIFIX360), bozulmuş dosya, korunan yol (`config/config.php`, `storage/`), izin verilmeyen dosya türü ve eski sürüm reddedilir. Yalnız süper yönetici; uygula/geri al şifre ister; denetim kaydı.
- `bin/build-release.sh` artık tam paketin yanında güncelleme paketini de üretir (`bin/make-update-package.php`; notlar CHANGELOG'dan).
- `Backup::restore(..., clean)` ve terminal yöntemi (`bin/update.sh`, `rollback.sh`) aynen geçerli.
- Doğrulama: UpdaterTest (ret senaryoları + uygula/sonlandır/geri al), tarayıcıda uçtan uca panel tatbikatı (yanlış şifre, uygula, geri al), terminal tatbikatı 0.8.2 → 0.8.3.

## [0.8.2] — 2026-12-02 · Veri bütünlüğü (V1.0.0 sprint, Faz 2)
- **Kritik düzeltme — mükerrer sipariş:** Excel ile aktarılan sipariş, API'den zaten gelmiş bir siparişle aynıysa iki kez sayılıyordu (belgede anlatılan "API kaydı yerini alır" davranışı kodda yoktu). Artık: API'de olan sipariş numarası aktarılmaz (`stats.already_from_api`); aktarılmış sipariş sonradan API'den gelirse aktarılan kayıt kaldırılır, finans hareketleri API siparişine yeniden bağlanır.
- **Veri kapsama kartı (Genel Bakış):** satışın kâr hesabına giren oranı, giremeyen kısmın nedeni (maliyet eksik / ürün eşleşmesi yok / mağaza kuralı eksik), kesinleşmiş-tahmini-eksik verili sipariş sayıları, siparişi bulunamayan finans hareketleri ve yönlendirmeler; kapsama < %70 kritik uyarı ("gösterilen kâr eksik"). `GET /dashboard/coverage`.
- **Eksik maliyet şablonu:** Maliyet Merkezi → Eksik maliyetler → "Eksik maliyet şablonu (Excel)": kâra en çok etki edenden sıralı, maliyet içe aktarımıyla aynı başlıklar (BİLGİ sütunları yüklenmez); ilk maliyet tarih boş bırakılırsa tüm geçmiş siparişlere uygulanır. `GET /costs/missing/template`.
- **Promosyon: eşleşmeyen ürünleri kataloğa ekle:** Trendyol ürün kataloğu çekilmediği için hiç satılmamış ürünler eşleşmiyordu; Trendyol Excel'indeki gerçek bilgilerle (barkod, ad, marka, kategori, TSF) maliyetsiz ürün oluşturulur.
- **`bin/analyze-unmatched-finance.php`** (salt-okunur): siparişe bağlanamamış finans hareketlerinin nedeni (sipariş no yok / ilk siparişten önce / ilk 45 gün / sistemde yok / var ama bağlanmamış), tür, ay ve tutar dökümü.

## [0.8.1.1] — 2026-12-02 · Buybox: kendi fiyatınız müşterinin gördüğü fiyat (finansal düzeltme)
- **Düzeltme:** Buybox ekranında kendi fiyatınızdaki kâr TSF (ör. 399) üzerinden hesaplanıyordu; Trendyol `buyboxPrice` ise müşterinin gördüğü fiyattır (HİKWO staging'de doğrulandı: 379,05 = 399 × %95 sepette indirim). Kâr olduğundan yüksek görünüyordu.
- Kendi fiyatınız artık: buybox sizdeyse buybox fiyatı; değilse TSF × (yüklenen promosyon Excel'indeki müşteri fiyatı / TSF); o da yoksa TSF ("indirimler hariç" uyarısıyla). Sütun: "Sizin fiyatınız (müşterinin gördüğü)".
- Gerçek API doğrulaması: 175 barkod, yanıt alanları `barcode, buyboxPrice, buyboxOrder, hasMultipleSeller` (2./3. fiyat alanları bu hesapta gelmiyor).

## [0.8.1] — 2026-12-02 · Staging stabilizasyonu (V1.0.0 sprint, Faz 1)
- **Güvenli güncelleme (`bin/update.sh`)**: paket SHA256 bütünlüğü, ön kontrol, dosya tabanlı bakım modu (worker/cron dahil), **zorunlu yedek** (alınamazsa durur; önceden uyarıp devam ediyordu), kod arşivi, migration hatasında otomatik kod geri dönüşü, `last_update.json`.
- **Geri dönüş (`rollback.sh`)**: yalnız kod / belirli arşiv / kod + veritabanı; araç `storage/releases/` altında saklanır (eski sürüme dönüldükten sonra da kullanılabilir). Veritabanı geri yüklemesi `--clean` ile sonraki sürümün tablolarını bırakmaz (tatbikatta bulunan hata: geride kalan tablolar yeniden güncellemeyi bozardı).
- **`bin/doctor.php`**: salt-okunur sağlık ve sürüm raporu (PHP/eklentiler, yapılandırma, migration, worker/cron heartbeat, kuyruk, senkron, yedek). `--preflight`, `--json`.
- **Paket**: `MANIFEST.json` (sürüm, commit, migration listesi), `SHA256SUMS`, zip `.sha256`; içerik denetimi (config, test, geliştirme bağımlılığı, olası sır varsa paketleme durur).
- Worker ve cron heartbeat dosyaları; bakım sırasında iş almazlar.
- Testler: iş türü ↔ işleyici kaydı, bakım dosya bayrağı; e2e taraması 48 ekran (21 rapor, promosyon sekmeleri, buybox, desi) + telefon genişliği taşma + 13 Süper Yönetici ekranı.
- `tests/release/rehearse-update.sh`: güncelleme/geri dönüş tatbikatı.

## [0.8.0] — 2026-12-02 · Buybox takibi
- **Yeni ekran: Buybox** (Finans menüsü). Trendyol resmî **Ürün Buybox Kontrol Servisi** (`POST /integration/product/sellers/{sellerId}/products/buybox-information`, 10 barkod/istek) ile her ürünün buybox sırası, buybox fiyatı ve rakip olup olmadığı. Salt okunur; 3 saatte bir otomatik (`buybox.refresh_all`) ve "Verileri güncelle" ile.
- Özet: buybox kazanan / kaybedilen, **kaybedilen ama buybox fiyatında hâlâ kârlı** ürünler, kazanma oranı (rakipli ürünlerde). Liste fiyatınızda ve buybox fiyatında gerçek birim kâr (komisyon tarifesi aralığı, gerçek kargo/barem, hizmet bedeli, ambalaj, maliyet); elle fiyat girip hesaplama.
- 2./3. buybox fiyatı resmî dokümanda yok; yalnız yanıtta gelirse gösterilir.
- Ortak fiyat-kâr hesabı `Promotions\PriceProfit` (promosyon ve buybox aynı kural).
- `bin/probe-trendyol-buybox.php`: servisin hesapta çalıştığını 3 barkodla doğrulayan salt-okunur komut.
- Veritabanı: Buybox/001 (`buybox_status`).

## [0.7.4] — 2026-12-01 · İade zarar analizi ve reklam endeksleri
- **Yeni rapor: İade zarar analizi** (Rapor Merkezi → Giderler): ürün bazında iade adedi ve oranı, iade kargosu ve işlem, yeniden satılamayan ürün kaybı (hesap izinden), iade edilen adetlerin boşa giden gönderi kargosu, toplam iade zararı ve iade başı zarar.
- **Reklam giderleri raporu:** ciro, katkı kârı, **Reklam / kâr %** ve **Reklam / ciro %** endeksleri eklendi.
- Rapor sayısı 21.

## [0.7.3] — 2026-12-01 · Flaş Ürünler analizi
- **Promosyon Kârlılığı → Flaş Ürünler** sekmesi: Trendyol "Flaş Ürünler" Excel'i (sayfa "TeklifÜrünleri", 22 sütun; HİKWO 01.12.2026 dışa aktarımıyla doğrulandı: 61 ürün, 302 teklif). Her ürün için mevcut fiyat ve flaş fiyatlarında gerçek birim kâr; aynı fiyatlı günler tek seçenekte ("2 Ara, 3 Ara").
- Flaş komisyonu dosyada yoktur: ürünün komisyon tarifesi aralığından (Trendyol ekranındaki oranla aynı: Premium Taş Tozu 216,82 TL → %10,1), tarife yoksa dosyadaki mevcut komisyondan. Geçerlilik: tekliflerin en erken başlangıcı – en geç bitişi.

## [0.7.2] — 2026-12-01 · Avantajlı Ürün Etiketi analizi
- **Promosyon Kârlılığı → Avantajlı Ürün Etiketi** sekmesi: Trendyol "Avantajlı Ürün Etiketleri" Excel'i (sayfa "YıldızlıÜrünEtiketleri", 22 sütun; HİKWO 01.12.2026 dışa aktarımıyla doğrulandı) yüklenir. Her ürün için etiketsiz mevcut fiyat ve Avantaj ★ / Çok Avantaj ★★ / Süper Avantaj ★★★ fiyatlarında gerçek birim kâr.
- Bu Excel'de komisyon yoktur: yıldız fiyatının komisyonu aynı ürünün yüklenmiş Ürün Komisyon Tarifesi'ndeki aralıktan bulunur (Trendyol ekranındaki oranlarla aynı). Tarifesi olmayan üründe güncel komisyonun değişmediği varsayılır ve "güncel komisyon" diye etiketlenir.
- Tek yükleme ucu `POST /promotions/import`: dosya türü başlıklardan tanınır. Analiz: `GET /promotions/analysis?kind=commission_tariff|advantage_label`.

## [0.7.1] — 2026-12-01 · Tarife geçerlilik süresi ve uyarısı
- Komisyon tarifesi Excel'indeki dönem metninden ("29 Kasım 08.00-3 Aralık 07.59") geçerlilik aralığı çıkarılır (yıl geçişi dahil). Promosyon Kârlılığı ekranında "Tarife geçerli: …" ya da süresi dolduysa uyarı bandı gösterilir.
- **Yeni uyarı kuralı `promo_tariff_expired`:** mağazanın son yüklenen tarifesinin dönemi bitince "yenisini yükleyin" uyarısı (Bildirimler, Genel Bakış öncelikli aksiyonlar); yeni tarife yüklenince kendiliğinden çözülür. Uyarı ayarlarından kapatılabilir.
- Veritabanı: Promotions/002 (`promo_imports.valid_from`, `valid_until`).

## [0.7.0] — 2026-12-01 · Promosyon kârlılığı: Ürün Komisyon Tarifesi
- **Yeni ekran: Promosyon Kârlılığı** (Finans menüsü). Trendyol "Promosyon & Fiyat → Ürün Komisyon Tarifeleri" Excel'i yüklenir; her ürünün 4 fiyat aralığında (komisyona esas fiyat + komisyon oranı) gerçek birim kâr ve marj hesaplanır: KDV hariç satış − komisyon − kargo (fiyata göre barem aralığı + ürünün paket desisi; gerçek faturalardan, yoksa tarifeden, yoksa kuraldan) − hizmet bedeli − ambalaj − ürün maliyeti.
- Mevcut aralık, birim kârı en yüksek aralık, hedef marjın altındaki seçenekler ve yaklaşık girilecek TSF (mevcut promosyon oranıyla) gösterilir. Maliyeti eksik ya da eşleşmeyen üründe kâr gösterilmez.
- Dosya yapısı HİKWO'nun 01.12.2026 dışa aktarımıyla doğrulandı (38 sütun; 3 ve 4 günlük dönem blokları). Yalnız analiz: Trendyol'a hiçbir şey gönderilmez.
- Veritabanı: Promotions/001 (`promo_imports`, `promo_tariff_items`).

## [0.6.1] — 2026-12-01 · Şelale oranları
- Desi kontrolü: siparişteki desinin paket hacim desisi olduğu (HİKWO çok adetli siparişlerinde sipariş desisi = fatura desisi) ve kargonun hacim/ağırlıktan büyük olanı faturaladığı notu eklendi.
- "Satıştan kâra" şelalesinde maliyeti eksik sipariş varken gider ve kâr adımlarının oranı toplam satışa değil **hesaplanan net satışa** göre gösterilir (HİKWO: kâr "satışın %2,9" görünüyordu; doğru marj %6,4).

## [0.6.0] — 2026-12-01 · Desi kontrolü ve satıştan kâra şelalesi
- **Yeni: Desi kontrolü** (Hakedişler → Desi kontrolü): Trendyol kargo faturasında siparişteki desiden (`cargoDeci`) yüksek faturalanan gönderiler. Her gönderi için beklenen tutar (aynı kargo firması + barem aralığı + desideki son 90 gün gerçek faturalarda en sık tutar; yoksa Trendyol tarifesi) ve tahmini fazla ödeme; ürün bazında tekrar eden farklar. Sonuç itiraz adayıdır, kesin hata olarak sunulmaz.
- **Yeni: Genel Bakış'ta "Satıştan kâra" şelalesi**: satış (KDV dahil) → KDV → net satış → maliyeti eksik siparişler → ürün maliyeti, komisyon, kargo, hizmet bedeli, ambalaj, iade, reklam, diğer → katkı kârı → genel giderler → faaliyet kârı. Her adım satışa oranla; zarar durumunda eksi bölge gösterilir. Telefonda etiket üstte, çubuk altta.
- Kargo tahmini mantığı `CargoEstimator` sınıfına taşındı (kâr motoru ve desi kontrolü aynı kuralı kullanır).

## [0.5.14] — 2026-12-01 · Sipariş detayında pazaryeri karşılaştırması
- Sipariş detayına KDV dahil "Pazaryeri ekranıyla karşılaştırma" bloğu: satış (indirim sonrası) − komisyon = komisyon sonrası tutar (Trendyol "Net Tutar") − kargo, hizmet bedeli ve diğer kesintiler = beklenen hakediş (Trendyol "Net Sipariş Tutarı"). Komisyon gerçek komisyon hareketlerinden, yoksa tahminden (etiketli). Kâr hesabı KDV hariç kalır; blok yalnız karşılaştırma içindir.

## [0.5.13] — 2026-12-01 · Kargo tahmini: en sık gerçek tutar
- Faturası gelmemiş siparişte kargo tahmini aynı kargo firması + aynı barem aralığı + **aynı desi** gönderilerin son 90 gün gerçek faturalarında **en sık görülen** tutardır (yoksa yalnız aynı barem aralığı). 0.5.12 ortalama alıyor ve desileri karıştırıyordu: HİKWO 200–349,99 TL / 5 desi PTT'de 150 gönderinin çoğu 90,49 (barem), bir kısmı 132,73 (tam tarife); 10–20 desi gönderiler ortalamayı 115,93'e çıkarıyordu. Sipariş 11867290381 için Trendyol 90,49.

## [0.5.12] — 2026-12-01 · Faturası gelmemiş siparişte kargo tahmini (desi + barem)
- Kargo faturası henüz kesilmemiş Trendyol siparişinde sabit kural (ör. 75 TL) yerine sırasıyla: (1) KDV hariç paket tutarı 350 TL altındaysa **aynı barem aralığındaki**, üstündeyse **aynı desideki** aynı kargo firmasıyla gönderilmiş paketlerin son 90 gün gerçek kargo ortalaması (≥5 örnek); (2) aynı ürün + adet ortalaması; (3) Trendyol tarifesi + %20 KDV; (4) mağaza kuralı. Fatura gelince her zaman gerçek tutar geçerlidir. Tahminin kaynağı hesap izinde yazar.
- Sipariş desisi (`cargoDeci`) ve kargo faturası kalem desisi kaydedilir; mevcut kayıtlar ham veriden doldurulur (migration Stores/002).
- Trendyol tarifesi (`TrendyolCargoTariff`): 5 Ekim 2026 KDV hariç fiyat listesinin PTT sütunu (0–53 desi) ve Barem Destek Tablo 2 (10 Ağustos 2026). Kaynak: satıcının paylaştığı Trendyol dokümanları; diğer kargo firmaları ve Tablo 1 henüz eklenmedi.

## [0.5.11] — 2026-12-01 · Beklenen hakediş
- **Profit Engine PE-1.3.0:** hakediş hareketleri gelmiş siparişte henüz kesilmemiş kesintilerin (kargo, hizmet bedeli, iade kargosu) tahmini de beklenen hakedişten düşülür (`expected_payout_basis = partial`). Önceden yalnız gerçekleşen hareketler toplanıyordu ve ödeme olduğundan büyük görünüyordu (sipariş 11867290381: 205,25 yerine Trendyol 101,57).

## [0.5.10] — 2026-12-01 · Trendyol satır fiyat alanları (ham veriyle kesinleşti)
- **Kritik düzeltme:** `amount`/`lineGrossAmount` = birim LİSTE fiyatı; `price`/`lineUnitPrice` = birim İNDİRİMLİ fiyat; `lineSellerDiscount` = birim indirim (kupon dahil). 0.5.6 `price`'ı esas aldığı için indirim iki kez düşülüyordu. Doğrulama: sipariş 11867290381 (Trendyol paneli 274,00 − 23,70 = 250,30).
- **Profit Engine PE-1.2.0:** satış hakedişi geliri yalnız kalemden DÜŞÜKSE uygulanır (kalemde görünmeyen ek satıcı kesintisi). Yüksekse (kupon hakedişe henüz düşmemiş) kalem geliri korunur, `settlement_revenue_pending` işareti konur.

## [0.5.9] — 2026-12-01 · Sipariş bazında gerçek kargo (Trendyol kargo faturası kalemleri)
- **Yeni:** Trendyol kargo faturaları (`/cargo-invoice/{fatura}/items`, HİKWO staging'den doğrulandı) sipariş bazında gerçek kargo / iade kargo hareketlerine ayrılır. Faturası gelen siparişte kargo tahmini yerine gerçek tutar kullanılır. Her senkronda otomatik; elle: `bin/expand-cargo.php`.
- Kargo faturası toplamı bilgi amaçlı kaydedilir (kargo iki kez sayılmaz). Kalemlerin KDV durumu fatura toplamıyla karşılaştırılarak doğrulanır; uymazsa inceleme.
- **Düzeltme:** "E-ticaret Stopajı" etiketi stopaj olarak tanınır (0.5.8'in yeniden sınıflandırması bunu "diğer kesinti" yapıyordu). "Tahsilat Fişi" incelemeye düşer.

## [0.5.8] — 2026-12-01 · Trendyol kesinti faturası türleri
- **Düzeltme:** kesinti faturaları açıklama metnine göre değil Trendyol'un tür etiketine göre sınıflanır. Önceden "Platform Hizmet Bedeli" ve "Yanlış Ürün Faturası" kargo sayılıyordu.
- **Yeni tür INFO (bilgi amaçlı):** "Komisyon Faturası" (komisyon zaten her satıştan düşülür; kâra eklense iki kez sayılırdı) ve "Virman Ödemesi" kâra ve hakediş hesaplarına girmez.
- Ceza / tazmin türleri: Termin Gecikme Bedeli, Eksik / Yanlış / Kusurlu Ürün Faturası, Tedarik Edememe.
- `bin/reclassify-finance.php`: kayıtlı hareketleri API'ye gitmeden yeni kurallarla yeniden sınıflar.
- Kargo keşif komutu: 400 hata metnini ve parametre denemelerini gösterir.

## [0.5.7] — 2026-12-01 · Finans–sipariş eşleşmesi ve yeniden işleme
- **Kritik düzeltme:** HİKWO verisinde 8.608 satış hareketinden yalnız 6'sı siparişine bağlıydı (1.512 sipariş numarası iki tarafta ortak olduğu halde). Her senkron sonunda bağlanmamış hareketler toplu olarak yeniden eşleştirilir (tek paket: sipariş no; çok paket: barkod). Eşleşen siparişlerin kârı yeniden hesaplanır.
- `bin/reprocess-orders.php`: kayıtlı siparişleri saklanan ham Trendyol verisinden güncel kurallarla yeniden işler (0.5.6 birim fiyat/indirim düzeltmesi eski siparişlere uygulanır, ürün satış fiyatları düzelir).
- Ürünler ekranı: maliyeti eksik satırı olan ürünün kârı ve marjı "—" gösterilir (önceden kısmi kâr ya da 0,00 görünüyordu).

## [0.5.6] — 2026-12-01 · Çok adetli Trendyol siparişleri
- **Kritik düzeltme:** Trendyol satırındaki `amount` ve indirim BİRİM başınadır (HİKWO sipariş 11892951781, Trendyol paneliyle karşılaştırıldı: 3 × 349,00; 3 × 57,33 indirim; net 717,52). Önceki sürüm fiyatı adede bölüyor, indirimi tek sayıyordu → çok adetli siparişlerde ciro ve kâr hatalıydı.
- Güncellemeler artık tüm siparişleri motorun güncel sürümüyle yeniden hesaba alır (`bin/recalc-all.php`).
- `bin/probe-trendyol-cargo.php`: gerçek kargo bedellerinin Trendyol'da nerede geldiğini keşfeden salt-okunur komut (resmî doküman bu ortamdan erişilemedi).

## [0.5.5] — 2026-12-01 · HİKWO gerçek Trendyol verisiyle bulunan düzeltmeler
- **Kritik düzeltme:** Trendyol finans yanıtında işlem türü Türkçe etiketle geliyor ("Satış", "İndirim", "Kupon"). Tanınmadığı için satış hakedişi "diğer alacak" sayılıp kârı şişiriyordu (ör. sipariş 11867858679: %94 marj). Sınıflandırma artık sorgulanan türe göre; Türkçe etiketler yedek eşlemede. Satış satırındaki gerçek komisyon da artık okunuyor.
- **Güvenlik ağı:** sınıflandırılamamış ve incelenmemiş alacak kârı artırmaz (`unclassified_credit_excluded`).
- **Profit Engine PE-1.1.0:** satış hakedişi geldiyse satıcı geliri hakediştir (Trendyol satıcı kuponunu kalemde değil hakedişte gösteriyor). Fark %30'u aşarsa otomatik uygulanmaz, incelemeye düşer.
- Super Admin abonelik formu: durum, deneme bitişi, zorunlu gerekçe ve alan hataları.
- `bin/resync-finance.php`: yanlış sınıflandırılmış finans hareketlerini silip yeniden çeker.

## [0.5.4] — 2026-12-01 · Staging (HİKWO pilotu) düzeltmeleri
- Düzeltildi: "Eksik maliyetler" listesinden maliyet girilemiyordu (ürün kimliği alan adı uyumsuzluğu).
- Düzeltildi: iç içe pencerelerden sonra sayfa kaydırması kilitli kalıyordu.
- Eklendi: maliyet penceresinde "Önceki maliyet hatalıydı — tüm geçmiş siparişlere uygula" (gerekçeli, kayıtlı düzeltme).
- Düzeltildi: "tüm geçmiş" düzeltmesi, kendisinden önce girilmiş dönem ortası maliyet kayıtlarını da kapsıyor; maliyet seçimi tek kurala bağlandı.
- Eklendi: `bin/install.php` (sunucu kurulum sihirbazı), `bin/update.sh` (veri ve yapılandırmayı koruyan güncelleme), `bin/build-release.sh`.
- Sunucu: worker dosya kilidi, eski MySQL için SKIP LOCKED yedek yolu, suPHP uyumlu paket izinleri.

## [0.5.0] — 2026-11-30 · Ticari MVP adayı (V0.1–V0.5 birleşik)
Fazlar paralel geliştirildi; tek sürüm olarak birleştirildi. Ayrıntılı rapor: `docs/releases/v0.5.0.md`.

### Eklendi
- **Foundation (0.1)**: modüler monolit çekirdeği, firma başına veritabanı, güvenlik hattı (hız sınırı, oturum, üyelik doğrulamalı firma, CSRF, RBAC, paket özelliği, abonelik yazma kilidi), libsodium şifreleme, log temizleme, denetim kaydı, iş kuyruğu, outbox, e-posta kuyruğu + SMTP, migration ve özellik bayrakları.
- **Marketplace (0.2)**: adaptör mimarisi, Trendyol ve Hepsiburada adaptörleri, ingest (ham veri saklama, mükerrer önleme), 30 dk senkronizasyon, manuel senkron, Excel/CSV aktarımı (6 veri türü).
- **Profit Engine (0.3)**: PE-1.0.0, tarihsel maliyet, iade/iptal, reklam dağıtımı, durumlar, iz; maliyet merkezi.
- **Dashboard & Analytics (0.4)**: genel bakış, sipariş analizi, 20 rapor + CSV/XLSX/PDF, fiyatlandırma motoru, genel giderler, uyarılar, hakediş ve mutabakat.
- **Commercial SaaS (0.5)**: 4 paket + 14 gün deneme, manuel havale + admin onayı, PayTR (tek seferlik dönem ödemesi), kuponlar, paket değişikliği/iptal, Super Admin, destek, KVKK dışa aktarma/silme, demo modu, onboarding, KOBIFIX360 entegrasyon API'si (HMAC + SSO), yedekleme/geri yükleme, satış sitesi + hukuki taslaklar, React paneli.

### Veritabanı
Platform: 001_core, Billing 001/002, Data 001, Integration 001. Firma: Platform/Stores/Catalog/Orders/Finance/ProfitEngine/Expenses/Alerts 001, Imports 001, Settlements 001.
