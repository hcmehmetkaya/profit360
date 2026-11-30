# PROFIT360 — Genel bakış, raporlar ve hakediş: tanımlar

Bu belge `Dashboard`, `Reports` ve `Settlements` modüllerinin **hesap anlamını** tanımlar. Uç noktaların biçimi `docs/API.md`'dedir.
Temel kural: **kâr, tahsilat (hakediş) ve nakit akışı (ödeme) birbirine karıştırılmaz.** Kâr tahakkuk esaslıdır (sipariş tarihi), hakediş vade tarihine, ödeme ödeme tarihine göredir.

## 1. Kaynaklar
| Kaynak | Ne zaman |
|---|---|
| `daily_summary` (mağaza × gün) | Ürün seviyesinde filtre/gruplama yoksa (varsayılan, en hızlı) |
| `order_line_profit ⨝ order_lines ⨝ products` | `category`, `brand`, `product_id` filtresi ya da kategori/marka/ürün gruplaması |
| `order_profit` (`is_current=1`) | Sipariş bazlı rapor, tahmini sipariş sayısı, tahmini hakediş |
| `expenses`, `ad_spends`, `fin_transactions`, `payouts`, `cost_versions` | Gider, reklam, hakediş, ödeme, maliyet raporları (yalnız okunur) |

Raporlar hesap yapmaz; `ProfitService`'in yazdığı sonuçları SQL'de (BIGINT kuruş) toplar. API'de para `"1234.56"` string, oranlar `_pct` string (`Money::ratioBp` → `bpToDecimal`), bilinmeyen değer `null` (asla 0 değil).

## 2. Satış tanımları
| Alan | Tanım |
|---|---|
| **Brüt ciro** `gross_sales` | Liste birim fiyatı × adet (KDV dahil), indirim, iptal ve iade **öncesi** |
| **Satıcı satış tutarı (KDV dahil)** `sales_incl_vat` | Brüt − satıcının karşıladığı indirim, iptal/iade edilen adetler hariç (pazaryerinin karşıladığı indirim satıcı gelirini azaltmaz) |
| **Net satış (KDV hariç)** `net_sales` | `sales_incl_vat`'ın KDV hariç karşılığı. **Tüm** siparişleri içerir |
| **Kâra dahil net satış** `complete_net_sales` | Yalnız INCOMPLETE olmayan siparişlerin net satışı. Marjların paydasıdır |

## 3. Kâr tanımları
- **Katkı kârı** = Σ `order_profit.contribution_profit` (güncel satırlar, `status <> 'INCOMPLETE'`) = Σ `daily_summary.contribution_profit`.
  Maliyet kalemleri (ürün maliyeti, komisyon, kargo, hizmet bedeli, ambalaj, iade maliyeti, reklam, diğer doğrudan) de yalnız eksiksiz siparişlerden toplanır;
  bu yüzden her raporda `complete_net_sales − maliyetler = katkı kârı` sağlanır.
- **Katkı marjı %** = katkı kârı / kâra dahil net satış.
- **Genel giderler** = Σ `expenses.amount` (KDV hariç), `expense_date` dönemde, `deleted_at IS NULL`.
- **Dağıtılamayan reklam** = dönemdeki `ad_spends` içinden sipariş kârına dağıtılamayanlar; `ProfitService::allocateAdsForDay` ile aynı kural:
  `store_id` boş harcama, ya da o (mağaza, gün[, ürün]) için ağırlığı pozitif (kalan adet > 0 ve satıcı geliri > 0) sipariş kalemi olmayan harcama.
  Böylece `ad_spends` toplamı = siparişlere dağıtılan + dağıtılamayan. INCOMPLETE siparişe dağıtılmış reklam o siparişle birlikte kâr toplamı dışında kalır
  (veri kalitesi notu INCOMPLETE sayısını gösterir). Pazaryeri reklam kesintileri (`AD_SPEND` hareketi) sipariş reklamına dahildir, `ad_spends`'te yoktur.
- **Faaliyet kârı** = katkı kârı − genel giderler − dağıtılamayan reklam. **Faaliyet marjı %** = faaliyet kârı / kâra dahil net satış.
- Filtre kuralları:
  - Mağaza / pazaryeri filtresinde yalnız o mağazaya bağlı gider ve reklam dahil edilir (firma geneli gider ve mağazasız reklam hariç; not eklenir).
  - Kategori / marka / ürün filtresinde genel gider ve dağıtılamayan reklam ürüne bağlanamaz → `operating_expenses`, `unallocated_ad_cost`, `operating_profit` = `null` (not eklenir).
  - `q` yalnız ürün raporlarında (ad/SKU/barkod) ve `order_profit`'te (sipariş no) uygulanır; genel bakış KPI'larına uygulanmaz.
- Diğer KPI'lar: `avg_basket` = satış tutarı (KDV dahil) / sipariş; `profit_per_order` = katkı kârı / eksiksiz sipariş; `return_rate_pct` = iade adet / (satılan + iade adet);
  `loss_orders` = katkı kârı < 0 eksiksiz sipariş (ürün seviyesinde: zararlı kalem içeren sipariş); `missing_cost_products` = dönemde satılıp maliyeti bulunmayan ürün sayısı.
- **Karşılaştırma**: `compare` = hemen önceki eşit uzunluktaki dönem (ör. 01–10 Ekim → 21–30 Eylül). `change_pct` = (şimdi − önce) / |önce|. Anlık hakediş alanları karşılaştırmada `null`.

## 4. Hakediş ve ödeme (kâr değildir)
| Alan | Tanım | Nitelik |
|---|---|---|
| **Bekleyen hakediş** `pending_payouts` / `expected_total` | `fin_transactions`: `is_paid=0`, `type <> 'PAYMENT'`, `due_date ≥ bugün` toplamı (anlık, dönemden bağımsız) | Kesin (`confirmed`) |
| **Tahmini bekleyen hakediş** `pending_payouts_estimated` / `expected_estimated_total` | Dönemdeki, hiç finans hareketi eşleşmemiş siparişlerin `order_profit.expected_payout` toplamı | **Tahmini** (`estimated`), ayrı gösterilir |
| **Vadesi geçmiş** `overdue_total` | `is_paid=0`, `due_date < bugün` | Kesin |
| **Gerçekleşen ödemeler** `received_payouts` / `received_total` | `payouts.amount` (`payment_date` dönemde) + `payouts`'ta karşılığı olmayan `PAYMENT` hareketleri (`tx_date` dönemde) — aynı ödeme iki kez sayılmaz | Kesin |

### Ödeme eşleştirme (`settlements.match_payouts`)
Her `payouts` satırı için: beklenen = aynı `store_id` + `payment_ref`'e sahip `PAYMENT` dışı hareketlerin toplamı; fark = ödeme − beklenen.
`|fark| ≤ 100 kuruş` → `matched` (Eşleşti); büyükse → `difference` (**Açıklanamayan fark — inceleme gerekli**); bağlı hareket yoksa → `unmatched`.
Fark "Tahmini" niteliktedir (`difference_basis: estimated`): beklenen tutar eldeki hareketlerden türetilir, eksik hareket olabilir. **Hiçbir yerde "hatalı kesinti" denmez.**
İş her 2 saatte (`5 */2`) ve `order.imported.v1` olayından sonra (60 sn gecikmeli, firma başına tek iş) çalışır; ayrıca incelenmemiş `OTHER_DEDUCTION` hareketlerini `needs_review=1` işaretler.

### İnceleme kuyruğu
`needs_review=1` hareketler ("Açıklanamayan kesinti — inceleme gerekli" / "Sınıflandırılamayan hareket — inceleme gerekli") + `difference` durumundaki ödemeler.
Karar (`explained | dispute_opened | ignored`) `fin_transactions.review_note/reviewed_by/reviewed_at` alanlarına ve değişmez `settlement_reviews` geçmişine yazılır.
`dispute_opened` kuyrukta kalır; diğerleri çıkar. Karar için `settlements.view` + `costs.manage` gerekir (izleyici karar veremez).

## 5. Veri kalitesi notu (her yanıtta)
`data_quality: {incomplete_orders, estimated_orders, excluded_net_sales, note, notes[]}` — kâr toplamına alınmayan INCOMPLETE sipariş sayısı ve net satışı,
tahmini giderli (ESTIMATED) sipariş sayısı, filtreye bağlı uyarılar. Raporlarda `notes[]` ayrıca rapora özgü açıklamaları içerir.

## 6. Raporlar
Paket: `reports_basic` → sales_daily, sales_weekly, sales_monthly, order_profit, product_profit, loss_products, marketplace_performance; diğerleri `reports_advanced` (yoksa 402 `plan_limit`, `feature: reports_advanced`).
Yanıt: `{report, period, filters, granularity, columns, rows, totals, chart, chart_data, notes, data_quality, meta}`.

| Anahtar | İçerik | Not |
|---|---|---|
| sales_daily / sales_weekly / sales_monthly | Dönem bazında satış, maliyet kalemleri, katkı kârı, marj | Hafta = pazartesi başlangıçlı |
| order_profit | Sipariş başına kâr ve durum (Tahmini / Kesinleşmiş / Mutabakatı tamamlanmış / Eksik verili) | INCOMPLETE satırda maliyet ve kâr `null`; `q` = sipariş no |
| product_profit | Ürün başına satış/gider/kâr | Eşleşmemiş kalemler tek satır; `q` = ad/SKU/barkod |
| loss_products | Katkı kârı < 0 ürünler | |
| marketplace_performance / store_comparison / category_performance / brand_performance | Gruplu performans, efektif komisyon %, iade oranı % | |
| commissions | Mağaza bazında komisyon ve efektif oran | |
| shipping_costs | Dönem bazında kargo, sipariş başı kargo, kargo/satış % | `granularity` (varsayılan month) |
| returns | Ürün bazında iade adedi, oranı, iade maliyeti | |
| ad_spend | Girilen reklam, siparişe yansıyan, dağıtılamayan, reklam/satış % | `granularity` |
| operating_expenses | Gider kategorisi bazında KDV hariç/dahil | |
| cost_changes | Dönemde girilen maliyet sürümleri, önceki maliyet, değişim, geçmişe dönük düzeltme | Birim tutarlar toplanmaz |
| payouts | Ödemeler, beklenen, fark, durum | Nakit |
| income_expense | Gelir (kâra dahil net satış), gider kalemleri, faaliyet kârı | `granularity`; tahakkuk |
| period_comparison | `date_from/date_to` vs `compare_from/compare_to` (yoksa önceki eşit dönem) | Toplam satırı yok |
| operating_profit | Katkı kârı → genel gider → dağıtılamayan reklam → faaliyet kârı | `granularity` |

**Toplam satırı** = satırların toplamı (tam sayı kuruş); oranlar toplamlardan yeniden hesaplanır; birim/karşılaştırma kolonları toplanmaz (`null`).
Ürün bazlı raporlarda bir sipariş birden fazla ürünü içerebildiği için sipariş sayısı toplamı benzersiz sipariş sayısından büyük olabilir (notla belirtilir).
Ekranda en çok 5.000 satır döner (`meta.truncated`, notla belirtilir).

## 7. Dışa aktarma
`POST /reports/{key}/export {format: csv|xlsx|pdf, filters:{...}, granularity?, compare_from?, compare_to?}` (izin `reports.export`).
- ≤ 5.000 satır: doğrudan dosya. CSV: UTF-8 BOM, `;` ayırıcı, `1234,56`; XLSX: sayılar gerçek sayı; her ikisinde son satır `TOPLAM`.
- PDF = yazdırılabilir HTML (firma adı, dönem, oluşturulma zamanı, veri kalitesi notu, yazdırma CSS'i; tarayıcıda "PDF olarak kaydet").
- > 5.000 satır: `{export_id, status:"queued"}`; `reports.export` işi dosyayı `storage/exports/<company_id>/` altına yazar.
  `GET /exports/{id}` durum + `download_url`; `GET /exports/{id}/download`. Firma veritabanındaki `exports` tablosu kullanıldığı için başka firmanın kimliği 404 döner;
  dosya yolu ayrıca etkin firmanın klasörüyle doğrulanır. 24 saat sonra 410 `export_expired`; `reports.cleanup_exports` saatlik işi dosyaları siler.
- Abonelik süresi dolmuş (salt okunur) firma da dışa aktarabilir.

## 8. Kurulum adımı
Herhangi bir rapor ya da `/dashboard/summary` görüntülendiğinde `tenant_settings.onboarding_report_viewed = true` (adım 5).
`/dashboard/actions` kurulum adımlarını Onboarding modülü varsa (`OnboardingService::status()`) ondan, yoksa tablolardan okur:
company (firma adı), store (silinmemiş mağaza), import (sipariş ya da tamamlanmış aktarım), costs (aktif ürün var ve hepsinin maliyeti var), report.
Uyarılar `alerts` tablosundan `status='open'`, önem sırasına göre (critical → warning → info) en çok 20.
