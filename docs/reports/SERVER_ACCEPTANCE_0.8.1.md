# PROFIT360 — Gerçek Sunucu Kabul Testi Raporu (V0.8.1, staging.profit360.app)

**Durum: ◐ güncelleme ve sağlık kontrolü ✅ (02.12.2026 01:05); buybox ayrıntı, promosyon ve sipariş kontrolleri ⏳.** Adımlar: `docs/STAGING_ACCEPTANCE_0.8.1.md`. Bu rapor yalnız kullanıcının sunucudan gönderdiği çıktılarla doldurulur; varsayım yazılmaz.

| # | Kontrol | Beklenen | Gerçekleşen | Durum |
|---|---|---|---|---|
| 0 | Cron satırları (worker, cron) | çalışıyor | doctor: worker ve cron son çalışma 0 sn önce | ✅ |
| 1 | Sunucuda yedek | `tamam: …` | `storage/backups/20261202-010416` (doctor: 40 sn önce) | ✅ |
| 2 | Paket SHA256 | OK | güncelleme bütünlük kontrolünden geçti | ✅ |
| 3 | Güncelleme öncesi kurulu sürüm | 0.6.0 (raporda varsayılan) | **0.8.0-staging** (raporun 0.6.0 bilgisi eskiydi) | ✅ |
| 4 | Güncelleme 0.8.1 | ✓ Güncellendi | 0.8.0-staging → 0.8.1-staging · commit 6ab6e3f · kod arşivi 0.8.0-staging-20261202-010422.tar.gz | ✅ |
| 5 | doctor | sorun yok | PHP 8.3.37, MariaDB 10.6.28, config 600, secure çerez, disk 86 GB, 2 firma DB bekleyen migration yok, kuyruk 3 bekleyen (0 sn), 24 sa kalıcı hata 0, hikwo/Trendyol son başarılı 4 dk, **Sonuç: ✓ sorun yok** | ✅ |
| 6 | Buybox gerçek API | ✓ Servis çalışıyor | probe: 175 barkod; örnek 10KG43265242GD5 sıra 1, 379,05, tek satıcı; alanlar barcode/buyboxPrice/buyboxOrder/hasMultipleSeller. **Bulgu:** buyboxPrice müşteri fiyatı (TSF × %95) → ekrandaki kâr TSF'den hesaplanıyordu, 0.8.1.1'de düzeltildi | ✅ |
| 7a | Komisyon tarifesi Taş Mix aralıkları | %18 / %14,5 / %12,9 / %11,4 | | ⏳ |
| 7b | Avantajlı etiket komisyonları | %14,5 / %12,9 / %11,4 (tariff) | | ⏳ |
| 7c | Flaş 216,82 | %10,1 | | ⏳ |
| 8 | Sipariş 11867290381 | 205,25 / 101,57 | | ⏳ |
