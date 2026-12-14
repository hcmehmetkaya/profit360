# PROFIT360 — Kurulum, staging, canlıya geçiş ve geri dönüş

**Alan adları:** canlı `profit360.app` (www → kök adrese yönlenir), staging `staging.profit360.app` — KOBIFIX360 VPS'i (70.40.139.39), `profit360` cPanel hesabı; staging ve canlı ayrı klasör ve ayrı veritabanı kullanıcılarıyla. Adım adım rehber: `docs/STAGING_VPS.md`. Paket: `bash bin/build-release.sh <sürüm>` → `dist/*.zip`; sunucuda `php bin/install.php`.

> Canlı sistemlerde (KOBIFIX360 dahil) hiçbir değişiklik bu belge kapsamında **otomatik yapılmaz**. Her canlı adım açık onayla yürütülür.

## 1. Gereksinimler
- PHP 8.1+ (`pdo_mysql, sodium, mbstring, zip, curl, json, openssl`), Composer
- MySQL 8.0+ ya da MariaDB 10.6+ (`FOR UPDATE SKIP LOCKED` için). Uygulama kullanıcısının **CREATE DATABASE** yetkisi olmalı (firma başına veritabanı). Paylaşımlı cPanel'de bu yetki yoksa VPS/WHM önerilir (KOBIFIX360'ın `fix.kobifix360.com` VPS'i uygundur — bkz. KOBIFIX360 `docs/VPS-KURULUM.md`).
- Node 20+ yalnız derleme makinesinde (sunucuda gerekmez).
- HTTPS zorunlu (oturum çerezi `Secure`).

## 2. Derleme (paket üretimi)
```bash
composer install --no-dev --optimize-autoloader
cd frontend && npm ci && npm run build && cd ..      # → public/app/
vendor/bin/phpunit                                     # (geliştirme bağımlılıklarıyla, derleme makinesinde) yeşil olmadan paket yok
```
Sunucuya gidenler: `public/ src/ bin/ vendor/ config/config.example.php storage/(boş) composer.json`. Gitmeyenler: `frontend/ tests/ docs/ node_modules/`.

## 3. İlk kurulum (staging ve production aynı adımlar)
1. Alan adı belge kökü → `public/` (ör. `profit360.app`). SSL (AutoSSL / Let's Encrypt).
2. Veritabanı kullanıcısı: `CREATE USER 'p360'@'localhost' IDENTIFIED BY '...'; GRANT ALL ON \`p360\\_%\`.* TO 'p360'@'localhost';` (yalnız `p360_` önekli veritabanları).
3. `cp config/config.example.php config/config.php` → doldur. **`app_key`**: `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"` — güvenli kasada yedekleyin; kaybolursa şifreli pazaryeri anahtarları açılamaz.
4. `php bin/migrate.php` (platform + tüm firma veritabanları).
5. Super admin: `php bin/create-superadmin.php eposta@ornek.com "Ad Soyad"`.
6. Cron (cPanel → Cron Jobs, her dakika):
   ```
   * * * * * php /home/KULLANICI/profit360/bin/cron.php   >/dev/null 2>&1
   * * * * * php /home/KULLANICI/profit360/bin/worker.php >/dev/null 2>&1
   15 2 * * * php /home/KULLANICI/profit360/bin/backup.php >/dev/null 2>&1
   ```
7. `storage/` yazılabilir (750), web'den erişilemez (belge kökü `public/` olduğu için zaten dışarıda).
8. Duman testi: `GET /api/v1/health` → `{"ok":true}`; kayıt → firma oluşur → `/app` açılır.

### Staging
Ayrı alan adı (`staging.`), ayrı veritabanı öneki (`p360s_`), `env => 'staging'`, ödeme sağlayıcıları **test modunda** (test ödemeleri hiçbir zaman abonelik aktive etmez), e-posta `log` sürücüsü ya da test SMTP. Gerçek pilot verisi (HİKWO) staging'e yalnız firma sahibinin yazılı onayı ve KVKK aydınlatmasıyla alınır.

## 4a. Güncelleme — PANELDEN (0.8.3 ve sonrası, önerilen; KOBIFIX360 / HİKWO yöntemi)
1. `profit360-guncelleme-<sürüm>.zip` dosyasını bilgisayara indirin (açmayın).
2. Süper Yönetici → **Sistem güncellemesi** → **Paket seç (.zip)** → özet ve sürüm notlarını kontrol edin.
3. Şifrenizi girip **Güncellemeyi uygula**. Sayfa işlem bitince kendiliğinden yenilenir. Bağlantı koparsa işlem sunucuda sürer; sayfa yeniden açıldığında durum ve gerekiyorsa **“Veritabanı güncellemesini tamamla”** / **“Geri al”** görünür.
4. Sorun olursa geçmişten **Geri al** (veritabanı yalnız migration başarısızsa önerilir; yedekten sonraki veriler silinir).
Ön koşullar: PHP `zip` eklentisi, `proc_open` açık (veritabanı yedeği için mysqldump), yükleme sınırı paket boyutundan büyük (cPanel → MultiPHP INI: `upload_max_filesize`, `post_max_size`; paket ≈1 MB). Ekranda ön kontrol başarısızsa terminal yöntemi kullanılır.
Not: panel güncelleyicisi 0.8.3 ile gelir; 0.8.3'ün kendisi bir kez terminalden (4b) kurulur.

## 4b. Güncelleme — TERMİNALDEN (her zaman geçerli; ilk kurulum ve panel kullanılamadığında)
Tek komut, güvenli sıra (`bin/update.sh`):
1. **Paket bütünlüğü**: `SHA256SUMS` doğrulanır (paket dışı: `profit360-<sürüm>.zip.sha256` → `sha256sum -c`). Bozuk/eksik dosyada hiçbir şey değişmeden durur.
2. **Ön kontrol** (`bin/doctor.php --preflight`, yeni kodla mevcut yapılandırma üzerinde): PHP ≥ 8.1, eklentiler (pdo_mysql, sodium, mbstring, zip, curl, json, openssl, zlib), veritabanı bağlantısı, disk, yazma izinleri. Kritik sorunda durur.
3. **Bakım modu** dosya bayrağı `storage/.maintenance` (API 503; giriş uçları açık; worker ve cron iş almaz). Veritabanı migration'dayken de çalışır.
4. **Yedek** (`bin/backup.php`): alınamazsa güncelleme DURUR, bakım kapatılır, hiçbir şey değişmez (`--no-backup` yalnız bilinçli istisna).
5. **Kod arşivi** `storage/releases/<eski-sürüm>-<zaman>.tar.gz` (son 5), geri dönüş aracı `storage/releases/rollback.sh` (kod dışında; eski sürüme dönülse de kalır).
6. Kod değişimi → `bin/migrate.php`. **Migration hata verirse kod otomatik eski sürüme döner**, bakım modu açık kalır, veritabanı geri dönüş komutu yazdırılır.
7. Kâr yeniden hesabı kuyruğa, bakım kapanır, kısa sağlık özeti; `storage/releases/last_update.json` (eski/yeni sürüm, yedek klasörü, kod arşivi).

```bash
cd ~ && sha256sum -c profit360-<sürüm>.zip.sha256
cd ~ && unzip -o -q profit360-<sürüm>.zip && bash ~/profit360-<sürüm>/bin/update.sh ~/staging
php ~/staging/bin/doctor.php
```
`bin/doctor.php` (salt-okunur): sürüm/commit, PHP ve eklentiler, yapılandırma (izinler, app_key, secure çerez), disk, bakım modu, platform + firma migration durumu, worker/cron son çalışma (heartbeat), kuyruk yaşı ve kalıcı hatalar, mağaza son başarılı senkron ve son hata, buybox son kontrol, son yedek ve kod arşivleri. Çıkış kodu 0/1/2 (izleme için `--json`).

## 5. Geri dönüş (rollback) — `storage/releases/rollback.sh`
- **Yalnız kod** (veri korunur): `bash ~/staging/storage/releases/rollback.sh ~/staging` → son güncellemeden önceki arşiv.
- **Belirli arşiv**: `… --snapshot <arşiv.tar.gz>`. Her geri dönüş önce mevcut kodu `rollback-from-…` olarak arşivler → geri dönüş de geri alınabilir.
- **Kod + veritabanı**: `… --snapshot <arşiv> --db <storage/backups/klasör>`; "evet" onayı ister (`--yes` otomasyon için). Veritabanları kod değişmeden ÖNCE `restore.php --force --clean` ile geri yüklenir: sonraki sürümün eklediği tablolar silinir, aynı sürüme yeniden güncelleme sorunsuz çalışır. **Yedekten sonra girilen veriler kaybolur.**
- Doğrulama: `bash tests/release/rehearse-update.sh <eski.zip> <yeni.zip>` (yerel tatbikat: kurulum → güncelleme → kod geri dönüşü → ileri → kod+DB geri dönüşü → yeniden güncelleme). Her sürüm öncesi çalıştırılır; sonuç TEST_REPORT'a yazılır.
- Aylık geri yükleme testi: bir firma veritabanı geçici bir veritabanına (`php bin/restore.php <dosya> p360_restore_check`) geri yüklenip satır sayıları karşılaştırılır.

## 6. Güvenlik kontrol listesi (her canlı kurulumda)
- [ ] `env = production`, `session.secure = true`, HTTPS + HSTS
- [ ] `config/config.php` izinleri 640, depoda yok
- [ ] `app_key` yedeklendi (kasada), sunucu dışında bir kopya
- [ ] DB kullanıcısı yalnız `p360_%` veritabanlarına yetkili
- [ ] PayTR/iyzico canlı anahtarları yalnız sunucu config'inde; bildirim URL'i HTTPS
- [ ] Cron'lar çalışıyor (Super Admin → Sistem sağlığı: kuyruk yaşı < 5 dk)
- [ ] Yedek + geri yükleme testi yapıldı
- [ ] `storage/` web'den erişilemiyor
