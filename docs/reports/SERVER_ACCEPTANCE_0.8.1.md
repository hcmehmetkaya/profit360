# PROFIT360 — Gerçek Sunucu Kabul Testi Raporu (V0.8.1, staging.profit360.app)

**Durum: ⏳ sunucu adımları bekleniyor.** Adımlar: `docs/STAGING_ACCEPTANCE_0.8.1.md`. Bu rapor yalnız kullanıcının sunucudan gönderdiği çıktılarla doldurulur; varsayım yazılmaz.

| # | Kontrol | Beklenen | Gerçekleşen | Durum |
|---|---|---|---|---|
| 0 | Cron satırları (worker, cron, gece yedeği) | 2–3 satır | | ⏳ |
| 1 | Sunucuda yedek | `tamam: … (N veritabanı)` | | ⏳ |
| 2 | Paket SHA256 | OK | | ⏳ |
| 3 | Güncelleme öncesi kurulu sürüm | 0.6.0-staging (raporda) | | ⏳ |
| 4 | Güncelleme 0.8.1 | ✓ Güncellendi | | ⏳ |
| 5 | doctor: worker/cron < 5 dk, bekleyen migration yok, senkron < 3 sa | ✓ | | ⏳ |
| 6 | Buybox probe (gerçek API) | ✓ Servis çalışıyor | | ⏳ |
| 7a | Komisyon tarifesi Taş Mix aralıkları | %18 / %14,5 / %12,9 / %11,4 | | ⏳ |
| 7b | Avantajlı etiket komisyonları | %14,5 / %12,9 / %11,4 (tariff) | | ⏳ |
| 7c | Flaş 216,82 | %10,1 | | ⏳ |
| 8 | Sipariş 11867290381 | 205,25 / 101,57 | | ⏳ |
