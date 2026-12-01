# PROFIT360 — Test raporu

## V0.8.2 — Veri bütünlüğü (2026-12-02, yerel)
| Test | Sonuç |
|---|---|
| `vendor/bin/phpunit` | ✅ 159 test, 2.889 doğrulama (yeni: OrderDedupTest, CoverageTest, eksik maliyet şablonu gidiş-dönüş, promosyon ürün ekleme) |
| e2e taraması | ✅ 48 ekran, SORUN YOK |
| Mükerrer önleme | ✅ Excel'de API'deki sipariş atlanır; aynı dosya tekrar → kopya yok; API sonradan gelince aktarılan kayıt kalkar, finans hareketi API siparişine bağlanır |
| Eşleşmemiş finans analizi | ✅ 5 nedenin hepsi geçici test hareketleriyle doğrulandı (sonra silindi) |
| Eksik maliyet şablonu | ✅ indir → doldur → içe aktar: 2 maliyet, 0 hata; maliyet tüm geçmişe (2000-01-01), siparişler yeniden hesaplandı |
| Veri kapsama | ✅ %28,57 kritik senaryo, neden kırılımı ve yönlendirmeler; demo %91,6 iyi (görsel: masaüstü + 390 px) |

## V0.8.1 — Staging stabilizasyonu (2026-12-02, yerel ortam: PHP 8.3.6, MariaDB 10.11, Chromium)
| Test | Sonuç | Not |
|---|---|---|
| `vendor/bin/phpunit` | ✅ 156 test, 2.841 doğrulama | yeni: JobRegistryTest (20 iş türü ↔ işleyici), MaintenanceFlagTest |
| e2e taraması (`tests/e2e-smoke.js`) | ✅ 48 ekran, 0 JS hatası, 0 başarısız API, 0 boş ekran | 21 rapor, promosyon 3 sekme, buybox, hakediş 6 sekme |
| Telefon genişliği (390 px) | ✅ 8 ekranda yatay taşma yok | dashboard, siparişler, promosyon, buybox, desi, iade zarar, fiyatlandırma, maliyet |
| Süper Yönetici ekranları | ✅ 13 ekran sorunsuz | |
| Sunucu günlüğü (tarama sırasında) | ✅ PHP uyarı/hata yok | günlükteki hata kayıtları test setinin bilinçli olumsuz senaryoları |
| Güncelleme tatbikatı 0.6.0 → 0.8.1-rc3 (`tests/release/rehearse-update.sh`) | ✅ 20/20 kontrol | güncelleme, kod geri dönüşü (veri korunur), ileri dönüş, kod+DB geri dönüşü (yedek sonrası veri silinir, yeni tablolar kalmaz), yeniden güncelleme |
| Yedek alınamazsa | ✅ güncelleme durur, hiçbir şey değişmez | sahte `mysqldump` hatasıyla |
| Migration hatası | ✅ kod otomatik eski sürüme döner, bakım açık kalır, DB geri dönüş komutu yazılır | bozuk migration enjekte edildi |
| Tatbikatta bulunup düzeltilen | 2 hata | (1) DB geri dönüşünde sonraki sürümün tabloları kalıyordu → yeniden güncelleme `ADD COLUMN` ile düşerdi; (2) ön kontrol paket klasörünü değiştiriyordu → aynı paketle ikinci deneme “paket bozuk” derdi |
| Gözlem | ! | Yerelde bir kez worker çalıştığı halde 21 saatlik 7 iş kuyrukta kaldı; tekrar edilemedi (elle ve ikinci çalıştırmada işlendi). `doctor` 15 dakikadan eski bekleyen işi uyarı olarak raporlar; staging'de izlenecek. |
| **Sunucuda (staging) yapılmadı** | ⏳ | kurulu sürüm, güncelleme, buybox gerçek API, promosyon ekranları — `docs/STAGING_ACCEPTANCE_0.8.1.md` adımlarıyla kullanıcı çalıştıracak |


**Tarih:** 2026-11-30 · **Sürüm:** 0.5.0 (ticari MVP adayı) · **Ortam:** PHP 8.3.6, MariaDB 10.11 (yerel), Chromium (Playwright)

## 1. Otomatik testler
`vendor/bin/phpunit` → **OK — 138 test, 2.649 doğrulama, 0 hata** (≈45 sn). Birim: 37 test / 238 doğrulama.

| Alan | Kapsam |
|---|---|
| Finansal hesap (birim) | Money (ayrıştırma, KDV ayrımı kayıpsız, yarım-yukarı, kuruş korunumlu dağıtım, taşma), Profit Engine (gerçek hakediş → mutabakat; eksik maliyet ≠ 0; kural tahmini; kısmi iade + yeniden satılamaz; yeniden satılabilir iade; tam iptal; stopaj gider değil; ödeme farkı işareti; gelir uyuşmazlığı; pazaryeri indirimi; sınıflandırılamayan kesinti; çok kalemde kuruş kaybı yok; deterministik/sürümlü; toplamda eksik verili hariç), Pricing Engine (başabaş = 0 kâr, hedef marj, yuvarlama, imkânsız marj, simülasyon). **Beklenen değerler elle hesaplandı.** |
| Kâr kalıcılığı | Tarihsel maliyet değişmezliği, aynı girdide yeni sürüm yazılmaması, gerekçeli geçmişe dönük düzeltme, gerçek hareketle kesinleşme, reklam dağıtımı, özet tablo |
| Güvenlik | Firma başına DB; **tenant izolasyonu** (başka firmaya geçiş 403, oturum firma kimliği elle değiştirildiğinde 409, kimlikler başka firmada 404); CSRF (eksik/yanlış 419); kimliksiz 401; 5 hatalı girişte kilit; kullanıcı var/yok sızdırmayan hata; zayıf şifre; RBAC (izleyici yazamaz); **paket limitleri backend'de** (kullanıcı, mağaza, sipariş, özellik 402); süresi dolan abonelik salt okunur; sırların şifreli saklanması ve loglardan temizlenmesi; HMAC tekrar oynatma/eski zaman damgası; super admin olmayan 403; admin firma finansını erişim izni olmadan göremez |
| Pazaryeri | Trendyol/Hepsiburada eşleme (fixture), yeniden senkronda mükerrer yok, bilinmeyen hareket → inceleme, sipariş limiti durdurma, kimlik bilgisi API'de/logda yok, manuel iade düzeltmesi korunur, içe aktarma akışı |
| Alan modülleri | Maliyet kuralları ve izinleri, yüzde güncelleme, sipariş toplamları, renk kovaları, fiyat API dönüşümleri, uyarı tekilleştirme/çözme, içe aktarma işleyicileri |
| Analitik | KPI matematiği (faaliyet kârı + dağıtılamayan reklam), önceki dönem, 20 raporun hepsi 200 ve satır toplamı = toplam, START'ta gelişmiş rapor 402, CSV/XLSX/PDF, asenkron dışa aktarma + süre dolumu, hakediş eşleştirme |
| Ticari | Manuel ödeme onayıyla aktivasyon, **PayTR test ödemesi asla aktive etmez**, hatalı imza red, tekrarlı bildirim idempotent, kupon limitleri, dönem sonu düşürme, demo izolasyonu, KVKK silme ad doğrulaması, yedek/geri yükleme |
| Entegrasyon | İmzalı KOBIFIX360 toplu verisi → gerçek ürün/maliyet işleyicileri → firma DB (uçtan uca) |
| Satış sitesi | Tüm sayfalar, canlı fiyatlar, iletişim formu CSRF/honeypot, sitemap, TASLAK bandı, sahte iddia koruması |

## 2. Uçtan uca tarayıcı testi (`tests/e2e-smoke.js`)
Kayıt → demo firması → 20 ekran + sipariş detayı, 1440 px. **0 JS hatası, 0 başarısız API çağrısı.** Ekran görüntüleri: `docs/screenshots/app/`, `frontend/screenshots/`, `docs/screenshots/site/`.
Sipariş detayı elle doğrulandı (DEMO-HB-100774): 250,90 ₺ (KDV %10) → net 228,09; komisyon %18,5 → 46,42 dahil / 38,68 hariç; kargo 52,90 → 44,08; maliyet 96,29; ambalaj 3,50 → **katkı kârı 45,54 ₺ (%20,0)**; beklenen hakediş 151,58 ₺. Motor çıktısıyla birebir.
Entegrasyonda bulunup düzeltilen hata: sipariş detayı tutarları iç içe döndüğü için panelde "—" görünüyordu (düzeltildi).

## 3. Performans (demo verisi, ~780 sipariş, yerel)
dashboard/summary 33 ms · orders 23 ms · period_comparison 17 ms · settlements 13 ms · diğer raporlar < 10 ms.
**Yapılmadı:** BUSINESS ölçeği (20.000 sipariş/ay × 12 ay) yük testi — staging'de yapılacak.

## 4. Güvenlik kontrolleri (statik)
SQL: tüm sorgular hazırlanmış ifade; dinamik WHERE parçaları sabit metin + beyaz listeli sütun adları (Admin modülü tarandı). XSS: React varsayılan kaçışı; pazarlama şablonları `e()` ile; CSP (panel ve site) satır içi betik yok. CSV formül enjeksiyonu engellenir. XLSX okuyucu XXE'ye kapalı. Yükleme: yalnız xlsx/csv, 20 MB, rastgele ad, web kökü dışında.
Bağımlılık taraması: `composer audit` (üretim bağımlılığı yok) temiz; `npm audit` 3 yüksek bulgu → `npm audit fix` ile react-router 6.30.6'ya yükseltilerek giderildi (e2e yeniden yeşil). Kalan 2 orta seviye bulgu react-router 7'ye majör geçiş gerektiriyor → V0.9.0 işi.
**Yapılmadı:** harici sızma testi — yayın öncesi zorunlu.

## 5. Gerçek veriyle yapılmayanlar (V1.0.0 öncesi zorunlu)
- Gerçek Trendyol/Hepsiburada API bağlantısı (resmî dokümanlar bu ortamın ağından erişilemedi; eşleme KOBIFIX360 üretim kodundaki alanlarla sınırlı). 13 eşleme varsayımı: `docs/MARKETPLACE_MAPPING.md`.
- HİKWO faturalarıyla komisyon/kargo KDV dahil varsayımının doğrulanması; ≥30 siparişin elle örneklenmesi.
- PayTR canlı/sandbox ödemesi (yalnız simüle edilmiş yanıtlarla test edildi).
- Staging kurulumu ve geri yükleme tatbikatı.
