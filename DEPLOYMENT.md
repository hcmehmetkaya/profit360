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

## 4. Güncelleme (sürüm geçişi)
1. Bakım modu: Super Admin → Bakım modu AÇ (ya da `INSERT ... system_settings maintenance_mode=1`).
2. **Yedek**: `php bin/backup.php` (platform + tüm firma DB'leri, gzip) — tamamlandığını doğrulayın.
3. Kodu yeni sürümle değiştirin (önceki sürüm klasörünü `releases/<sürüm>` olarak saklayın; `current` sembolik bağlantısı önerilir).
4. `php bin/migrate.php --status` → `php bin/migrate.php`.
5. Duman testi → bakım modu KAPAT.

## 5. Geri dönüş (rollback)
- **Kod**: `current` bağlantısını önceki sürüme çevirin (ya da eski klasörü geri kopyalayın).
- **Veritabanı**: migration'lar yalnız ileri yönlüdür (MySQL DDL işlem dışıdır). Şema değiştiren bir sürüm geri alınacaksa adım 2'deki yedekten `php bin/restore.php --from storage/backups/<ts> --db <hedef>` ile dönülür; önce farklı bir hedef veritabanına geri yükleyip doğrulayın, sonra `--force` ile asıl veritabanına.
- Geri yükleme testi: her ay bir firma veritabanı geçici bir veritabanına geri yüklenip satır sayıları karşılaştırılır (TEST_REPORT'a yazılır).

## 6. Güvenlik kontrol listesi (her canlı kurulumda)
- [ ] `env = production`, `session.secure = true`, HTTPS + HSTS
- [ ] `config/config.php` izinleri 640, depoda yok
- [ ] `app_key` yedeklendi (kasada), sunucu dışında bir kopya
- [ ] DB kullanıcısı yalnız `p360_%` veritabanlarına yetkili
- [ ] PayTR/iyzico canlı anahtarları yalnız sunucu config'inde; bildirim URL'i HTTPS
- [ ] Cron'lar çalışıyor (Super Admin → Sistem sağlığı: kuyruk yaşı < 5 dk)
- [ ] Yedek + geri yükleme testi yapıldı
- [ ] `storage/` web'den erişilemiyor
