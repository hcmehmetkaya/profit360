# KOBIFIX PROFIT360 — Mimari

## 1. Kararlar (ADR özeti)
| # | Karar | Gerekçe |
|---|---|---|
| P-001 | **Ayrı ürün deposu, KOBIFIX360 ile aynı yığın**: PHP 8.1+ · MySQL 8 / MariaDB 10.6+ · cPanel/VPS'e kurulabilir | KOBIFIX360 ADR-001 (PHP+MySQL korunur). Ayrı depo: KOBIFIX360 canlı sistemine dokunmadan Standalone satış; Integrated Mode sözleşmeli API ile. |
| P-002 | **Firma başına veritabanı** (`p360_t_<id>`) + merkezi `p360_platform` | KOBIFIX360 tenant modeliyle aynı; en güçlü izolasyon. Finans verisi merkezi DB'de tutulmaz. |
| P-003 | **Modüler monolit** — `src/Modules/<Ad>/` (KOBIFIX360 ADR-002 karşılığı) | Mikroservis yok. Modüller rotalarını, işlerini, migration'larını kendisi bildirir; çekirdek keşfeder. |
| P-004 | **Para = tam sayı kuruş, oran = baz puan**; yuvarlama yarım-yukarı | Kayan nokta hatası imkânsız; bcmath bağımlılığı yok. `Core\Money`. |
| P-005 | **Profit Engine saf ve sürümlü** (`PE-x.y.z`); DB tarafı tek kapı `ProfitService` | Hesap yalnız backend'de, tek yerde; birim testlerle doğrulanır; her sonuç sürümü + girdi özeti + izi ile saklanır. |
| P-006 | **Gelir sipariş kalemlerinden**, gider gerçek finans hareketinden (yoksa işaretli tahmin) | Satış hakedişinin ikinci kez gelir yazılmasını engeller; tahmini/kesin ayrımı. |
| P-007 | **Olay çıkış kutusu** (outbox) + DB iş kuyruğu (cron ile worker) | KOBIFIX360 ADR-003 ile aynı; Redis/RabbitMQ gerektirmez; cPanel'de çalışır. |
| P-008 | Frontend: **React + TypeScript + Vite + Tailwind**, `public/app/` altına derlenir; satış sitesi sunucu tarafı PHP (SEO) | Premium etkileşimli panel; satış sitesinde fiyatlar canlı `plans` tablosundan. |
| P-009 | Ödeme: **manuel havale + super admin onayı** her zaman; PayTR (KOBIFIX360'ta üretimde kullanılan iFrame API) dönemsel tek seferlik ödeme; iyzico abonelik API'si kimlik bilgisi ve doğrulama sonrası | "Tekrarlayan ödeme kabiliyeti doğrulanmış sağlayıcı" şartı: doğrulanana kadar otomatik yenileme açılmaz. Kart verisi hiçbir zaman bizde tutulmaz. |

## 2. Katmanlar
```
public/index.php ── /api/*  → Core\App (güvenlik hattı) → Modül rotaları
                 ── /app/*  → public/app/index.html (React SPA)
                 ── /       → Marketing modülü (sunucu tarafı HTML)
bin/worker.php   ── Queue::work + Outbox::dispatch + Mailer::flush   (cron: her dakika)
bin/cron.php     ── modül schedule() → Queue::push                  (cron: her dakika)
```
Güvenlik hattı (her istek): bakım modu → hız sınırı → oturum → **üyelik doğrulamalı firma bağlamı** → CSRF → rol izni (`perm`) → paket özelliği (`feature`) → abonelik yazma izni → işleyici.

## 3. Modül sözleşmesi
```
src/Modules/<Ad>/
  Module.php                 extends Core\Module: routes(Router), boot() [Queue::handle, Outbox::listen], schedule()
  migrations/platform/NNN_*.sql   merkezi DB   |   migrations/tenant/NNN_*.sql   firma DB
  *Service.php               diğer modüllerin kullanabileceği kapı
```
Kurallar:
1. Bir modül başka bir modülün tablosuna **yazmaz** (okuma raporlama için serbest); yazma servis üzerinden ya da olayla.
2. Rota tanımı her zaman güvenlik profili taşır: `['perm' => ..., 'feature' => ...]`. Varsayılan `auth=tenant`.
3. Tenant DB'ye yalnız `Database::tenant()` ile erişilir; firma kimliği istemciden ALINMAZ.
4. Para alanları DB'de BIGINT kuruş, API'de `Money::toDecimal` string; girdi `Money::parse`.
5. Kâr hesabı yalnız `ProfitService` üzerinden; sipariş/maliyet/hareket değişince `Queue::push('profit.recalculate_orders', ...)`.
6. Hata: `HttpError` (Türkçe, kullanıcıya gösterilebilir mesaj). Beklenmeyen hata → 500 + istek kodu, ayrıntı yalnız logda.
7. Loglar `Core\Log` ile (hassas alanlar otomatik temizlenir). Önemli işlemler `Core\Audit::log`.
8. Her modülün testleri `tests/` altında; `vendor/bin/phpunit` yeşil olmadan birleştirme yok.

## 4. Veri modeli (özet)
**Platform DB:** users, companies, memberships, invitations, user_tokens, plans, subscriptions, subscription_events, coupons, payments, usage_counters, audit_log, jobs, rate_limits, feature_flags, system_settings, integration_events, support_*, contact_requests, mail_outbox.
**Firma DB:** tenant_settings, outbox, imports, exports, change_log, stores, sync_runs, raw_records, products, product_listings, cost_versions, orders, order_lines, fin_transactions, payouts, order_profit, order_line_profit, daily_summary, expense_categories, expenses, ad_spends, alerts.

Ham veri → `raw_records` (değiştirilmez, hash'li) → normalize `orders/order_lines/fin_transactions` → `ProfitService` → `order_profit` (sürümlü, iz) → `daily_summary` (raporlar).

## 5. Pazaryeri adaptörleri
`Modules/Marketplace/Adapters/<Pazaryeri>Adapter.php` — ortak arayüz `MarketplaceAdapter`: `testConnection()`, `fetchOrders(window)`, `fetchFinance(window)`, `fetchProducts()`, `capabilities()`. Normalize çıktı DTO'ları → `IngestService` (mükerrer önleme: benzersiz anahtarlar + `raw_records` hash). Yeni pazaryeri = yeni adaptör + `MarketplaceRegistry` kaydı.

## 6. KOBIFIX360 ile ilişki
- **Standalone**: yalnız PROFIT360 aboneliği; kendi kullanıcı/firma/abonelik.
- **Integrated**: KOBIFIX360 firması `companies.kobifix_tenant` ile eşlenir; ortak giriş HMAC imzalı SSO belirteciyle; ürün/maliyet/sipariş verisi sürümlü sözleşmeyle (`contracts/`) gelir. KOBIFIX360 tarafında gerekecek değişiklikler `docs/INTEGRATION_KOBIFIX360.md`'de önerilir; KOBIFIX360 canlı sistemine bu depodan dokunulmaz.
