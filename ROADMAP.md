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

## KOBIFIX360 bağlantısı — zorunlu gereksinim
- **Ürün maliyetleri KOBIFIX360'tan otomatik gelmeli** (ilk tam aktarım + değişince otomatik; barkod/SKU eşleştirme; elle girilen maliyetle çakışma kuralı). Ayrıntı ve kabul kriteri: `docs/INTEGRATION_KOBIFIX360.md` §7.1. PROFIT360 alıcı ucu hazır; KOBIFIX360 tarafı açık onayla yapılacak.

## Sonraki sürümler (MVP dışı)
- **1.1**: Amazon Türkiye, n11 adaptörleri; pazaryerine otomatik fiyat gönderme (fiyatlandırma motorundan); iyzico tekrarlayan ödeme (doğrulandıktan sonra)
- **1.2**: Pazarama, ÇiçekSepeti, ikas, IdeaSoft, Ticimax; reklam API entegrasyonları (Trendyol reklam, Google/Meta)
- **1.3**: WooCommerce, Shopify, Amazon Global; çoklu para birimi (kur farkı)
- **1.4**: PROFIT AI — `alerts.source = 'ai'` genişleme noktası üzerinden öneriler, doğal dil soru-cevap (deterministik kurallar korunur)
- **1.5**: KOBIFIX360 çift yönlü olay akışı (stok; maliyet aktarımı yukarıdaki zorunlu gereksinimle daha önce), mobil uygulama, çoklu dil (EN)
- cPanel UAPI ile veritabanı oluşturma (paylaşımlı hosting için; KOBIFIX360 `platform.php` provisioning'i örnek alınarak)
