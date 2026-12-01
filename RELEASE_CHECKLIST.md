# PROFIT360 — Sürüm kontrol listesi (V1.0.0 Commercial Release sprinti)

Durum: ✅ tamam · ◐ kısmen · ⏳ kullanıcı/sunucu adımı bekliyor · ✗ yapılmadı. Her sürümde güncellenir.

## Her sürümde (paket öncesi)
- [x] `vendor/bin/phpunit` yeşil (0.8.1: 156 test)
- [x] `cd frontend && npx tsc --noEmit` hatasız
- [x] `node tests/e2e-smoke.js <klasör>` → "SORUN YOK"
- [x] `bash tests/release/rehearse-update.sh <önceki.zip> <yeni.zip>` → "tatbikat başarılı"
- [x] `bash bin/build-release.sh <sürüm>` içerik denetiminden geçti (config/test/dev bağımlılığı/sır yok), `MANIFEST.json`, `SHA256SUMS`, `.zip.sha256`
- [x] CHANGELOG, TEST_REPORT, DEPLOYMENT, PROJECT_STATUS güncel

## Faz 1 — V0.8.1 Staging stabilizasyonu
| Madde | Durum |
|---|---|
| Kaynak kod ve sürüm geçmişi incelendi | ✅ |
| Paket bütünlüğü (manifest, SHA256, içerik denetimi) | ✅ |
| Yedek + rollback prosedürü, tatbikat | ✅ (yerel) |
| Migration ve bağımlılık kontrolü (doctor --preflight) | ✅ |
| Worker/cron/scheduler: iş türü ↔ işleyici, bakım bayrağı, heartbeat | ✅ |
| Frontend/backend hata taraması | ✅ 48 + 13 ekran |
| Staging'de kurulu sürüm doğrulaması | ✅ 0.8.0 → 0.8.1 |
| Staging güncellemesi (onaylı) | ✅ 02.12.2026 01:04 |
| Buybox gerçek API doğrulaması | ✅ probe 175 barkod; buyboxPrice = müşteri fiyatı bulgusu 0.8.1.1'de düzeltildi; panel ⏳ |
| Promosyon ekranları gerçek dosyalarla | ◐ ayrıştırma gerçek dosyalarla doğrulandı; panelde ⏳ adım 7 |
| Sunucu sağlık raporu (doctor) | ✅ sorun yok |

## Faz 2 — V0.8.2 Veri bütünlüğü
- [ ] 39.046 eşleşmemiş finans hareketi analizi (tarih/tür/mağaza, neden)
- [ ] Eski Trendyol siparişleri Excel/CSV aktarımı + eşleştirme önizlemesi + mükerrer önleme
- [ ] Finans hareketlerinin yeniden eşleştirilmesi; eşleşmeyenler raporu (sahte sipariş yok)
- [ ] 160 eksik maliyet için toplu şablon
- [ ] Genel gider ve maliyet eksikliği uyarıları kontrolü
- [ ] Dashboard veri kapsama oranı (toplam / hesaplanabilen / maliyeti eksik / kesinleşmiş / tahmini / eşleşmemiş) + düşük kalite uyarısı

## Faz 3 — V0.9.0 Finansal kabul (≥30 gerçek sipariş)
- [ ] Senaryo kapsamı (tek/çok ürün, çok adet, indirim, kupon, kısmi/tam iade, iptal, farklı komisyon ve KDV, barem, desi, hizmet bedeli, stopaj, faturası kesilmemiş gider, kesinleşmiş hakediş, eksik maliyet)
- [ ] Sipariş başına beklenen / gerçekleşen / fark / neden / durum → Finansal Doğrulama Raporu
- [ ] Kritik hata yok

## Faz 4 — V0.9.1 Ticari hazırlık
- [ ] Uçtan uca müşteri yolculuğu (14 adım)
- [ ] PayTR sandbox (başarısız ödeme, tekrar webhook, yenileme, yanlış tutar) — hazır değilse yalnız havale
- [ ] Satış sitesinde yalnız doğrulanmış özellikler; Hepsiburada "aktif entegrasyon" olarak pazarlanmaz

## Faz 5 — KOBIFIX360 entegrasyonu
- [ ] Maliyet veri sözleşmesi v2 (son alış / ağırlıklı ortalama / reçete / gerçekleşen üretim / ürün bazında yöntem; SKU+barkod; tarihsel; sürüm; idempotent)
- [ ] KOBIFIX360 tarafı yalnız erişim + açık onayla

## Faz 6 — V0.9.9 Güvenlik ve RC
- [ ] Tenant izolasyonu, yetki aşımı, IDOR, SQLi/XSS, CSRF, API anahtarı, dosya yükleme, limitler, webhook
- [ ] Bağımlılık taraması, secret scanning, performans, yedek + gerçek geri yükleme + rollback (sunucuda)
- [ ] Aynı VPS'te KOBIFIX360 ile kaynak etkileşimi (CPU/RAM/disk/cron/worker/DB)
- [ ] Hukuki metin inceleme durumu
- [ ] **Harici sızma testi** (yapılmadan tamamlandı sayılmaz)

## Faz 7 — V1.0.0
- [ ] Production yapılandırma, SSL, e-posta, cron/worker, yedek, izleme, hata bildirimi, abonelik, satış sayfası, destek, güvenlik, bakım ve rollback
- [ ] Staging/HİKWO verisi production'a taşınmaz
- [ ] GO/NO-GO raporu → production kurulumu için açık onay
