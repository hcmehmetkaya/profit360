# KVKK — kişisel veri, saklama ve silme politikası (PROFIT360)

Bu belge PROFIT360'ın hangi veriyi **neden** ve **ne kadar süre** sakladığını, veri sahibi haklarının ürün içinde nasıl kullanıldığını ve teknik uygulamayı açıklar.
Hukuki metinlerin (aydınlatma metni, açık rıza, VERBİS kaydı) hazırlanması hukuk danışmanıyla yapılmalıdır; bu belge teknik dayanaktır.

## 1. Roller
- **Veri sorumlusu**: Abone firma, kendi çalışanlarının ve iş ortaklarının verileri için. PROFIT360 (KOBIFIX), abone firma adına işlenen veriler için **veri işleyen**dir.
- PROFIT360, kendi müşterisi olan kullanıcıların hesap ve faturalama verileri için **veri sorumlusu**dur.

## 2. Ne saklıyoruz, neden, ne kadar

| Veri | Nerede | Amaç | Saklama |
|---|---|---|---|
| Kullanıcı: ad, e-posta, şifre özeti (Argon2id), son giriş zamanı/IP | platform `users` | Hesap, kimlik doğrulama, güvenlik | Hesap aktif olduğu sürece; kapatılınca 30 gün sonra anonimleştirme (yol haritası) |
| Firma: unvan, vergi no/dairesi, il, telefon | platform `companies` | Fatura ve sözleşme | Sözleşme + 10 yıl (VUK/TTK defter ve belge saklama) — silme sonrası yalnız fatura için gereken alanlar |
| Abonelik, ödeme kayıtları (tutar, dönem, referans) | platform `subscriptions`, `payments` | Faturalama, muhasebe | 10 yıl (VUK) |
| **Kart verisi** | — | — | **Hiç saklanmaz.** Kart bilgisi PayTR / iyzico'nun ödeme sayfasında girilir; PROFIT360'a yalnız sonuç bildirimi (kart verisi içermeyen alanlar) gelir |
| Denetim kayıtları (kim, ne zaman, hangi işlem, IP) | platform `audit_log` | Güvenlik, hesap verebilirlik, uyuşmazlık | 2 yıl (öneri; temizleme işi yol haritasında) — firma silinse de kalır |
| Destek talepleri ve mesajları | platform `support_*` | Destek hizmeti | Talep kapanışından 2 yıl |
| Destek erişim izinleri | platform `support_access_grants` | Super Admin'in finans özetini görmesinin hukuki dayanağı | 2 yıl |
| Pazaryeri API anahtarları | firma DB `stores.credentials_enc` | Senkronizasyon | Bağlantı silinene kadar; **libsodium ile şifreli**, dışa aktarımda yer almaz |
| Sipariş, ürün, maliyet, finans hareketi, kârlılık | **firma kendi DB'si** | Hizmetin kendisi | Firma silinene kadar; silmeden 30 gün sonra veritabanı tamamen kaldırılır |
| Ham API yanıtları | firma DB `raw_records` | Finansal hesapların geriye dönük denetlenebilmesi | Firma verisiyle birlikte |
| Uygulama logları | `storage/logs` | Hata ayıklama | 30 gün (sunucu log rotasyonu; hassas alanlar `Core\Log::redact` ile temizlenir) |
| Yedekler | `storage/backups` + sunucu dışı kopya | Felaket kurtarma | 14 gün (`bin/backup.php --keep=14`); silinen firmanın verisi en geç bu süre sonunda yedeklerden de düşer |
| KVKK dışa aktarma dosyası | `storage/exports/kvkk/<firma>` | Veri taşınabilirliği | **24 saat**, sonra dosya silinir |

### Pazaryeri müşterisi (alıcı) kişisel verisi
**Saklanmaz.** Alıcının adı, adresi, telefonu, e-postası kârlılık için gerekli değildir; adaptörler bu alanları normalize kayda yazmaz.
Siparişte yalnız **il** (`orders.customer_city`, bölgesel analiz için) tutulur. Ham API yanıtı (`raw_records`) pazaryeri adaptörü tarafından kişisel alanlar çıkarılarak saklanmalıdır (Marketplace modülü sorumluluğu).
KOBIFIX360 entegrasyonu da alıcı kişisel verisi göndermez (`contracts/api/orders.v1.json`).

## 3. Erişim
- Firma verisi firma başına ayrı veritabanındadır; firma seçimi yalnız üyelik doğrulamasıyla yapılır.
- **Super Admin firma finans verisini göremez.** Firma sahibi destek için 24 ya da 72 saatlik, gerekçeli erişim verebilir (`POST /api/v1/support/access-grants`) ve istediği an geri alır. Bu sürede Super Admin yalnız `daily_summary`'den **toplamları** görür (sipariş/kalem/ürün ayrıntısı yok); her görüntüleme `admin.support_data_viewed` olarak denetim kaydına yazılır.

## 4. Veri sahibi hakları — ürün içinde
Yalnız **firma sahibi** (`owner`, izin `data.manage`). Abonelik süresi dolmuş olsa da çalışır.

### 4.1 Tam dışa aktarma (taşınabilirlik)
`POST /api/v1/data/export` → arka planda zip üretilir → `GET /api/v1/data/exports/{id}` durum → `GET /api/v1/data/exports/{id}/download` (24 saat).
İçerik: `firma/<tablo>.csv` (firma veritabanındaki **her tablo**), `hesap/*.csv` (firma kaydı, kullanıcılar, abonelik, ödemeler, destek, erişim izinleri, denetim kayıtları), `BENIOKU.txt`.
Çıkarılanlar: şifreli/sır sütunları (`*_enc`, `credentials*`, `secret`, `password`), şifre özetleri, entegrasyon sırları, `schema_migrations`.
Tutarlar kuruş tam sayıdır (BENIOKU'da açıklanır). CSV UTF-8 (BOM'lu, Excel uyumlu).

### 4.2 Firma silme
`POST /api/v1/data/delete-company {confirm_name}` — firma adı **birebir** (büyük/küçük harf dahil) yazılmalıdır.
1. Denetim kaydı (`data.company_deleted`) → firma `status='deleted'`, `deleted_at` → firma hemen erişilemez olur.
2. Abonelik kapanır, bekleyen ödemeler iptal edilir, entegrasyon anahtarları iptal edilir.
3. **30 gün** geri alma süresi (yanlışlıkla silme; Super Admin `POST /admin/companies/{id}/restore`).
4. 30 gün sonunda kuyruk işi (`data.purge_company`) önce denetim kaydı (`data.tenant_db_dropped`) yazar, sonra `Tenant::dropDatabase` ile **firma veritabanını tamamen kaldırır** ve dışa aktarma dosyalarını siler.
5. Üyelik satırları ve denetim kayıtları denetim amacıyla platformda kalır (kişisel veri: yalnız kullanıcı kimliği ve e-posta). Yedeklerdeki kopyalar saklama süresi sonunda düşer.

Kullanıcı hesabının (kişinin kendisinin) silinmesi: destek talebiyle; otomasyonu yol haritasındadır (`users.status='deleted'` + e-posta/ad anonimleştirme, ödeme kayıtlarındaki yasal saklama hariç).

## 5. Güvenlik önlemleri (özet)
Şifre: Argon2id · Oturum: HttpOnly/SameSite/Secure çerez, CSRF, boşta ve mutlak zaman aşımı · Sırlar: libsodium · Hız sınırı ve hesap kilidi ·
Log ve denetim kaydında hassas alan maskeleme · Firma başına ayrı veritabanı · Yedekler `--single-transaction` ile tutarlı, sha256 manifestli, şifreleri komut satırında görünmez.

## 6. İhlal bildirimi
Kişisel veri ihlali şüphesinde: Super Admin bakım modunu açar, ilgili anahtarları iptal eder, denetim kayıtlarını dışa aktarır; KVKK m.12/5 uyarınca Kurul'a ve ilgililere en kısa sürede (72 saat) bildirim hukuk danışmanıyla yapılır.
