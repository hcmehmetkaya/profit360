# PROFIT360 REST API v1 — sözleşme

Bu belge backend ve frontend arasındaki **bağlayıcı** sözleşmedir. Değişiklik önce burada yapılır.

## Genel kurallar
- Taban: `/api/v1`. JSON. Kimlik: çerez oturumu (`p360_sid`, HttpOnly). Yazma isteklerinde `X-CSRF-Token` başlığı zorunlu (değer: `/auth/me` ya da `/auth/csrf` yanıtındaki `csrf`).
- **Para**: yanıtlarda ondalık **string**, 2 basamak, TRY: `"1234.56"`. Bilinmiyorsa `null` (ASLA 0 ile doldurulmaz). İsteklerde string (`"1.234,56"` da kabul edilir) — sunucu `Money::parse` ile çevirir.
- **Oran**: `_pct` sonekli string yüzde: `"21.50"` = %21,5. Marj alanları: `margin_pct`.
- **Tarih**: `YYYY-MM-DD`, zaman `YYYY-MM-DD HH:MM:SS` (Europe/Istanbul).
- **Sayfalama**: `?page=1&per_page=50` (en çok 200) → `{"data":[...],"meta":{"page":1,"per_page":50,"total":1234}}`.
- **Sıralama**: `?sort=order_date&dir=desc`.
- **Ortak rapor filtreleri** (tüm liste/rapor uçlarında): `date_from`, `date_to`, `store_id` (virgüllü çoklu), `marketplace` (çoklu), `category`, `brand`, `product_id`, `q` (metin arama).
- **Hata**: `{"error":{"code":"validation_failed","message":"...","fields":{"alan":"mesaj"}}}`
  - 401 `unauthenticated` → giriş ekranı · 402 `plan_limit` (+`feature`/`limit`/`reason`) → paket yükseltme çağrısı · 403 `forbidden` · 404 `not_found` · 409 `no_company` → firma seç/oluştur · 419 `csrf_failed` → csrf yenile ve tekrarla · 422 `validation_failed` · 423 `account_locked`/`company_suspended` · 429 `rate_limited` (+`retry_after`) · 503 `maintenance`.
- Profit durumları: `ESTIMATED` (Tahmini), `FINALIZED` (Kesinleşmiş), `RECONCILED` (Mutabakatı tamamlanmış), `INCOMPLETE` (Eksik verili).
- Kârlılık renk eşiği (frontend): `contribution_profit < 0` kırmızı; `margin_pct < low_margin_threshold` (firma ayarı, varsayılan 10) turuncu; aksi yeşil; `null` gri "Eksik veri".

## Kimlik ve firma (UYGULANDI)
| Yöntem | Yol | Gövde / Not |
|---|---|---|
| GET | /health | |
| GET | /auth/csrf | `{csrf}` |
| POST | /auth/register | `{name,email,password,company_name,accept_terms,sector?,phone?}` → `me` + `user_id, company_id` |
| POST | /auth/login | `{email,password}` → `me` |
| POST | /auth/logout | |
| GET | /auth/me | `me` (aşağıda) |
| POST | /auth/verify-email | `{token}` |
| POST | /auth/resend-verification | |
| POST | /auth/forgot-password | `{email}` (her zaman 200) |
| POST | /auth/reset-password | `{token,password}` |
| POST | /auth/change-password | `{current_password,password}` → `{csrf}` (oturum yenilenir) |
| POST | /companies | `{name,sector?}` yeni firma (14 gün deneme) → `me` |
| POST | /companies/switch | `{company_id}` → `me` |
| GET/PUT | /company | `{company:{id,slug,name,legal_name,tax_office,tax_no,phone,city,sector,currency,is_demo,mode,status}}` |
| GET/PUT | /company/profit-rules | `{commission_rate, shipping_estimate, service_fee_estimate, packaging_per_order, return_shipping_estimate, return_handling_cost, default_resellable, commission_base, fee_vat_rate, fees_include_vat}` (GET iç biçimi döndürür; frontend için `RulesValidator::present`) |
| GET | /users | `{users:[{id,name,email,role,role_label,last_login_at}],invitations:[...],roles:[{code,label,permissions}]}` |
| POST | /invitations | `{email,role}` |
| DELETE | /invitations/{id} | |
| POST | /invitations/accept | `{token,name?,password?}` → `me` |
| PUT | /users/{id}/role | `{role}` |
| DELETE | /users/{id} | |
| GET | /billing/plans | herkese açık paket listesi |
| GET | /billing/subscription | `subscription` özeti |

`me` = `{user:{id,email,name,email_verified,is_superadmin,locale}, companies:[{id,name,is_demo,role,status}], company:{...}|null, role, permissions:[...], subscription:{plan,plan_name,status,trial_ends_at,current_period_end,cancel_at_period_end,pending_plan,limits:{stores,orders_per_month,users,companies},features:[...],usage:{orders},can_write}, csrf}`

`subscription.status`: `trialing | active | past_due | cancelled_active | expired | none`. `features` içinde `"*"` = demo (hepsi açık).
Paket özellik anahtarları: `profit, costs, orders, products, reports_basic, reports_advanced, imports, alerts, pricing, settlements, expenses, production_costs, advanced_finance, priority_support, multi_company, custom_integrations`.
İzinler: `Core\Auth\Permissions::ALL`.

## Mağazalar ve senkronizasyon — modül `Stores`, `Marketplace` (izin `stores.manage`, okuma `dashboard.view`)
| GET | /marketplaces | desteklenen pazaryerleri `[{code,name,status:"available"|"coming_soon",credential_fields:[{key,label,secret,help}],docs_url}]` |
| GET | /stores | `{data:[{id,marketplace,name,status,external_seller_id,credentials_hint,last_sync_at,last_success_at,last_error,sync_from,rules,is_test_env}]}` |
| POST | /stores | `{marketplace,name,credentials:{...},sync_from?,rules?}` → bağlantı testi yapılır; başarısızsa 422 `fields.credentials` (paket mağaza limiti: 402) |
| PUT | /stores/{id} | `{name?,credentials?,rules?,status?:"active"|"paused"}` |
| DELETE | /stores/{id} | bağlantıyı kaldırır (veri kalır, `deleted_at`) |
| POST | /stores/{id}/test | `{ok,message}` |
| POST | /stores/{id}/sync | `{kind:"full"|"orders"|"finance"}` → `{job_id}` (manuel senkronizasyon) |
| GET | /stores/{id}/sync-runs | son 50 çalışma `{data:[{id,kind,trigger_type,status,stats,error,started_at,finished_at}]}` |
| GET | /sync/status | tüm mağazaların özet durumu + kuyruktaki işler |

## Aktarım (Excel/CSV) — modül `Imports` (izin `imports.manage`, özellik `imports`)
| GET | /imports/templates/{kind} | örnek şablon dosyası indirir (`?format=xlsx|csv`). kind: `costs, products, orders, transactions, expenses, ad_spends` |
| POST | /imports | multipart `file`, `kind`, `store_id?` → `{id, columns:[...], preview:[[...]] (ilk 20 satır), suggested_mapping:{alan:sütun}}` |
| POST | /imports/{id}/commit | `{mapping:{alan:sütun_index}, options:{cost_valid_from?, ...}}` → `{job_id}` |
| GET | /imports/{id} | `{id,kind,status,stats,errors:[{row,field,message}]}` |
| GET | /imports | geçmiş |

## Ürünler ve maliyet — modül `Catalog` (okuma `products.view`, yazma `costs.manage`)
| GET | /products | filtreler + `missing_cost=1`, `sort=name|sku|current_cost|net_sales|profit` → `{data:[{id,sku,barcode,name,brand,category,vat_pct,is_manufactured,current_cost,cost_updated_at,listings:[{store_id,marketplace,list_price}], period:{units_sold,net_sales,contribution_profit,margin_pct}}],meta}` (`period` = filtre tarih aralığında) |
| POST | /products | `{sku,barcode?,name,brand?,category?,vat_pct?,is_manufactured?}` |
| GET | /products/{id} | ürün + `cost_versions` + `listings` + son 30 gün kârlılık |
| PUT | /products/{id} | |
| GET | /products/{id}/costs | maliyet geçmişi `[{id,valid_from,components:{purchase,raw_material,labor,energy,packaging,waste,freight,customs,overhead},total,source,is_correction,reason,created_by_name,created_at}]` |
| POST | /products/{id}/costs | `{components:{...}, valid_from?, reason?}` — `valid_from` yoksa: ürünün hiç maliyeti yoksa **ilk maliyet** (tüm geçmişe uygulanır, `2000-01-01`), varsa **şimdi**. Geçmiş tarihli (`< bugün`) ve önceki sürüm varsa: `costs.retroactive` izni + `reason` zorunlu → `is_correction=1`, etkilenen siparişler yeniden hesaplanır. Üretim bileşenleri (`raw_material, labor, energy, waste, overhead`) özellik `production_costs` ister. |
| POST | /costs/bulk | `{items:[{product_id|sku|barcode, total|components}], valid_from?, reason?}` |
| POST | /costs/percent | `{product_ids?:[]|filtreler, change_pct:"7.5", reason}` yüzdesel güncelleme |
| GET | /costs/missing | `{data:[{product_id,sku,barcode,name,brand,category,has_any_cost,affected_orders,affected_units,affected_net_sales,affected_sales_incl_vat,first_order_date,last_order_date}],meta}` |
| GET | /costs/changes | maliyet değişim raporu (filtrelerle) |

## Siparişler — modül `Orders` (izin `orders.view`)
| GET | /orders | filtreler + `status`, `profit_status` (ESTIMATED…), `profitability=loss|low|healthy|missing`, `sort` → satır: `{id,order_number,order_date,marketplace,store_id,store_name,status,status_label,items:[{name,sku,barcode,qty}],item_count,sales_incl_vat,net_sales,product_cost,commission,shipping,ad_cost,other_costs,contribution_profit,margin_pct,profit_status,profit_status_label,flags:[]}` + `meta.totals` (aynı alanların toplamı, eksik veriler hariç) |
| GET | /orders/{id} | `{order:{...}, lines:[{...line, profit:{kept_qty,net_sales,unit_cost,product_cost,...,contribution_profit,margin_pct,incomplete}|null}], profit:{totals:{gross_sales,...,contribution_profit,margin_pct,other_costs,expected_payout,...}, status, missing, flags, trace:[{component,component_label,amount,basis:"actual"|"estimated"|"rule"|"allocated",refs,note,line_id}], history:[...]}, transactions:[{id,type,type_label,raw_type,amount,tx_date,due_date,payment_date,is_paid,description,needs_review}]}` |
| POST | /orders/{id}/recalculate | yeniden hesap (izin `costs.manage`) |
| PUT | /orders/{id}/lines/{lineId} | `{returned_qty?, return_resellable?}` manuel iade düzeltmesi (`costs.manage`, change_log'a yazılır) |
| GET | /orders/export | `?format=csv|xlsx` + filtreler (izin `reports.export`) |

## Genel bakış — modül `Dashboard` (izin `dashboard.view`)
| GET | /dashboard/summary | filtreler → `{period:{from,to}, kpis:{gross_sales, net_sales, orders, units_sold, product_cost, commission, shipping, ad_cost, return_cost, operating_expenses, contribution_profit, operating_profit, margin_pct, pending_payouts, received_payouts, avg_basket, profit_per_order, return_rate_pct, loss_orders, missing_cost_products, incomplete_orders}, compare:{...aynı alanlar, önceki eşit dönem}, data_quality:{incomplete_orders, estimated_orders, note}}` |
| GET | /dashboard/timeseries | `?metric=sales_profit&granularity=day|week|month` → `[{date,net_sales,contribution_profit,costs}]` |
| GET | /dashboard/breakdown | `?by=marketplace|store|category|brand|cost_type` → `[{key,label,net_sales,contribution_profit,margin_pct,...}]` |
| GET | /dashboard/top-products | `?type=profit|loss&limit=10` |
| GET | /dashboard/monthly | son 12 ay |
| GET | /dashboard/payout-calendar | `?from&to` → `[{date,expected,received,count}]` |
| GET | /dashboard/actions | öncelikli aksiyonlar (uyarılardan) + kurulum tamamlanma `{onboarding:{percent,steps:[{key,label,done,url}]}, actions:[alert...]}` |

## Raporlar — modül `Reports` (izin `reports.view`; dışa aktarma `reports.export`; gelişmiş raporlar özellik `reports_advanced`)
| GET | /reports | rapor kataloğu `[{key,name,group,description,feature,columns:[{key,label,type:"money"|"pct"|"int"|"text"|"date"}],chart:{type,x,y}}]` |
| GET | /reports/{key} | filtreler + `granularity` → `{columns, rows, totals, chart_data, notes:[...] }` |
| POST | /reports/{key}/export | `{format:"csv"|"xlsx"|"pdf", filters}` → küçükse doğrudan dosya; büyükse `{export_id}` (asenkron) |
| GET | /exports/{id} | durum; `GET /exports/{id}/download` |

Rapor anahtarları: `sales_daily, sales_weekly, sales_monthly, order_profit, product_profit, marketplace_performance, store_comparison, category_performance, brand_performance, loss_products, commissions, shipping_costs, returns, ad_spend, operating_expenses, cost_changes, payouts, income_expense, period_comparison, operating_profit`.
`pdf` = yazdırılabilir HTML (tarayıcı "PDF olarak kaydet"), başlıkta firma adı, dönem, oluşturulma zamanı ve veri kalitesi notu.

## Giderler — modül `Expenses` (izin `expenses.manage`, okuma `reports.view`, özellik `expenses`)
| GET/POST | /expenses | `{category_id,description,expense_date,amount,vat_pct?,store_id?,recurring?:"monthly"}` |
| PUT/DELETE | /expenses/{id} | |
| GET | /expense-categories | |
| GET/POST | /ad-spends | `{store_id?,product_id?,spend_date,amount,channel,note?}` → ilgili gün yeniden hesaplanır |
| PUT/DELETE | /ad-spends/{id} | |

## Fiyatlandırma — modül `Pricing` (izin `pricing.use`, özellik `pricing`)
| POST | /pricing/quote | `{product_id?, unit_cost, commission_pct, shipping, service_fee?, packaging?, ad_cost?, vat_pct?, target_margin_pct, min_margin_pct?, current_price?, campaign_discount_pct?, rounding?:"none"|"90"|"99"|"integer"}` → `PricingEngine::quote` (para string, oran pct) |
| POST | /pricing/simulate | `{product_ids|filters, mode:"change"|"target_margin", change_pct?, margin_pct?, rounding?}` → satırlar + toplam etki |
| GET | /pricing/defaults/{productId} | ürünün güncel maliyeti, komisyon oranı, kargo tahmini, mevcut fiyatı (ön doldurma) |

## Hakediş ve mutabakat — modül `Settlements` (izin `settlements.view`, özellik `settlements`)
| GET | /settlements/summary | `{expected_total, received_total, overdue_total, difference_total, upcoming:[{date,amount}], by_store:[...]}` |
| GET | /settlements/transactions | finans hareketleri (filtre: `type`, `is_paid`, `needs_review`, `due_from/to`) |
| GET | /settlements/payouts | ödemeler + beklenen/gerçekleşen fark, durum `matched|difference|unmatched` |
| GET | /settlements/desi-check | desi kontrolü: kargo faturasında siparişteki desiden yüksek faturalanan gönderiler, beklenen tutar (gerçek fatura en sık tutarı / Trendyol tarifesi) ve tahmini fazla ödeme; ürün bazında özet. İtiraz ADAYI listesidir |
| GET | /settlements/review | incelenmesi gereken hareketler ("Açıklanamayan kesinti — inceleme gerekli"; ASLA "hatalı kesinti" denmez) |
| POST | /settlements/transactions/{id}/review | `{note, resolution:"explained"|"dispute_opened"|"ignored"}` |

## Uyarılar — modül `Alerts` (okuma `dashboard.view`, kural ayarı `alerts.manage`)
| GET | /alerts | `?status=open` → `[{id,rule,severity,title,body,action_url,created_at,status}]` + `meta.unread` |
| POST | /alerts/{id}/read · /alerts/{id}/dismiss · /alerts/read-all | |
| GET/PUT | /alerts/settings | eşikler: `{low_margin_threshold_pct, target_margin_pct, return_rate_threshold_pct, shipping_increase_pct, ...}` |

## Kurulum ve demo — modül `Onboarding`, `Demo`
| GET | /onboarding | `{percent, steps:[{key:"company"|"store"|"import"|"costs"|"report",label,done,url}]}` |
| POST | /demo/start | (UYGULANDI, auth `user`) kullanıcı başına BİR yalıtılmış demo firması (is_demo=1, kendi veritabanı, abonelik gerekmez) oluşturur/açar → `me` + `demo_company_id` (aktif firma = demo). Veri: 2 mağaza (trendyol, hepsiburada; kimlik bilgisi yok), 40 ürün (üretim maliyetli + 2 maliyetsiz), ~90 gün × ~8 sipariş (iptal/iade), finans hareketleri, giderler, reklam; hepsi `ProfitService` ile hesaplanmış. Belirlenimci tohum. |
| POST | /demo/reset | (UYGULANDI, izin `settings.manage`) yalnız demo firmasında ve yalnız oluşturan kullanıcı: demo veritabanı kaldırılıp yeniden kurulur ve aynı veri yeniden üretilir → `me` |

## Abonelik — modül `Billing` (UYGULANDI; izin `billing.manage`, salt-okunur abonelikte de çalışır)
Fiyatlar **KDV hariç**. Ödeme satırı: `amount` (liste), `discount` (kupon), `vat` (%20 × (amount−discount)), `total` (tahsil edilen). Yıllık fiyat tanımlı değilse 12 × aylık. Otomatik yenileme YOK (dönemsel tek seferlik ödeme); iyzico tekrarlayan ödeme doğrulanana kadar kapalı (bayrak `billing_iyzico`).
| Yöntem | Yol | Gövde / Not |
|---|---|---|
| GET | /billing/overview | `{subscription, plans, payments:[payment], events:[...], providers:["manual","paytr"?], bank_info, paytr:{enabled,test_mode}, vat_pct, auto_renew:false, notes}` |
| GET | /billing/payments · /billing/events | ödeme ve abonelik olay geçmişi |
| POST | /billing/quote | `{plan_code, billing_period, coupon_code?}` → `{plan_code,plan_name,billing_period,amount,discount,vat,vat_pct,total,currency,coupon}` |
| POST | /billing/coupon/validate | `{code, plan_code, billing_period?}` → `{valid:true, ...quote}`; geçersiz → 422 `fields.coupon_code` |
| POST | /billing/checkout | `{plan_code, billing_period:"monthly"|"yearly", coupon_code?, provider:"manual"|"paytr"}` → ortak: `{payment_id, provider, purpose:"subscribe"|"renewal"|"upgrade", reference, quote, payment}`; manual: `+{status:"pending", bank_info, message}` (referans `P360-XXXXXX`, açıklamaya yazılır); paytr: `+{status:"pending", iframe_token, iframe_url, is_test}`. ENTERPRISE → 422 `custom_quote`. Ücretli dönemde alt pakete checkout → 422 `downgrade_requires_change_plan`. |
| POST | /billing/change-plan | `{plan_code, provider?, coupon_code?}` → `{action:"upgrade"|"downgrade_scheduled"|"downgrade_cancelled"|"checkout", ...}`. **Yükseltme**: hedef paket için yeni ödeme (checkout yanıtı); ödendiğinde yeni paket ŞİMDİ başlar ve tam dönem ücretlendirilir — eski paketin kalan günleri iade/mahsup edilmez. **Düşürme**: ödeme yok, `pending_plan` dönem sonunda housekeeping ile uygulanır. Aynı paket + bekleyen düşürme → düşürme iptal. Ücretli dönem yoksa normal checkout. |
| POST | /billing/cancel | `{reason?}` dönem sonunda iptal (`cancel_at_period_end`, durum `cancelled_active`; dönem bitene kadar kullanım sürer) · POST /billing/resume (dönem bitmeden geri al) |
| POST | /billing/enterprise-request | `{message, phone?}` → `contact_requests(kind=enterprise)`; ENTERPRISE için ödeme yok |
| POST | /billing/paytr/callback | PayTR bildirimi (`auth: webhook`, oturum/CSRF yok, form-urlencoded). İmza `base64(HMAC-SHA256(merchant_oid+salt+status+total_amount, key))` `hash_equals` ile; geçersiz → 400. Kilit altında idempotent; kayıttan sonra düz metin `OK`. Test modu ödemesi `is_test=1` kaydedilir ve **aboneliği asla aktive etmez**; eksik tahsilat → `failed` (inceleme). |

Dönem kuralları: yeni abonelikte deneme süresi devam ediyorsa ödenen dönem deneme bitiminden başlar; aynı paketin yenilemesi mevcut dönem bitiminden başlar. Aktivasyon tek kapıdan: doğrulanmış PayTR bildirimi ya da super admin havale onayı → `SubscriptionService::activateFromPayment`.
Kuponlar: `percent` (baz puan) | `amount` (kuruş, tutarı aşamaz), paket kısıtı, son kullanma, en fazla kullanım (ödeme oluşturulurken atomik rezerve; ödeme reddedilir/başarısız/24 saatte tamamlanmazsa geri alınır), firma başına bir kez, `first_payment_only`.
PayTR yapılandırması: `config billing.paytr = {merchant_id, key, salt, test_mode (varsayılan AÇIK), max_installment}`; eksikse sağlayıcı kapalı. Kart verisi hiçbir zaman saklanmaz.

## Destek — modül `Support` (UYGULANDI; izin `dashboard.view`, abonelik süresi dolmuş olsa da çalışır)
| GET/POST | /support/tickets | liste · `{subject, message, priority?:"low"|"normal"|"high"|"urgent"}` |
| GET | /support/tickets/{id} | talep + mesajlar |
| GET/POST | /support/tickets/{id}/messages | `{body}` (kapalı talebe yazmak yeniden açar) · POST /support/tickets/{id}/close |
| GET/POST | /support/access-grants | (yalnız firma sahibi, `data.manage`) `{hours:24|72, reason}` destek ekibine süreli finans ÖZETİ erişimi · DELETE /support/access-grants/{id} geri al |

## KVKK / veri — modül `Data` (UYGULANDI; izin `data.manage`, yalnız firma sahibi; abonelikten bağımsız) — ayrıntı `docs/KVKK.md`
| POST | /data/export | firma verisinin tamamı (zip: tablo başına CSV, sırlar hariç) → `{export_id, status:"queued", ...}` |
| GET | /data/exports · /data/exports/{id} | durum `{id,status,size_bytes,tables,created_at,finished_at,expires_at,download_url}` |
| GET | /data/exports/{id}/download | zip (24 saat geçerli; sonra 410) |
| POST | /data/delete-company | `{confirm_name}` birebir firma adı → `{ok, deleted_at, purge_after}`; firma `deleted`, 30 gün sonra veritabanı kaldırılır |

## Super Admin — `/api/v1/admin/*` (UYGULANDI; auth `superadmin`; her değişiklik `audit_log`'a actor_type `superadmin`)
| Yöntem | Yol | Not |
|---|---|---|
| GET | /admin/metrics | `{users, companies, subscriptions:{active,trialing,past_due,cancelled,expired}, mrr, arr, plan_distribution, churn_30d_pct, churned_30d, revenue_30d, pending_manual_payments, open_tickets}` — MRR: demo olmayan, etkin `active` aboneliklerin paket fiyatının aylık eşdeğeri (KDV hariç); ARR = 12 × MRR; churn = son 30 günde ücretliden `expired`'a düşen / (aktif + düşen) |
| GET | /admin/companies | `?q=&status=&plan=&is_demo=&page=` (ad, slug, vergi no, kullanıcı e-postası) |
| GET | /admin/companies/{id} | firma, üyeler, abonelik, ödemeler, olaylar, talepler, entegrasyon olayları; **finans verisi YOK** — yalnız etkin destek erişimi varken `financial_summary` (daily_summary toplamları; görüntüleme denetime yazılır) |
| POST | /admin/companies/{id}/suspend · /activate · /restore | `{reason}` (askıya almada zorunlu); restore: silinmiş ve veritabanı kaldırılmamış firma |
| PUT | /admin/companies/{id}/subscription | `{reason (zorunlu), plan_code?, status?, billing_period?, extend_days?, current_period_end?, trial_ends_at?, custom_limits?:{stores,orders_per_month,users,companies}|null}` |
| GET/POST | /admin/plans · PUT/DELETE /admin/plans/{code} | fiyatlar ondalık string (KDV hariç), limitler, özellikler; kullanımda olan paket silinmez, pasifleşir |
| GET/POST | /admin/coupons · PUT/DELETE /admin/coupons/{code} | `{code, kind:"percent"|"amount", value, plan_codes?, max_redemptions?, valid_until?, first_payment_only?, active?}` |
| GET | /admin/payments | `?status=&provider=&company_id=&q=` |
| POST | /admin/payments/{id}/approve · /reject | yalnız `manual` + `pending`; approve `{note?, bank_reference?}` → aktivasyon; reject `{reason}` |
| GET | /admin/users · POST /admin/users/{id}/disable · /enable | kendini devre dışı bırakamaz |
| GET | /admin/tickets · /admin/tickets/{id} · POST /admin/tickets/{id}/messages `{body, status?}` · PUT /admin/tickets/{id} `{status?, priority?}` · GET /admin/support-access-grants | |
| GET | /admin/integration-errors (= /admin/integration-events) | `?level=error,warning&company_id=&code=` |
| GET | /admin/jobs · POST /admin/jobs/{id}/retry | yalnız `dead` iş yeniden denenir |
| GET | /admin/health | `{db, queue:{backlog, scheduled, running, dead, oldest_queued_age_seconds, stale_running}, mail:{pending, failed, failed_24h}, disk:{free_bytes,total_bytes,free_pct}, integration_errors_24h, maintenance, ok}` |
| GET/PUT | /admin/maintenance | `{enabled, message?}` |
| GET | /admin/feature-flags · PUT/DELETE /admin/feature-flags/{key} | `{enabled, rule?:{companies:[id],plans:[code]}, description?}` |
| GET | /admin/audit | `?company_id=&user_id=&actor_type=&action=(önek)&date_from=&date_to=` |
| GET | /admin/contact-requests | `?kind=enterprise` |
CLI: `php bin/create-superadmin.php <e-posta> "<Ad>" [şifre]` (super admin = `users.is_superadmin`). Yedek: `bin/backup.php`, `bin/restore.php`.

## KOBIFIX360 entegrasyonu — `/api/integration/v1/*` (UYGULANDI; HMAC imzalı, `contracts/` altında JSON şemaları)
Anahtar yönetimi (firma sahibi, oturumlu): `GET/POST /api/v1/integration/keys`, `POST /api/v1/integration/keys/{id}/rotate`, `DELETE /api/v1/integration/keys/{id}`.
İmzalı uçlar: `GET /ping`, `POST /sso`, `GET /sso/consume?ticket=` (tarayıcı), `POST /products|/costs|/orders` (≤500 öğe), `GET /schema/{kind}`, `GET /profit/summary`.
Bkz. `docs/INTEGRATION_KOBIFIX360.md`.


## Promosyon kârlılığı (izin `pricing.use`, özellik `pricing`)
| Yöntem | Yol | Açıklama |
|---|---|---|
| POST | /promotions/commission-tariff/import | multipart `file` (Trendyol Ürün Komisyon Tarifeleri .xlsx), isteğe bağlı `store_id` (tek Trendyol mağazasında otomatik). Yanıt: `import_id, rows, matched, warnings` |
| POST | /promotions/import | aynı, dosya türü (komisyon tarifesi / avantajlı etiket) başlıklardan tanınır |
| GET | /promotions/analysis | `kind=commission_tariff|advantage_label`; yapı aşağıdakiyle aynı, seçeneklerde `title`, `commission_basis` (tariff/current) |
| GET | /promotions/commission-tariff | son yüklemenin analizi (`store_id`, `import_id` isteğe bağlı): ürün başına dönemler → 4 aralık seçeneği (fiyat, komisyon, kâr dökümü, `best`, `is_current`, `below_target`) |


## Buybox (izin `pricing.use`, özellik `pricing`)
| Yöntem | Yol | Açıklama |
|---|---|---|
| GET | /buybox | son buybox durumu (`store_id` isteğe bağlı): özet (winning, losing, single, competitive, losing_profitable, win_rate_pct) ve ürün satırları (sıra, buybox fiyatı, liste fiyatında ve buybox fiyatında kâr) |
| POST | /buybox/refresh | Trendyol'dan yenilemeyi kuyruğa alır (`store_id` isteğe bağlı) |
| GET | /buybox/quote | `barcode`, `price`: verilen fiyatta birim kâr |
