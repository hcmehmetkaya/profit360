> **Gerçek veri doğrulaması (HİKWO, 2026-12-01):**
> - ✅ Trendyol finans yanıtında `transactionType` yerelleştirilmiş (Türkçe) gelir: "Satış", "İndirim", "Kupon". Sınıflandırma sorgulanan İngilizce türe göre yapılır.
> - ✅ Satıcı kuponu sipariş kaleminde değil, hakedişte "Kupon" kesintisi olarak gelir → PE-1.1.0 satıcı gelirini hakedişten alır.
> - ✅ Satırdaki `amount`/`price` ve `discount` BİRİM başınadır (sipariş 11892951781, Trendyol paneliyle karşılaştırıldı).
> - ✅ Kesinti faturaları yanıtta Türkçe tür etiketi taşır (Platform Hizmet Bedeli, Kargo Fatura, Komisyon Faturası, Virman Ödemesi, E-ticaret Stopajı, Termin Gecikme Bedeli, …) → `label_types`.
> - ✅ Kargo faturası kalemleri: `GET /integration/finance/che/sellers/{sid}/cargo-invoice/{faturaNo}/items?page=0&size=500` (size yalnız 500/1000) → `{content:[{shipmentPackageType, parcelUniqueId, orderNumber, amount, desi}]}`.
> - ⏳ commissionAmount KDV dahil mi; kargo kalemi KDV dahil mi (fatura toplamıyla otomatik doğrulanıyor).

# Pazaryeri veri eşlemesi (Trendyol · Hepsiburada)

Kaynak: uç noktalar, kimlik başlıkları, pencereler, sayfalama, alan yedekleri ve 429 davranışı KOBIFIX360 üretim entegrasyonlarından
(`trendyol.php`, `hepsiburada.php`) alınmıştır. Resmî dokümantasyon (developers.trendyol.com / developers.hepsiburada.com) bu ortamdan
erişilemedi; KOBIFIX'te kullanılmayan hiçbir alan **varsayılan olarak** okunmaz. Anlamı belirsiz her şey ayarlanabilir.

**Tek düzenleme noktası:** `src/Modules/Marketplace/MarketplaceMapping.php` (`DEFAULTS`). Ezme sırası: varsayılan → `config.php`
`marketplace.mapping.<pazaryeri>` → firma ayarı `tenant_settings.marketplace_mapping = {"trendyol": {...}}`. Değişiklik sonrası
`POST /stores/{id}/sync` ile yeniden çekin (ham kayıt değişmediyse siparişler yeniden yazılmaz; finans hareketleri güncellenir).

## Genel kurallar
- 1 PROFIT360 siparişi = 1 paket: Trendyol `shipmentPackageId` (yedek `id`), Hepsiburada `packageNumber`. HB'de henüz paketlenmemiş kalemler
  `"O" + orderNumber` anahtarıyla geçici sipariştir; paket gelince geçici kaydın **adı değişir** (aynı sipariş kimliği, kullanım sayacı artmaz) ya da
  taşınan kalemler geçici kayıttan silinir. Başka pakette bulunan kalem geçici kayda yeniden eklenmez → çift sayım yok.
- Para → `Money::parse` ile kuruş (float aritmetiği yok). HB para nesneleri `{amount, currency}` okunur.
- İşaret: satıcı açısından `credit − debt` (Trendyol), `isIncome=false → −` (HB). **PAYMENT** ödeme emri satıcıya giren nakittir: `+`.
- Benzersizlik: `fin_transactions (store_id, source, external_id, type)`; satış satırından türetilen komisyon aynı `external_id` + `COMMISSION` türüdür.
- Bilinmeyen tür → tutar işaretine göre `OTHER_DEDUCTION` / `OTHER_CREDIT` + `needs_review=1` (Hakediş → İnceleme ekranı).
- KVKK: ham yük (`raw_records`) değiştirilmeden saklanır, **yalnız** kişisel alanlar (ad, e-posta, telefon, açık adres, T.C./vergi no) `[kvkk]` ile
  maskelenir; adres nesnelerinde il/ilçe/ülke kalır. `orders` yalnız `customer_city` tutar.
- Elle iade düzeltmesi (change_log `order_line`): kullanıcının `returned_qty` değeri korunur, pazaryeri daha yüksek iade bildirirse o alınır;
  `return_resellable` ingest tarafından hiç yazılmaz.

## Trendyol
| Konu | Eşleme |
|---|---|
| Sipariş | `GET /integration/order/sellers/{sid}/v2/orders` (404 → v1 `/orders`, seçim mağaza imlecinde), `startDate/endDate` ms, `size=200`, 14 günlük pencere, geriye en çok 29 gün (Order V2 sınırı). Daha eski geçmiş: finans kayıtları + Excel aktarımı. |
| Tarih | ms değerleri Türkiye saatiyle kodlu → GMT olarak okunur (KOBIFIX `ty_dt`). |
| Durum | Created/Awaiting→CREATED, Picking/Invoiced→PROCESSING, Shipped/AtCollectionPoint→SHIPPED, Delivered→DELIVERED, UnDelivered→UNDELIVERED, Cancelled/UnSupplied/UnPacked→CANCELLED (kalemler iptal), Returned→RETURNED |
| Birim fiyat (KDV dahil) | `lineGrossAmount`/`amount` ÷ adet; yoksa `price`/`lineUnitPrice` |
| İndirim | `lineSellerDiscount` → satıcı, `lineTyDiscount` → pazaryeri; yalnız toplam `discount` varsa `aggregate_discount_funded_by` (varsayılan seller) |
| SKU | `stockCode` → `merchantSku` → `sku`; alan adını değer olarak gönderdiğinde ("merchantSku") yok sayılır |
| Kalem kimliği | `id` / `lineId`; yoksa `bc:<barkod>:<sıra>` |
| İl / kargo / teslim | `shipmentAddress.city`, `cargoProviderName`, `packageHistories[status=Delivered].createdDate` |
| Finans | `/integration/finance/che/sellers/{sid}/settlements` ve `/otherfinancials`, `transactionType` başına, 15 günlük pencere, `size=500`; artımlıda 7 gün, günde bir kez 45 gün geriye taranır (ödeme emri sonradan dolar). |
| Sale/Return/Discount/DiscountCancel/Coupon/CouponCancel | SALE/RETURN/DISCOUNT/DISCOUNT_CANCEL/COUPON/COUPON_CANCEL (gelir tarafı, kârda kullanılmaz) + `commissionAmount` → COMMISSION (işaret `commission_sign`) |
| Stoppage | WITHHOLDING · PaymentOrder → PAYMENT (+, `payment_ref = paymentOrderId`, payouts satırı) |
| DeductionInvoices | açıklama kalıpları: iade+kargo→RETURN_SHIPPING, kargo/gönderi/desi→SHIPPING, reklam/sponsorlu→AD_SPEND, hizmet/işlem bedeli→SERVICE_FEE, ceza/gecikme/termin→PENALTY, komisyon→COMMISSION (**incelemeye düşer**), diğer → OTHER_DEDUCTION + inceleme |
| Ödeme durumu | `paymentDate` → `due_date`; `paymentOrderId` doluysa `is_paid=1`, `payment_date = paymentDate` |

## Hepsiburada
| Konu | Eşleme |
|---|---|
| Uç noktalar | OMS `oms-external[-sit]`: açık kalemler `/orders/merchantid/{mid}` (offset ≤5000, limit 100), paketler `/packages/merchantid/{mid}` (limit 10, ≤2000), durumlar `/packages/merchantid/{mid}/{shipped,delivered,undelivered}` + `/orders/merchantid/{mid}/cancelled` (günlük `begindate/enddate`), detay `/orders/merchantid/{mid}/ordernumber/{no}`. Finans `mpfinance-external[-sit]` `/transactions/merchantid/{mid}` (`OrderDateStart/End`, 15 gün, limit 100, ≤50 sayfa). Kimlik: Basic `merchantId:servisAnahtarı` + User-Agent = entegratör kullanıcı adı. Test ortamı: mağazada `is_test_env`. |
| Durum | Open→CREATED, Packaged→PROCESSING (zayıf: ileri durumu geri almaz), Shipped/Delivered/Undelivered, iptal kalemleri → `cancelled_qty = qty`, tüm kalemler iptalse CANCELLED. Durum listeleri son başarılı tarihten 7 gün geriye taranır (KOBIFIX 2 gün; geç iptaller için genişletildi). |
| Kalem | `unitPrice/price/merchantUnitPrice` birim (KDV dahil), `totalPrice/merchantTotalPrice` satır; fark → `price_gap_funded_by` (varsayılan seller) indirimi; `commission` tutarı → `commission_bp = commission / satır toplamı` (tahmin için; gerçek komisyon finanstan) ; SKU `merchantSKU`, barkod `productBarcode`, kimlik `id/lineItemId` |
| Finans türü | `transactionType + transactionTypeCategory` metninde kalıp: stopaj→WITHHOLDING, iade+kargo→RETURN_SHIPPING, komisyon→COMMISSION, kargo→SHIPPING, hizmet→SERVICE_FEE, reklam→AD_SPEND, ceza→PENALTY, ödeme→PAYMENT (inceleme), iade→RETURN, indirim/kampanya/kupon→DISCOUNT (inceleme), satış/sipariş→SALE; diğer → OTHER_* + inceleme |
| Tutar | `amount_field` (varsayılan `amount`), işaret `isIncome`; `packageNumber` ile pakete, yoksa sipariş no ile eşleşir; `sku` kalemden barkoda çevrilir. |
| İade adedi | RETURN hareketindeki `quantity` → kalem `returned_qty` (yalnız artırır; `infer_returns_from_finance`) |

## Senkronizasyon
`marketplace.sync {store_id, kind: full|orders|finance, trigger}` · imleç `stores.sync_cursor` · 40 sn zaman kutusu (`marketplace.sync_seconds`), dolunca
aynı `sync_runs` satırıyla devam işi · aktif mağazalar 30 dakikada bir (`marketplace.sync_all`) · ilk pencere `sync_from` (varsayılan 90 gün).
Kimlik hatası → `stores.status='auth_failed'` (zamanlanmış senkron atlar; kimlik güncellenince/test başarılı olunca `active`),
`store.sync_failed.v1 {store_id, kind, message, auth_failed}` (3 ardışık hatada da), temizlenmiş `integration_events`. HTTP: 429/5xx ve ağ
hatalarında 4 deneme, üstel bekleme (1,2 sn → …, `Retry-After`'a uyar), mağaza başına istek aralığı (`min_interval_ms`).

## Doğrulanmalı (HİKWO gerçek verisiyle)
1. **Trendyol `discount` (toplam)**: yalnız bu alan geldiğinde kimin karşıladığı — varsayılan satıcı (`aggregate_discount_funded_by`). Bölünmüş alanlar varken `discount = lineSellerDiscount + lineTyDiscount` mı?
2. **Trendyol `amount` / `lineGrossAmount`**: indirim öncesi satır brütü mü (KOBIFIX böyle kabul ediyor)? `price` indirim öncesi birim mi?
3. **Trendyol KDV oranı**: satırda KDV oranı alanı (aday: `vatBaseAmount`) — doğrulanınca `vat_rate_fields: ["vatBaseAmount"]`; o zamana dek ürünün KDV'si / %20.
4. **Trendyol `commissionAmount`**: KDV dahil mi (`commission_vat_included`, varsayılan evet)? İşareti Return/Discount/Coupon satırlarında iade (+) mi (`commission_sign`)? Sale'de `credit − commissionAmount = sellerRevenue` tutmazsa hareket incelemeye düşer.
5. **Trendyol Sale `credit`**: satıcı indirimi sonrası tutar mı (fikstürde öyle)? Kupon/indirim satırlarıyla çift sayım olup olmadığı (gelir tarafı kârı etkilemez, `revenue_mismatch` bayrağını etkiler).
6. **DeductionInvoices açıklamaları**: gerçek metinlerle kalıp listesi; tutarlar KDV dahil mi (`deduction_vat_included`); "komisyon" faturaları satış komisyonuyla mükerrer mi (şu an incelemeye düşüyor).
7. **ProvisionPositive/Negative, CashAdvance, WireTransfer, IncomingTransfer, ReturnInvoice, CommissionAgreementInvoice, FinancialItem**: anlamları; şimdilik OTHER_* + inceleme.
8. **PaymentOrder**: `debt` mi `credit` mi taşıyor (ters işaret varsayımı `invert`), `paymentOrderId` settlement satırlarında ödeme sonrası mı doluyor.
9. **Trendyol `UnPacked`**: bölünen paket her zaman yeni paket(ler)le mi geliyor (eski paket iptal sayılıyor, `unpacked_as_cancelled`)?
10. **Trendyol kalem `id`**: V2'de mevcut ve paketler arasında benzersiz mi?
11. **HB finans `transactionType` / `transactionTypeCategory` gerçek değerleri** → `finance_types` birebir tablosu doldurulmalı (kalıplar geçici).
12. **HB `amount` vs `netAmount`** ve ücretlerin KDV dahil olup olmadığı (`amount_field`, `fee_vat_included`); `isIncome` her kayıtta var mı.
13. **HB birim fiyat − satır toplamı farkı**: satıcı mı pazaryeri mi karşılıyor (`price_gap_funded_by`); `merchantUnitPrice` alanının anlamı.
14. **HB `commission`** satırda KDV dahil mi; oran türetimi doğru mu.
15. **HB iade**: claims API KOBIFIX'te yok; iade adedi finans `quantity`'sinden çıkarılıyor — kısmi/çok parçalı iadelerde doğrulanmalı. HB finans `sku` alanı satıcı SKU'su mu HB SKU'su mu.
16. **HB ödeme**: ödeme (payout) referansı içeren bir alan var mı; yoksa payouts yalnız PAYMENT olarak sınıflanan hareketlerden oluşur.
17. **HB finans pencere filtresi** sipariş tarihine göre: geç ödenen siparişler için 14/60 günlük geri tarama yeterli mi.
18. Hepsiburada açık listede görünüp sonra kaybolan "O" kayıtlar (paketlenmeden iptal) yalnız iptal listesiyle kapanıyor — KOBIFIX bunları siliyordu; gerçek veride kalıntı kalıp kalmadığı kontrol edilmeli.


## Trendyol "Ürün Komisyon Tarifeleri" Excel'i (HİKWO, 01.12.2026 dışa aktarımı ile doğrulandı)
- Sayfa: `KomisyonTarifeleriÜrünleri`, 38 sütun. Aralıklar: `1.Fiyat Alt Limit` (1. aralık: bu ve üstü), `2.Fiyat Üst/Alt`, `3.Fiyat Üst/Alt`, `4.Fiyat Üst Limiti` (4. aralık: bu ve altı).
- Dönem blokları: `Tarih aralığı (3 Gün)` ve `Tarih aralığı (4 Gün)`, her birinin ardından 4 × `N.KOMİSYON` (başlıklar tekrar ettiği için konumla okunur). Boş blok = o dönem yok.
- `KOMİSYONA ESAS FİYAT` = `Müşterinin Gördüğü Güncel Fiyat` (TSF − sepette indirim vb.); aralık sınırları bu fiyat içindir. `GÜNCEL TSF` satıcının girdiği satış fiyatı.
- Satıcının dolduracağı sütunlar (`YENİ TSF (FİYAT GÜNCELLE)`, `Tarife Seçimi`) dışa aktarımda boş; geri yükleme biçimi doğrulanmadığı için Profit360 bu dosyayı üretmez.


## Trendyol "Avantajlı Ürün Etiketleri" Excel'i (HİKWO, 01.12.2026 dışa aktarımı ile doğrulandı)
- Sayfa: `YıldızlıÜrünEtiketleri`, 22 sütun. Tutarlar virgüllü metin ("185,07").
- `1 YILDIZ ÜST/ALT FİYAT` (Avantaj), `2 YILDIZ ÜST/ALT FİYAT` (Çok Avantaj), `3 YILDIZ ÜST FİYAT` (Süper Avantaj: bu ve altı). Sınırlar müşterinin gördüğü fiyat içindir.
- `KOMİSYON TARİFESİ` Var/Yok. Dosyada komisyon oranı ve dönem YOK; Trendyol ekranındaki yıldız komisyonları ürünün komisyon tarifesi aralıklarıyla aynıdır (Taş Mix: %14,5 / %12,9 / %11,4 = tarife 2./3./4. aralık).


## Trendyol "Flaş Ürünler" Excel'i (HİKWO, 01.12.2026 dışa aktarımı ile doğrulandı)
- Sayfa: `TeklifÜrünleri`, 22 sütun. Her satır bir teklif (ürün × gün): `24 Saat Fiyat`, `24 Saat Flaş Başlangıç/Bitiş Tarihi` ("02/12/2026 00:00"), 3 saatlik sütunlar boş olabilir.
- `Mevcut Fiyat` (TSF), `Müşterinin Gördüğü Fiyat`, `Mevcut Komisyon`. Flaş komisyonu YOK; Trendyol ekranındaki flaş komisyonu ürünün komisyon tarifesi aralığıyla aynı (216,82 TL → 3. aralık %10,1).
- Aynı ürünün günlere göre fiyatı değişebilir (HİKWO: 61 üründen 18'i).


## Trendyol Ürün Buybox Kontrol Servisi (resmî doküman: developers.trendyol.com "Ürün Buybox Kontrol Servisi")
- `POST /integration/product/sellers/{sellerId}/products/buybox-information`, gövde `{"barcodes": [...]}` (en çok 10), dakikada 1000 istek.
- Yanıt `buyboxInfo[]`: `barcode`, `buyboxOrder`, `buyboxPrice`, `hasMultipleSeller`. `secondBuyboxPrice` / `thirdBuyboxPrice` dokümanda yok, üçüncü taraf kaynaklara göre üretimde gelebiliyor → yalnız varsa kullanılır.
- **HİKWO hesabında doğrulandı (02.12.2026):** gövde `{"barcodes": [...]}` çalışıyor; 175 barkod; yanıt alanları yalnız `barcode, buyboxPrice, buyboxOrder, hasMultipleSeller`.
- `buyboxPrice` = müşterinin gördüğü fiyat (sepette indirim düşülmüş): 379,05 = 399 × 0,95; 664,05 = 699 × 0,95. Kendi kârınız da müşterinin gördüğü fiyattan hesaplanmalı.
