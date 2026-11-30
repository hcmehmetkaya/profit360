# PROFIT360 — Proje durumu

**Güncelleme:** 2026-11-30 · **Hedef sürüm:** V0.5.0 (ticari MVP adayı) · **Durum:** geliştirme — paralel iş akışları çalışıyor

## Oturum kesilirse buradan devam
1. `cd /home/user/profit360 && git log --oneline | head` — son durum.
2. Paralel iş akışları ayrı git worktree dallarında geliştirildi ve `main`'e birleştirilir (aşağıdaki tablo). Birleştirilmemiş dal varsa: `git branch -a` → dalı `main`'e merge et → `vendor/bin/phpunit` → çakışmaları çöz.
3. Yerel ortam: MariaDB (`mysqld_safe &`, kullanıcı `p360/p360dev`), `php bin/migrate.php`, testler `vendor/bin/phpunit` (paralel çalıştırmada `P360_TEST_PREFIX=p360_x_`).
4. Sıradaki adım her zaman "Açık işler" listesinin en üstündeki maddedir.

## İş akışları
| Akış | Kapsam | Durum |
|---|---|---|
| Çekirdek (ana) | Core, Platform (kimlik/firma/RBAC), Billing hakları, Profit Engine, Pricing Engine, şema, testler | ✅ main |
| A · Pazaryeri | Stores, Marketplace (Trendyol, Hepsiburada), Ingest, Imports | ⏳ worktree |
| B · Alan modülleri | Catalog/maliyet, Orders, Expenses, Pricing API, Alerts, Onboarding | ⏳ worktree |
| C · Analitik | Dashboard, 20 rapor, dışa aktarma, Settlements | ⏳ worktree |
| D · Ticari | Billing (manuel/PayTR/kupon), Super Admin, Destek, KVKK, Demo, KOBIFIX360 entegrasyonu, yedekleme | ⏳ worktree |
| E · Panel | React SPA (tüm ekranlar + admin) | ⏳ worktree |
| F · Satış sitesi | Pazarlama sayfaları, hukuki taslaklar, SEO | ⏳ worktree |

## Açık işler
1. İş akışlarını birleştir, uçtan uca test.
2. Staging kurulumu (sunucu erişimi gerekir — kullanıcı onayı).
3. HİKWO gerçek Trendyol API anahtarıyla doğrulama (yetkili erişim gerekir).
