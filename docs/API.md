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
| GET | /costs/missing | maliyeti eksik ürünler + etkilediği sipariş sayısı/ciro |
| GET | /costs/changes | maliyet değişim raporu (filtrelerle) |

## Siparişler — modül `Orders` (izin `orders.view`)
| GET | /orders | filtreler + `status`, `profit_status` (ESTIMATED…), `profitability=loss|low|healthy|missing`, `sort` → satır: `{id,order_number,order_date,marketplace,store_id,store_name,status,status_label,items:[{name,sku,barcode,qty}],item_count,sales_incl_vat,net_sales,product_cost,commission,shipping,ad_cost,other_costs,contribution_profit,margin_pct,profit_status,profit_status_label,flags:[]}` + `meta.totals` (aynı alanların toplamı, eksik veriler hariç) |
| GET | /orders/{id} | `{order:{...}, lines:[{...line + profit}], profit:{totals..., status, missing, flags, trace:[{component,component_label,amount,basis:"actual"|"estimated"|"rule"|"allocated",refs,note,line_id}], history:[...]}, transactions:[{id,type,type_label,raw_type,amount,tx_date,due_date,payment_date,is_paid,description,needs_review}]}` |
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
| GET | /settlements/review | incelenmesi gereken hareketler ("Açıklanamayan kesinti — inceleme gerekli"; ASLA "hatalı kesinti" denmez) |
| POST | /settlements/transactions/{id}/review | `{note, resolution:"explained"|"dispute_opened"|"ignored"}` |

## Uyarılar — modül `Alerts` (okuma `dashboard.view`, kural ayarı `alerts.manage`)
| GET | /alerts | `?status=open` → `[{id,rule,severity,title,body,action_url,created_at,status}]` + `meta.unread` |
| POST | /alerts/{id}/read · /alerts/{id}/dismiss · /alerts/read-all | |
| GET/PUT | /alerts/settings | eşikler: `{low_margin_threshold_pct, target_margin_pct, return_rate_threshold_pct, shipping_increase_pct, ...}` |

## Kurulum ve demo — modül `Onboarding`, `Demo`
| GET | /onboarding | `{percent, steps:[{key:"company"|"store"|"import"|"costs"|"report",label,done,url}]}` |
| POST | /demo/start | kullanıcıya ait yalıtılmış demo firması oluşturur/açar → `me` (aktif firma = demo) |
| POST | /demo/reset | demo verisini sıfırla |

## Abonelik — modül `Billing` (izin `billing.manage`, salt-okunur abonelikte de çalışır)
| GET | /billing/overview | abonelik + ödeme geçmişi + olaylar + mevcut sağlayıcılar `providers:["manual","paytr"?]` + havale bilgisi |
| POST | /billing/checkout | `{plan_code, billing_period, coupon_code?, provider:"manual"|"paytr"}` → manual: `{payment_id, status:"pending", bank_info, reference}` ; paytr: `{payment_id, iframe_token}` |
| POST | /billing/coupon/validate | `{code, plan_code}` → indirimli tutar |
| POST | /billing/change-plan | `{plan_code}` yükseltme → yeni ödeme; düşürme → dönem sonunda (`pending_plan`) |
| POST | /billing/cancel | dönem sonunda iptal · POST /billing/resume |
| POST | /billing/paytr/callback | PayTR bildirimi (imza doğrulamalı, `auth: webhook`) |

## Destek
| GET/POST | /support/tickets | kullanıcı tarafı talepler |
| GET/POST | /support/tickets/{id}/messages | |
| POST | /support/access-grants | `{hours:24|72, reason}` firma sahibi destek ekibine süreli veri erişimi verir · DELETE iptal |

## KVKK / veri — (izin `data.manage`, yalnız firma sahibi)
| POST | /data/export | firma verisinin tamamı (zip: CSV'ler) → `{export_id}` |
| POST | /data/delete-company | `{confirm_name}` → firma silinir (30 gün içinde geri alınabilir işaretleme, sonra veritabanı kaldırılır) |

## Super Admin — `/api/v1/admin/*` (auth `superadmin`; her işlem `audit_log`'a)
`GET /admin/metrics` (kullanıcı, firma, aktif/deneme/iptal abonelik, MRR, ARR, paket dağılımı, churn %), `GET /admin/companies` (+arama), `GET /admin/companies/{id}` (finans verisi YOK — yalnız aktif support_access_grant varsa özet), `POST /admin/companies/{id}/suspend|activate`, `PUT /admin/companies/{id}/subscription` (manuel aktivasyon / uzatma / özel limit), `GET/POST/PUT /admin/plans`, `GET/POST/PUT /admin/coupons`, `GET /admin/payments` + `POST /admin/payments/{id}/approve|reject` (manuel havale), `GET /admin/users` + `POST /admin/users/{id}/disable|enable`, `GET/POST /admin/tickets`, `GET /admin/integration-errors`, `GET /admin/jobs` + `POST /admin/jobs/{id}/retry`, `GET /admin/health`, `GET/PUT /admin/maintenance`, `GET/PUT /admin/feature-flags`, `GET /admin/audit`.

## KOBIFIX360 entegrasyonu — `/api/integration/v1/*` (HMAC imzalı, `contracts/` altında JSON şemaları)
Bkz. `docs/INTEGRATION_KOBIFIX360.md`.
