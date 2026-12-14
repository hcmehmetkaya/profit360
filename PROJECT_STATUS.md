# PROFIT360 — Proje durumu

**Güncelleme:** 2026-12-02 · **Sürüm (kod):** 0.8.3-staging · **Staging'de teyitli:** 0.8.1.1 · **Sonraki:** V0.9.0 Release Candidate

> Güncel özet rapor: `docs/reports/PROFIT360_Proje_Raporu_2026-12-02.pdf` (sürüm geçmişi, HİKWO bulguları, kabul durumu, sonraki aşama).

## V1.0.0 COMMERCIAL RELEASE SPRINTİ (başlangıç 02.12.2026)
Kural: yeni modül yok; mimari değişmez; finansal doğruluk korunur; canlı sunucu/ödeme/geri dönüşsüz işlemler açık onayla. Kontrol listesi: `RELEASE_CHECKLIST.md`.

| Faz | Sürüm | Durum |
|---|---|---|
| 1 Staging stabilizasyonu | 0.8.1 / 0.8.1.1 | ✅ KABUL — staging'de 0.8.1.1, rapor `docs/reports/SERVER_ACCEPTANCE_0.8.1.md` |
| 2 Veri bütünlüğü | 0.8.2 | ◐ kod tamam (paket hazır) · ⏳ sunucu: analiz çıktısı, Trendyol sipariş Excel örneği, eksik maliyet girişi |
| 3 Finansal kabul (≥30 sipariş) | 0.9.0 | — |
| 4 Ticari hazırlık | 0.9.1 | — |
| 5 KOBIFIX360 maliyet sözleşmesi | — | — |
| 6 Güvenlik ve RC | 0.9.9 | — |
| 7 Ticari yayın | 1.0.0 | — |

**Güncelleme yöntemi (14.12.2026, kullanıcı kararı):** KOBIFIX360/HİKWO gibi **panelden** (Süper Yönetici → Sistem güncellemesi, 0.8.3+). 0.8.3 staging'e bir kez terminalden kurulur; sonraki her sürüm için `profit360-guncelleme-<sürüm>.zip` gönderilir.

### ▶ OTURUM KESİLİRSE BURADAN DEVAM
1. 0.8.2 kurulumu + `php bin/analyze-unmatched-finance.php hikwo --samples` çıktısı → `docs/reports/DATA_INTEGRITY_0.8.2.md`.
2. Trendyol sipariş Excel örneği gelince: sütunları `OrdersImportHandler` eş anlamlılarına ekle (gerekirse), önizleme ile doğrula, eski siparişleri aktar → analiz komutunu tekrar çalıştır (eşleşmeyen sayısı düşmeli).
3. HİKWO eksik maliyetler (şablon) girildikten sonra kapsama oranı ölçülür → Faz 3 (≥30 sipariş finansal kabul) başlar.
3. Sonra: Trendyol sipariş Excel'i aktarımı + önizleme + mükerrer önleme → yeniden eşleştirme → eşleşmeyenler raporu → eksik maliyet şablonu → dashboard veri kapsama kartı.

## Oturum kesilirse buradan devam (geliştirme ortamı kurulumu)
1. `cd /home/user/profit360 && git log --oneline | head` — tüm iş akışları `main`'e birleştirildi.
2. Yerel ortam: MariaDB (`mkdir -p /run/mysqld && chown mysql /run/mysqld && mysqld_safe &`, kullanıcı `p360/p360dev`), `composer install`, `cp config/config.example.php config/config.php` (geliştirme değerleri), `php bin/migrate.php`, `cd frontend && npm ci && npm run build`.
3. Çalıştır: `php -S 127.0.0.1:8090 -t public public/index.php` → `/` satış sitesi, `/app` panel. Kuyruk: `php bin/worker.php 30`.
4. Test: `vendor/bin/phpunit` (138 yeşil), tarayıcı: `node tests/e2e-smoke.js <çıktı-klasörü>` (sunucu açıkken).
5. Sıradaki iş: aşağıdaki "Açık işler" listesinin ilk maddesi.

## Ticari yayın kabul kriterleri (V1.0.0)
| Kriter | Durum | Kanıt / eksik |
|---|---|---|
| Kullanıcı kayıt olabiliyor | ✅ | SecurityTest, e2e |
| Firma oluşturabiliyor | ✅ | ayrı DB + deneme |
| En az bir pazaryerini **gerçek API** üzerinden bağlayabiliyor | ✅ | HİKWO Trendyol, staging.profit360.app |
| Gerçek siparişlerini aktarabiliyor | ✅ | HİKWO siparişleri, finans hareketleri, kargo faturaları |
| Ürün maliyetlerini girebiliyor | ✅ | manuel, toplu, Excel, tarihsel |
| Sipariş kârlılığını hesaplayabiliyor | ✅ (motor) / ◐ (gerçek veri) | 11867290381 vb. Trendyol paneliyle birebir; ≥30 siparişlik resmî örnekleme bekliyor |
| Ürün kârlılığını görüntüleyebiliyor | ✅ | rapor + ürün ekranı |
| Finansal rapor alabiliyor | ✅ | 21 rapor, CSV/XLSX/PDF |
| Abonelik satın alabiliyor / doğrulanmış manuel ödemeyle aktive | ✅ manuel / ⚠️ PayTR | PayTR sandbox ödemesi bekliyor |
| Paket limitleri uygulanıyor | ✅ | backend testleri (402) |
| Super Admin ile müşteriler yönetilebiliyor | ✅ | AdminTest |
| Tenant izolasyon testleri başarılı | ✅ | SecurityTest + modül testleri |
| Finansal hesaplama testleri başarılı | ✅ | ProfitEngineTest, PricingEngineTest |
| İade, iptal, maliyet değişikliği testleri | ✅ | ProfitEngine + Persistence |
| Kritik güvenlik açığı yok | ⚠️ | iç tarama temiz; harici sızma testi + bağımlılık taraması yapılmadı |
| Yedekleme ve geri yükleme çalışıyor | ✅ yerel / ⚠️ staging | BackupTest; staging tatbikatı bekliyor |
| Canlıya geçiş ve geri dönüş prosedürleri | ✅ | DEPLOYMENT.md |

**Sonuç: 0.5.0, V1.0.0 olarak işaretlenmedi.** Gerçek pazaryeri bağlantısı, gerçek veri doğrulaması, PayTR sandbox ve harici güvenlik testi tamamlanmadan ticari yayın yapılmamalıdır.

## Açık işler (öncelik sırasıyla)
1. ✅ Kod GitHub'da: hcmehmetkaya/profit360.
2. ⏳ Staging: `staging.profit360.app` (KOBIFIX360 VPS'i, cPanel hesabı `profit360`) — paket `bash bin/build-release.sh`, `bin/install.php`, rehber `docs/STAGING_VPS.md` hazır; kullanıcı kuruyor (bu ortamdan sunucuya erişim yok). **Ana alan adı: `profit360.app`.**
3. HİKWO: yetkili Trendyol API anahtarı ile bağlantı → `docs/MARKETPLACE_MAPPING.md` varsayımlarının doğrulanması → ≥30 sipariş elle örnekleme.
4. PayTR sandbox; havale bilgileri (`billing.bank_info`); `support_email`.
5. Hukuki inceleme (`docs/LEGAL_REVIEW.md`, 30 madde).
6. Yük testi (BUSINESS ölçeği), `composer audit`, `npm audit`, harici sızma testi.
7. Bilinen hatalar: docs/releases/v0.5.0.md.


## Not (02.12.2026) — KOBIFIX360 maliyet aktarımı
- Kullanıcı kararı: PROFIT360 KOBIFIX360'a bağlandığında **ürün maliyetleri otomatik çekilecek**. PROFIT360 alıcı ucu (`/api/integration/v1/costs`) hazır; KOBIFIX360 tarafı (ilk tam aktarım, değişince gönderim, eşleştirme) yapılacak. Ayrıntı: `docs/INTEGRATION_KOBIFIX360.md` §7.1. Açık sorular: esas maliyet türü (son alış / ağırlıklı ortalama / reçete), geçmişe dönük aktarım.
