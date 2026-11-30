# Değişiklik günlüğü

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
