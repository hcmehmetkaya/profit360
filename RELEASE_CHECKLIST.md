# PROFIT360 — Sürüm kontrol listesi (V1.0.0 Commercial Release sprinti)

Durum: ✅ tamam · ◐ kısmen · ⏳ kullanıcı/sunucu adımı bekliyor · ✗ yapılmadı. Her sürümde güncellenir.

## Her sürümde (paket öncesi)
- [x] `vendor/bin/phpunit` yeşil (0.8.1: 156 test)
- [x] `cd frontend && npx tsc --noEmit` hatasız
- [x] `node tests/e2e-smoke.js <klasör>` → "SORUN YOK"
- [x] `bash tests/release/rehearse-update.sh <önceki.zip> <yeni.zip>` → "tatbikat başarılı"
- [x] Panel güncelleme paketi üretildi (`profit360-guncelleme-<sürüm>.zip`), atlanan dosyalar kontrol edildi
- [x] `bash bin/build-release.sh <sürüm>` içerik denetiminden geçti (config/test/dev bağımlılığı/sır yok), `MANIFEST.json`, `SHA256SUMS`, `.zip.sha256`
- [x] CHANGELOG, TEST_REPORT, DEPLOYMENT, PROJECT_STATUS güncel

## Faz 1 — V0.8.1 Staging stabilizasyonu — ✅ KABUL (02.12.2026, staging 0.8.1.1)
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
| Buybox gerçek API doğrulaması | ✅ probe 175 barkod; 0.8.1.1 panelde doğrulandı |
| Promosyon ekranları gerçek dosyalarla | ✅ staging panelinde 3 sekme doğrulandı |
| Sunucu sağlık raporu (doctor) | ✅ sorun yok |

## Faz 2 — V0.8.2 Veri bütünlüğü
- [x] Eşleşmemiş finans hareketi analiz komutu (yerelde 5 nedenle doğrulandı) — ⏳ HİKWO sunucu çıktısı
- [◐] Eski Trendyol siparişleri Excel aktarımı: mevcut önizleme + eşleme sihirbazı; **mükerrer önleme iki yönlü eklendi** (test) — ⏳ Trendyol sipariş Excel örneğiyle sütun eşlemesi doğrulanacak
- [x] Finans hareketleri aktarımdan sonra yeniden eşleşir (relink), API gelince aktarılan kayıt yerini bırakır; eşleşmeyenler analiz komutu + kapsama kartında. Sahte sipariş oluşturulmaz.
- [x] Eksik maliyet toplu şablonu (indir → doldur → aynı içe aktarma; test)
- [x] Maliyet eksikliği uyarısı: kapsama kartı + mevcut "Eksik maliyet" uyarı kuralı; genel gider girilmemişse faaliyet kârı = katkı kârı (raporlarda not)
- [x] Dashboard veri kapsama kartı + düşük kalite uyarısı
- [x] Promosyon dosyalarındaki eşleşmeyen ürünler: neden (katalog senkronu yok) + kataloğa ekleme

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
