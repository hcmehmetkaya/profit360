# PROFIT360 — Gerçek Sunucu Kabul Testi Raporu (V0.8.1, staging.profit360.app)

**Durum: ✅ FAZ 1 KABUL — tüm adımlar geçti (02.12.2026). Kurulu sürüm: 0.8.1.1-staging.** Adımlar: `docs/STAGING_ACCEPTANCE_0.8.1.md`. Bu rapor yalnız kullanıcının sunucudan gönderdiği çıktılarla doldurulur; varsayım yazılmaz.

| # | Kontrol | Beklenen | Gerçekleşen | Durum |
|---|---|---|---|---|
| 0 | Cron satırları (worker, cron) | çalışıyor | doctor: worker ve cron son çalışma 0 sn önce | ✅ |
| 1 | Sunucuda yedek | `tamam: …` | `storage/backups/20261202-010416` (doctor: 40 sn önce) | ✅ |
| 2 | Paket SHA256 | OK | güncelleme bütünlük kontrolünden geçti | ✅ |
| 3 | Güncelleme öncesi kurulu sürüm | 0.6.0 (raporda varsayılan) | **0.8.0-staging** (raporun 0.6.0 bilgisi eskiydi) | ✅ |
| 4 | Güncelleme 0.8.1 | ✓ Güncellendi | 0.8.0-staging → 0.8.1-staging · commit 6ab6e3f · kod arşivi 0.8.0-staging-20261202-010422.tar.gz | ✅ |
| 5 | doctor | sorun yok | PHP 8.3.37, MariaDB 10.6.28, config 600, secure çerez, disk 86 GB, 2 firma DB bekleyen migration yok, kuyruk 3 bekleyen (0 sn), 24 sa kalıcı hata 0, hikwo/Trendyol son başarılı 4 dk, **Sonuç: ✓ sorun yok** | ✅ |
| 6 | Buybox gerçek API | ✓ Servis çalışıyor | probe: 175 barkod; örnek 10KG43265242GD5 sıra 1, 379,05, tek satıcı; alanlar barcode/buyboxPrice/buyboxOrder/hasMultipleSeller. **Bulgu:** buyboxPrice müşteri fiyatı (TSF × %95) → ekrandaki kâr TSF'den hesaplanıyordu, 0.8.1.1'de düzeltildi | ✅ |
| 7a | Komisyon tarifesi Taş Mix aralıkları | %18 / %14,5 / %12,9 / %11,4 | aynı; 157 ürün, 146 eşleşti; 260,30'da kâr 11,48 (elle: 216,92 − 39,04 − 75,41 − 10,99 − 15,00 − 65,00 = 11,48) | ✅ |
| 7b | Avantajlı etiket komisyonları | %14,5 / %12,9 / %11,4 (tariff) | aynı; 258 ürün, 173 eşleşti | ✅ |
| 7c | Flaş komisyonu tarifeden | aralığa uygun | Taş Mix 171,03 → 3. aralık %12,9 (Premium Taş Tozu ekranı gönderilmedi); 61 ürün, geçerlilik 02–09 Ara | ✅ |
| 8 | Sipariş 11867290381 | 205,25 / 101,57 | Satış 250,30 · komisyon 45,05 · Net Tutar 205,25 · kesintiler 103,68 (90,49 + 13,19) · Net Sipariş Tutarı 101,57 — Trendyol paneliyle birebir | ✅ |
| 9 | 0.8.1.1 kurulumu, buybox kendi fiyatı | müşterinin gördüğü fiyat | Safi Beyaz Taş Tozu: 379,05 “Buybox sizde · TSF 399”, kâr 67,62 (%21,41) | ✅ |

## Bulgular
1. **Finansal düzeltme (0.8.1.1):** Buybox `buyboxPrice` müşterinin gördüğü fiyat (379,05 = 399 × %95); ekrandaki kendi kârınız TSF'den hesaplanıyordu (olduğundan yüksek). Düzeltildi, tatbikatla doğrulandı; staging'e kurulumu ⏳.
2. **Veri kapsaması kritik:** komisyon tarifesindeki 157 üründen 150'si, avantajlı etiketteki 258 üründen 251'i maliyet eksik / eşleşmemiş → promosyon ve buybox kâr analizleri ürünlerin çoğunda hesaplanamıyor. Faz 2 önceliği.
3. **Doğrulanacak:** Taş Mix'te kargo tahmini tüm fiyat aralıklarında 75,41 (barem 1. aralığa düşen 185,07 ve altı fiyatlarda da). Gerçek faturalarda en sık tutar bu olabilir; Faz 3 finansal kabulde gerçek kargo kalemleriyle karşılaştırılacak.
4. Sipariş 11867290381 Trendyol paneliyle birebir (adım 8) ✅.
