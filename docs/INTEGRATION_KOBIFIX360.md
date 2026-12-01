# KOBIFIX360 ↔ PROFIT360 entegrasyonu (Integrated Mode) — v1

Bu belge PROFIT360 tarafında **uygulanmış** sözleşmeyi ve KOBIFIX360 tarafında yapılması gereken değişiklikleri **öneri** olarak tanımlar.
KOBIFIX360 canlı sistemine bu depodan hiçbir değişiklik uygulanmaz (ARCHITECTURE.md §6).

## 1. Çalışma kipleri

| | Standalone | Integrated |
|---|---|---|
| Kullanıcı / firma | PROFIT360'ın kendi kaydı | KOBIFIX360 kullanıcısı SSO ile gelir; firma `companies.kobifix_tenant` ile eşlenir (`mode='integrated'`) |
| Abonelik | PROFIT360 aboneliği | Yine PROFIT360 aboneliği (fiyatlandırma birleşik paketle ayrıca belirlenebilir); abonelik yoksa veri gönderimi 402 alır |
| Ürün / maliyet / sipariş | Pazaryeri API'leri + Excel/CSV | Ek olarak KOBIFIX360'tan toplu API ile (aynı doğrulama ve yazma yolu: `ImportRegistry` işleyicileri, `source='kobifix'`) |
| Kârlılık | PROFIT360 panelinde | Ayrıca KOBIFIX360 ekranlarında `GET /profit/summary` ile salt okunur özet |

Bir firma ikisini birlikte kullanabilir: pazaryeri bağlantıları PROFIT360'ta kalır, maliyetler KOBIFIX360'tan gelir.

## 2. Kurulum (firma sahibi)
1. PROFIT360 → Ayarlar → Entegrasyon: `POST /api/v1/integration/keys {label}` → `{key_id, secret}`. **Sır yalnız bir kez gösterilir**; PROFIT360'ta libsodium ile şifreli saklanır.
2. KOBIFIX360 firma ayarlarına `key_id` + `secret` girilir (KOBIFIX360 tarafında da şifreli saklanmalı — öneri §7).
3. KOBIFIX360 `GET /api/integration/v1/ping` ile bağlantıyı doğrular.
4. Rotasyon: `POST /api/v1/integration/keys/{id}/rotate` → yeni sır; **önceki sır 24 saat daha geçerlidir** (kesintisiz geçiş). İptal: `DELETE /api/v1/integration/keys/{id}` (anında). Firma başına en fazla 3 etkin anahtar. Yalnız `owner` rolü yönetir.

## 3. İstek imzası (HMAC-SHA256)
Her `/api/integration/v1/*` isteği (tarayıcı bileti hariç) şu başlıkları taşır:

| Başlık | Değer |
|---|---|
| `X-P360-Key-Id` | `p360k_…` |
| `X-P360-Timestamp` | Unix saniye (sunucu saatiyle fark **±300 sn**) |
| `X-P360-Nonce` | 16–64 karakter `[A-Za-z0-9_-]`, anahtar başına **tek kullanımlık** |
| `X-P360-Signature` | küçük harf hex `HMAC-SHA256(secret, string_to_sign)` |

```
string_to_sign = timestamp + "\n" + nonce + "\n" + METHOD + "\n" + path + "\n" + hex(sha256(raw_body))
path           = istek yolu; sorgu dizesi varsa "?" + anahtarlara göre sıralı, RFC 3986 kodlu sorgu
                 (ör. /api/integration/v1/profit/summary?date_from=2026-11-01&date_to=2026-11-30)
raw_body       = gönderilen gövdenin baytları (GET'te boş dize → sha256("") )
```
PHP örneği (KOBIFIX360 tarafı):
```php
$ts = (string)time(); $nonce = bin2hex(random_bytes(16)); $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
$sig = hash_hmac('sha256', "$ts\n$nonce\nPOST\n/api/integration/v1/costs\n" . hash('sha256', $body), $secret);
// başlıklar: X-P360-Key-Id, X-P360-Timestamp: $ts, X-P360-Nonce: $nonce, X-P360-Signature: $sig, Content-Type: application/json
```
Doğrulama sırası: başlıklar → zaman penceresi → anahtar etkin mi → imza (`hash_equals`, rotasyon geçişinde önceki sır da denenir) → nonce kaydı (tekrar ise reddedilir) → firma durumu.
Hata: `401 invalid_signature` + makine okunur `reason` (`timestamp_out_of_window`, `replayed_nonce`, `signature_mismatch`, …; sır içermez). Askıdaki firma `423`. Anahtar başına hız sınırı 600 istek/dk (`429`).

## 4. Uç noktalar (`/api/integration/v1`)

| Yöntem | Yol | Açıklama | Şema |
|---|---|---|---|
| GET | `/ping` | Bağlantı testi → `{ok, company_id, company, mode, kobifix_tenant, api_version}` | — |
| POST | `/sso` | `{token}` → `{redirect_url, expires_in:60, user_id, company_id, user_created, role}` | `contracts/api/sso.v1.json` |
| GET | `/sso/consume?ticket=…` | **Tarayıcı** açar; tek kullanımlık bilet → oturum → `302 /app/` (imzasız; bilet 60 sn, tek kullanım) | — |
| POST | `/products` | ≤500 ürün | `contracts/api/products.v1.json` |
| POST | `/costs` | ≤500 maliyet sürümü | `contracts/api/costs.v1.json` |
| POST | `/orders` | ≤500 sipariş kalemi (`options.store_id`) | `contracts/api/orders.v1.json` |
| GET | `/schema/{kind}` | İşleyicinin canlı alan listesi (bağlayıcı) | — |
| GET | `/profit/summary?date_from&date_to` | Salt okunur kâr özeti (en fazla 366 gün) | `contracts/api/profit_summary.v1.json` |

Ortak hata zarfı: `contracts/api/error.v1.json`.

### 4.1 SSO akışı
```
Kullanıcı KOBIFIX360'ta "PROFIT360'ı aç"a tıklar
 → KOBIFIX360 sunucusu belirteç üretir:
     claims = {kobifix_tenant, email, name, role?, exp ≤ şimdi+300, iat}
     token  = base64url(JSON(claims)) + "." + hex(HMAC-SHA256(secret, base64url(JSON(claims))))
 → KOBIFIX360 sunucusu  POST /api/integration/v1/sso {token}  (HMAC imzalı istek)
 ← {redirect_url}  (60 sn geçerli, tek kullanımlık bilet)
 → KOBIFIX360 kullanıcıyı redirect_url'e yönlendirir → PROFIT360 oturumu açılır → /app/
```
Kurallar:
- Belirteç tek kullanımlıktır (tekrar → `401 replayed`), en fazla 300 sn ömürlüdür (`ttl_too_long`).
- İlk SSO firmayı bağlar: `kobifix_tenant` boşsa yazılır ve `mode='integrated'` olur; başka PROFIT360 firmasına bağlı tenant → `409 tenant_already_linked`; farklı tenant → `403`.
- Kullanıcı `users.kobifix_ref = "<tenant>:<email>"` ya da e-posta ile bulunur, yoksa oluşturulur (e-posta doğrulanmış kabul edilir, rastgele şifre — kullanıcı isterse "şifremi unuttum" ile şifre belirler).
- Üyelik yoksa `role` (admin|finance|operator|viewer, varsayılan viewer) ile eklenir. **Mevcut rol asla değiştirilmez; SSO ile `owner` verilemez.**
- Oturum sunucudan sunucuya çağrıda açılamaz (tarayıcı çerezi yok); bu yüzden tek kullanımlık tarayıcı bileti kullanılır.

### 4.2 Toplu veri
```json
POST /api/integration/v1/costs
{"items":[{"sku":"KFX-100","purchase":"84.50","packaging":"3.20","valid_from":"2026-12-01"}],
 "options":{"reason":"KOBIFIX360 alış faturası"}}
→ {"kind":"costs","received":1,"stats":{"rows":1,"created":1,"updated":0,"skipped":0,"errors":0},"errors":[]}
```
- Öğeler düz nesnedir; skaler değerler string'e çevrilir (bool → "1"/"0"). Para ondalık string, KDV hariç (sipariş fiyatları KDV dahil — şemaya bakın).
- Satır hataları isteği bozmaz: `errors[]` (`row` = dizideki sıra + 1). Tamamen geçersiz istek `422`, 500 üstü `413`, işleyici etkin değil `503 handler_unavailable`.
- İşleyiciler idempotenttir (benzersiz anahtarlar); ağ hatasında **aynı içeriği yeni nonce ile** yeniden göndermek güvenlidir.
- Abonelik etkin değilse yazma `402 plan_limit (reason: subscription_inactive)`; `GET /profit/summary` çalışmaya devam eder.
- Her çağrı `audit_log` (actor_type `integration`) ve hata/uyarılar `integration_events`'e yazılır (Super Admin → Entegrasyon hataları).

## 5. Olaylar (`contracts/events/*.v1.json`)
PROFIT360 içi olaylar tenant outbox'a yazılır: `order.imported.v1`, `cost.changed.v1`, `profit.recalculated.v1`, `store.sync_failed.v1`, `store.limit_reached.v1`.
v1'de bu olaylar KOBIFIX360'a **gönderilmez**; şemalar modüller arası sözleşme ve ileride KOBIFIX360'a webhook ile iletim için sabitlenmiştir (öneri §7.4).

## 6. Sürümleme ve kullanımdan kaldırma politikası
- Yol sürümlüdür: `/api/integration/v1`. Şema dosyaları `*.v1.json`. Olay adları `.v1` sonekli.
- **v1 içinde yalnız geriye uyumlu değişiklik**: yeni isteğe bağlı alan, yeni uç nokta, yeni olay, yanıtta yeni alan. İstemciler bilinmeyen alanları yok saymalıdır.
- Kırıcı değişiklik (alan silme/yeniden adlandırma, anlam değişikliği, zorunlu alan ekleme) → `v2` yolu ve `*.v2.json`; v1 en az **12 ay** paralel çalışır.
- Kaldırma duyurusu: yanıtlarda `Deprecation: true` ve `Sunset: <RFC 7231 tarih>` başlıkları, `docs/` değişiklik notu ve firma sahiplerine e-posta; kaldırmadan 90 gün önce Super Admin panelinde kullanım raporu.
- Güvenlik düzeltmeleri (ör. imza penceresinin daraltılması) en az 30 gün önceden duyurulur; acil güvenlik açığında anında uygulanabilir.

## 7. KOBIFIX360 tarafında gerekenler (ÖNERİ — uygulanmadı)
KOBIFIX360 mevcut yapısıyla (PHP, `lib.php`, `setting()`/`secret_get()`, `platform.php`) uyumlu öneriler:

1. **Ayarlar**: firma ayarlarına `p360_on`, `p360_base_url`, `p360_key_id` (setting) ve `p360_secret` (`secret_set` ile şifreli) alanları; "Bağlantıyı test et" düğmesi → `GET /ping`.
2. **İstemci kitaplığı** `lib/p360.php`: `p360_request(string $method, string $path, ?array $body)` — §3 imzası, 10/30 sn bağlantı/okuma zaman aşımı, 5xx ve ağ hatasında üstel bekleme ile en çok 3 deneme (her denemede yeni nonce), 4xx'te tekrar yok; hatalar KOBIFIX360 loguna (sırsız).
3. **SSO düğmesi**: menüde "Kârlılık (PROFIT360)"; tıklanınca sunucu tarafında belirteç üret → `POST /sso` → `redirect_url`'e 302. Rol eşlemesi önerisi: KOBIFIX360 `admin` → `admin`, muhasebe → `finance`, depo/operasyon → `operator`, diğer → `viewer`. `kobifix_tenant` olarak KOBIFIX360 tenant kimliği (ör. alt alan adı) kullanılmalı ve değişmemeli.
4. **Veri gönderimi** (cron, `cron.php`'ye eklenir, 15 dk):
   - Ürün kartı değişince → `/products` (değişen kayıtlar, 500'lük parçalar). `kobifix_product_id` = KOBIFIX360 stok kartı kimliği.
   - Alış faturası / üretim reçetesi maliyeti değişince → `/costs` (`valid_from` = fatura tarihi; geçmiş tarihli düzeltmeler PROFIT360 panelinden gerekçeyle yapılır).
   - KOBIFIX360'ın kendi e-ticaret sitesi / pazaryeri siparişleri → `/orders` (müşteri adı/adres/telefon **gönderilmez**, yalnız il).
   - Kuyruk tablosu önerisi `p360_outbox(id, kind, ref, payload, status, attempts, last_error, created_at)`; başarılı yanıtta `done`, satır hataları kullanıcıya rapor.
5. **Kârlılık kartı**: KOBIFIX360 ana sayfasında `GET /profit/summary` (son 30 gün) — 15 dk önbellek; `margin_pct` null ise "Eksik veri" gösterimi.
6. **İleride (v1.x)**: PROFIT360 → KOBIFIX360 webhook'u (`cost.changed.v1`, `store.limit_reached.v1`) aynı HMAC şemasıyla ters yönde; KOBIFIX360'ta `p360_bildirim.php` uç noktası.

## 7.1 ZORUNLU GEREKSİNİM — Ürün maliyetlerinin otomatik aktarılması (kullanıcı kararı, 02.12.2026)
PROFIT360 bir firmada KOBIFIX360'a bağlandığında ürün maliyetleri **elle girilmeden, KOBIFIX360'tan otomatik** gelmelidir.
Gerekçe: HİKWO pilotunda 160 ürünün maliyeti eksik olduğu için satışların %38,8'i kâr hesabına girmedi; maliyet girişi en büyük kurulum engeli.

**PROFIT360 tarafı (hazır):** `POST /api/integration/v1/costs` (HMAC, ≤500 kayıt/istek), maliyet kaynağı `kobifix`, maliyet sürümleri geçmişe dönük değişmez; tarihli sürüm geldiğinde ilgili siparişler yeniden hesaplanır.

**Yapılacaklar:**
1. KOBIFIX360'ta bağlantı kurulduğunda **ilk tam aktarım**: tüm aktif stok kartlarının güncel maliyeti (`valid_from` = KOBIFIX360'taki maliyet tarihi; yoksa bağlantı tarihi).
2. **Sürekli aktarım**: alış faturası, üretim reçetesi ya da maliyet kartı değişince yalnız değişen ürünler (outbox + cron, §7.4).
3. **Eşleştirme**: barkod → stok kodu (SKU) → `kobifix_product_id`. Eşleşmeyenler PROFIT360'ta "KOBIFIX360'tan gelen eşleşmemiş maliyetler" listesinde gösterilir; sessizce atılmaz.
4. **Çakışma kuralı**: PROFIT360'ta elle girilmiş maliyet varsa üzerine yazılmaz; KOBIFIX360 maliyeti yeni sürüm olarak eklenir ve farkı uyarı olarak gösterilir (hangisinin geçerli olacağı firma ayarı: "KOBIFIX360 maliyeti esas alınsın" varsayılan açık).
5. **Maliyet bileşenleri**: alış (KDV hariç), varsa ek maliyetler (nakliye, gümrük, ambalaj) ayrı alanlarda; KDV dahil gönderilmez.
6. **Kabul kriteri**: bağlantıdan sonra eşleşen tüm ürünlerde maliyet sürümü oluşur, "Eksik maliyet" sayısı yalnız eşleşmeyen ürünlerle sınırlı kalır; KOBIFIX360'ta maliyet değişikliği en geç 15 dk içinde PROFIT360'ta görünür ve ilgili siparişler yeniden hesaplanır.

**Karar bekleyenler (firma / KOBIFIX360 sahibi):**
- Hangi maliyet esas alınacak: son alış fiyatı mı, ağırlıklı ortalama mı, reçete maliyeti mi?
- Geçmiş siparişler için geriye dönük maliyet aktarılacak mı (KOBIFIX360'ta tarihli alış faturaları varsa)?

**Önemli:** KOBIFIX360 canlı sistemindeki değişiklikler ancak **açık onay** ve depo/yazma erişimi verildikten sonra yapılır; bu ortamdan KOBIFIX360'a dokunulmadı.

## 8. Güvenlik özeti
- Sır PROFIT360'ta `Crypto::encrypt` (XSalsa20-Poly1305, `app_key`'den türetilmiş amaç anahtarı) ile saklanır; listede asla gösterilmez.
- Zaman penceresi + nonce tablosu (`integration_nonces`) tekrar saldırısını engeller; nonce yalnız imza doğrulandıktan sonra kaydedilir.
- Firma bağlamı **anahtardan** gelir; istemci firma kimliği gönderemez. İşleyiciler yalnız o firmanın veritabanına yazar.
- Firma silinince (KVKK) tüm anahtarlar anında iptal edilir.
