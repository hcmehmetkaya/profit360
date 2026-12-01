# PROFIT360 — Yol haritası

Fazlar takvimle değil **kabul kriterleriyle** yönetilir. Trendyol odaklı ticari MVP, ikinci pazaryeri ya da gelişmiş raporlar gecikse de engellenmez; satış sitesinde yalnız gerçekten kullanılabilir özellikler duyurulur.

| Sürüm | İçerik | Kabul kriteri |
|---|---|---|
| **V0.1.0 Foundation Core** | Çekirdek, firma başına DB, kimlik, RBAC, CSRF, hız sınırı, denetim, kuyruk, outbox, paket hakları, Profit/Pricing Engine + testler | Güvenlik ve finans testleri yeşil |
| **V0.2.0 Marketplace Integration** | Adaptör mimarisi, Trendyol + Hepsiburada adaptörleri, ingest, senkronizasyon, Excel/CSV aktarımı | Fixture testleri yeşil; **gerçek mağaza ile doğrulama** (HİKWO) |
| **V0.3.0 Profit Engine** | Maliyet merkezi (tarihsel), sipariş/ürün kârlılığı, iade/iptal, reklam dağıtımı | Finansal doğrulama testleri + gerçek siparişlerde elle örnekleme (en az 30 sipariş) |
| **V0.4.0 Dashboard & Analytics** | Dashboard, sipariş ekranı, 20 rapor, fiyatlandırma, genel giderler, uyarılar, hakediş | Rapor toplamları = satır toplamları; dışa aktarma |
| **V0.5.0 Commercial SaaS** | Abonelik, manuel ödeme + onay, PayTR, kupon, Super Admin, satış sitesi, onboarding, demo | Uçtan uca: kayıt → deneme → ödeme → aktivasyon |
| **V0.9.0 Release Candidate** | Staging kurulumu, HİKWO gerçek veri pilotu, güvenlik ve performans testleri, yedek/geri yükleme testi | TİCARİ YAYIN KABUL KRİTERLERİ'nin hepsi (PROJECT_STATUS) |
| **V1.0.0 Commercial Release** | Canlıya geçiş | Kabul raporu imzalı |

## V1.0.0 Commercial Release sprinti (02.12.2026'dan itibaren — yeni özellik geliştirme durduruldu)
| Sürüm | Faz | Kabul |
|---|---|---|
| 0.8.1 | Staging stabilizasyonu: güvenli güncelleme/geri dönüş, sağlık raporu, hata taraması, buybox ve promosyon sunucu doğrulaması | `RELEASE_CHECKLIST.md` Faz 1 |
| 0.8.2 | Veri bütünlüğü: eşleşmemiş finans hareketleri, eski sipariş aktarımı, eksik maliyet şablonu, veri kapsama oranı | Faz 2 |
| 0.9.0 | Finansal kabul: ≥30 gerçek Trendyol siparişi kuruş bazında | Faz 3 + Finansal Doğrulama Raporu |
| 0.9.1 | Ticari hazırlık: uçtan uca müşteri yolculuğu, PayTR sandbox (ya da yalnız havale) | Faz 4 + Ticari Yayın Hazırlık Raporu |
| 0.9.9 | Güvenlik ve RC: izolasyon/IDOR/enjeksiyon testleri, bağımlılık ve sır taraması, geri yükleme tatbikatı, **harici sızma testi** | Faz 6 + Güvenlik Raporu |
| 1.0.0 | profit360.app canlı kurulum (açık onayla) | GO/NO-GO Raporu |

**V1.0.0 sonrasına ertelenenler:** Amazon ve n11, PROFIT AI, Chrome eklentisi, gelişmiş nakit akışı, yeni pazaryeri adaptörleri, gelişmiş kampanya otomasyonları, canlı performans karşılaştırmaları (Plus komisyon tarifesi ve kampanya kârlılığı da). Mevcut kullanıcıların finansal doğruluğunu etkileyen hatalar ertelenmez.

## KOBIFIX360 bağlantısı — zorunlu gereksinim
- **Ürün maliyetleri KOBIFIX360'tan otomatik gelmeli** (ilk tam aktarım + değişince otomatik; barkod/SKU eşleştirme; elle girilen maliyetle çakışma kuralı). Ayrıntı ve kabul kriteri: `docs/INTEGRATION_KOBIFIX360.md` §7.1. PROFIT360 alıcı ucu hazır; KOBIFIX360 tarafı açık onayla yapılacak.

## Sonraki sürümler (MVP dışı)
- **1.1**: Amazon Türkiye, n11 adaptörleri; pazaryerine otomatik fiyat gönderme (fiyatlandırma motorundan); iyzico tekrarlayan ödeme (doğrulandıktan sonra)
- **1.2**: Pazarama, ÇiçekSepeti, ikas, IdeaSoft, Ticimax; reklam API entegrasyonları (Trendyol reklam, Google/Meta)
- **1.3**: WooCommerce, Shopify, Amazon Global; çoklu para birimi (kur farkı)
- **1.4**: PROFIT AI — `alerts.source = 'ai'` genişleme noktası üzerinden öneriler, doğal dil soru-cevap (deterministik kurallar korunur)
- **1.5**: KOBIFIX360 çift yönlü olay akışı (stok; maliyet aktarımı yukarıdaki zorunlu gereksinimle daha önce), mobil uygulama, çoklu dil (EN)
- cPanel UAPI ile veritabanı oluşturma (paylaşımlı hosting için; KOBIFIX360 `platform.php` provisioning'i örnek alınarak)
