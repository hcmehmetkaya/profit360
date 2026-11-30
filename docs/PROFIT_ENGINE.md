# Profit Engine — hesaplama spesifikasyonu (PE-1.0.0)

Kaynak: `src/Modules/ProfitEngine/ProfitEngine.php` (saf), `ProfitService.php` (DB), testler `tests/Unit/ProfitEngineTest.php`, `tests/Integration/ProfitPersistenceTest.php`.

## 1. Sayı modeli
- Para: **kuruş, tam sayı** (`int`, DB'de `BIGINT`). Oran: **baz puan** (%1 = 100). Kayan nokta yok.
- Yuvarlama: yarım-yukarı, sıfırdan uzağa (`Money::mulDiv`). KDV ayrıştırma kayıpsız: `exVat(g) + vatOf(g) = g`.
- Dağıtım (sipariş seviyesindeki giderin kalemlere bölünmesi): en büyük kalan yöntemi — toplam kuruşu kuruşuna korunur.

## 2. Gelir (sipariş kalemlerinden)
Her kalem için `q` adet, `c` iptal, `r` iade, `k = q − c − r` elde kalan:
| Alan | Formül |
|---|---|
| Brüt satış (KDV dahil) | `birim_fiyat × q` |
| Satıcı geliri, KDV dahil (`sales_incl_vat`) | `(brüt − satıcı_indirimi) × k / q` (kuruş korunarak dağıtılır) |
| Hesaplanan KDV (`output_vat`) | `sales_incl_vat − net_sales` |
| **Net satış, KDV hariç** (`net_sales`) | `sales_incl_vat / (1 + KDV)` |
- **Pazaryeri tarafından karşılanan indirim satıcı gelirini azaltmaz** (pazaryeri satıcıya öder); satıcı indirimi ve satıcı kuponları azaltır. Hangi indirimin kimin tarafından karşılandığı adaptörde belirlenir (bkz. `docs/MARKETPLACE_MAPPING.md`).
- Hakedişteki SALE / RETURN / DISCOUNT / COUPON hareketleri **gelir olarak ikinci kez sayılmaz**; yalnız doğrulama için kullanılır: satış hakedişleri toplamı satıcı gelirinden toleranstan (varsayılan 1,00 ₺) fazla saparsa `revenue_mismatch` işareti → inceleme.

## 3. Giderler (KDV hariç)
| Bileşen | Gerçek kaynak (öncelikli) | Yoksa tahmin (işaretli) |
|---|---|---|
| Ürün maliyeti | — (her zaman maliyet sürümü) | **Tahmin yok.** Maliyet yoksa sipariş `INCOMPLETE`, kâr `null` |
| Komisyon | `COMMISSION` hareketleri (iadeler pozitif) | `oran × matrah`; matrah `commission_base`: satıcı indirimi sonrası (varsayılan) / tüm indirimler sonrası / brüt. Oran: kalem → ürün listesi → mağaza kuralı → firma kuralı |
| Kargo | `SHIPPING` | paket başı `shipping_estimate` (yalnız gönderilen siparişte) |
| Hizmet bedeli | `SERVICE_FEE` | sipariş başı `service_fee_estimate` |
| Ambalaj (sipariş başı) | — | `packaging_per_order` (ürün maliyetindeki ambalaja ek) |
| İade gideri | `RETURN_SHIPPING` + yeniden satılamayan iadelerin maliyeti + `return_handling_cost` | iade başı `return_shipping_estimate` |
| Reklam | `AD_SPEND` hareketleri + manuel/aktarılan reklam (gün × mağaza [× ürün]) satış payına göre dağıtılır | — |
| Diğer doğrudan | `PENALTY`, `OTHER_DEDUCTION` (−), `OTHER_CREDIT` (+) | — ; sınıflandırılamayan kesinti `unclassified_deduction` işareti |
- Pazaryeri kesinti tutarları varsayılan olarak **KDV dahil** kabul edilir (`fees_include_vat`, `fee_vat_bp` = %20) ve KDV'si indirilecek KDV olduğu için kâr hesabına KDV hariç girer. Bu varsayım HİKWO faturalarıyla doğrulanmalıdır (bkz. TEST_REPORT).
- Bir kural tanımlı değilse ve gerçek hareket de yoksa (ör. kargo tahmini yok) sipariş **INCOMPLETE** olur; eksik kural `missing` listesinde görünür. Bilinmeyen değer sıfır sayılmaz.

## 4. Vergi ve nakit — kârdan ayrılır
- **Stopaj** (`WITHHOLDING`, e-ticaret stopajı): gider DEĞİLDİR; gelir/kurumlar vergisinden mahsup edilebilir alacaktır. `withholding` alanında ayrıca raporlanır, beklenen hakedişi azaltır.
- **Ödeme** (`PAYMENT`): nakit hareketidir, kârı etkilemez. `paid_amount`.
- **Beklenen hakediş** (`expected_payout`): gerçek hakediş hareketi varsa tüm hareketlerin net toplamı (KDV dahil, stopaj dahil); yoksa tahmini: `sales_incl_vat − (komisyon + kargo + hizmet + diğer)·(1+KDV) − tahmini iade kargosu`.
- Kâr ≠ tahsilat ≠ nakit akışı: Dashboard'da ayrı kartlar.

## 5. Katkı ve faaliyet kârı
- **Katkı kârı** = net satış − (ürün maliyeti + komisyon + kargo + hizmet + ambalaj + iade + reklam + diğer doğrudan). Marj = katkı kârı / net satış.
- **Faaliyet kârı** (dönem) = Σ katkı kârı − genel giderler (KDV hariç) − siparişe dağıtılamayan reklam.
- Toplamlarda `INCOMPLETE` siparişler kâr toplamına **katılmaz**, sayıları ayrıca gösterilir (veri kalitesi notu).

## 6. Durumlar
| Durum | Koşul |
|---|---|
| `INCOMPLETE` Eksik verili | maliyet, ürün eşleşmesi ya da zorunlu kural eksik |
| `ESTIMATED` Tahmini | en az bir bileşen tahmin, ya da hiç hakediş hareketi yok |
| `FINALIZED` Kesinleşmiş | tüm giderler gerçek hareketlerden |
| `RECONCILED` Mutabakatı tamamlanmış | kesinleşmiş + hareketler ödenmiş + ödenen ≈ beklenen (tolerans içinde) |
İşaretler: `revenue_mismatch`, `payout_mismatch`, `unclassified_deduction` → Hakediş Merkezi'nde "inceleme gerekli" (asla "hatalı kesinti" olarak sunulmaz).

## 7. Maliyetin zamanı
- Maliyet sürümleri değişmezdir (`cost_versions`). Sipariş, **sipariş tarihinde geçerli** sürümü kullanır (`valid_from ≤ order_date`, en yeni).
- Yeni maliyet varsayılan olarak "şimdi"den geçerlidir → geçmiş siparişler etkilenmez.
- Ürünün ilk maliyeti tüm geçmişe uygulanır (aktarılmış geçmiş siparişlerin kârı hesaplanabilsin).
- Geçmişe dönük düzeltme: `costs.retroactive` izni + gerekçe; `is_correction=1`, `change_log`, etkilenen siparişler yeniden hesaplanır, eski hesap sürümleri saklanır. İki tür:
  - **Tarihli düzeltme** (başlangıç X): X'ten bir sonraki maliyet kaydına kadar olan dönemi düzeltir (ör. "geçen ayın faturası farklıydı"); sonraki kayıtlar korunur.
  - **Tüm geçmiş düzeltmesi** (panelde "Önceki maliyet hatalıydı — tüm geçmiş siparişlere uygula"; başlangıç `2000-01-01`): kendisinden önce girilmiş **bütün** kayıtları geçersiz kılar; kendisinden sonra girilen kayıtlar geçerli kalır.
- Bu seçim kuralı tek yerde tanımlıdır: `ProfitService::EFFECTIVE_COST_SQL` (sipariş hesabı, güncel maliyet ve maliyet geçmişi aynı kuralı kullanır).

## 8. İzlenebilirlik ve mükerrerlik
- Her hesap: `engine_version`, `input_hash` (girdi aynıysa yeni sürüm yazılmaz), `calc_version`, `reason`, `trace[]` (bileşen, tutar, `basis`: actual/estimated/rule/allocated, kaynak hareket kimlikleri, açıklama).
- Hareketler `(store, source, external_id, type)` ile benzersiz; siparişler `(store, external_key)`; ham veri `raw_records` (hash).
- Özet tablo (`daily_summary`) ilgili gün × mağaza için silinip yeniden yazılır (idempotent).

## 9. Sürümleme
Motor davranışı değişirse `VERSION` artırılır; tüm geçmiş hesaplar eski sürüm etiketiyle kalır, toplu yeniden hesap `profit.recalculate_range` ile kontrollü yapılır ve CHANGELOG'a yazılır.
