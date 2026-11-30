# PROFIT360 kurulumu — profit360.app (KOBIFIX360 VPS'i, 70.40.139.39)

| | Staging (şimdi) | Canlı (sonra) |
|---|---|---|
| Adres | https://staging.profit360.app | **https://profit360.app** (www → yönlenir) |
| Sunucu klasörü | `/home/profit360/staging` | `/home/profit360/production` |
| Veritabanı öneki / kullanıcısı | `p360s_` / `profit360_stg` | `p360_` / `profit360_prod` |
| Ortam | `staging` | `production` |

> **KOBIFIX360'a dokunulmaz.** PROFIT360 ayrı bir cPanel hesabında (`profit360`) ve ayrı veritabanlarında çalışır.
> **Şifreleri hiçbir sohbete yazmayın.** Her şifre yalnız WHM/cPanel ekranına ya da kurulum sihirbazına girilir.
> **.app uzantısı yalnız HTTPS ile açılır.** SSL alınana kadar tarayıcı "bağlantı güvenli değil" der — bu normaldir, 6. adımdan sonra düzelir.

Süre: ~45 dk (DNS yayılması hariç). Gerekenler: alan adı firmanızın DNS paneli, WHM root girişi, `profit360-0.5.2-staging.zip`.

---

## 1) DNS (alan adını aldığınız firmanın panelinde)
| Tür | Ad | Değer |
|---|---|---|
| A | `@` | 70.40.139.39 |
| A | `www` | 70.40.139.39 |
| A | `staging` | 70.40.139.39 |
| A | `mail` | 70.40.139.39 |
| MX | `@` | `mail.profit360.app` (öncelik 10) |
| AAAA (isteğe bağlı) | `@`, `www`, `staging` | 2a06:41c0:1:1::71ed:a973 |

Kontrol: https://dnschecker.org → `staging.profit360.app` sunucu IP'sini gösterene kadar bekleyin (genelde 5–30 dk).
(SPF ve DKIM kayıtlarını 4. adımda cPanel size verecek.)

## 2) WHM: hesap aç
WHM → **Account Functions → Create a New Account**
- Domain: `profit360.app` · Username: `profit360` · güçlü şifre (WHM'nin ürettiği; kaydedin)

WHM → **Software → MultiPHP Manager** → `profit360.app` → **PHP 8.3**.

## 3) Veritabanı kullanıcısı (WHM → SQL Services → phpMyAdmin → SQL)
PROFIT360 her müşteri firmasına ayrı veritabanı açar; kullanıcının `p360s_` önekli veritabanı oluşturabilmesi gerekir. `BURAYA_GUCLU_SIFRE` yerine kendi şifrenizi yazıp **Go**:
```sql
CREATE USER 'profit360_stg'@'localhost' IDENTIFIED BY 'BURAYA_GUCLU_SIFRE';
GRANT ALL PRIVILEGES ON `p360s\_%`.* TO 'profit360_stg'@'localhost';
FLUSH PRIVILEGES;
```
Bu kullanıcı yalnız `p360s_…` veritabanlarını görür (KOBIFIX360 ve ileride canlı PROFIT360 veritabanlarını göremez).
phpMyAdmin ana sayfasındaki **"Server version"** değerini not edin.

## 4) E-posta (cPanel'e `profit360` ile girin: WHM → List Accounts → cP)
- **Email Accounts** → `bildirim@profit360.app` ve `destek@profit360.app` oluşturun (şifreleri kaydedin).
- **Email Deliverability** → `profit360.app` için önerilen **SPF** ve **DKIM** kayıtlarını alan adı firmanızın DNS paneline ekleyin (cPanel "Manage" altında tam değerleri gösterir). Bu olmadan doğrulama e-postaları spam'e düşer.

## 5) Paketi yükle ve staging alt alan adını bağla
1. cPanel → **Domains → Create A New Domain** → `staging.profit360.app`.
2. **File Manager** → **ev dizini** (`/home/profit360`, `public_html`'in DIŞI) → **Upload** → zip → sağ tık **Extract** (bir kez) → çıkan klasörü **Rename** ile `staging` yapın. Zip'i silin.
   ⚠️ Paketi `public_html` içine AÇMAYIN: yapılandırma, kayıtlar ve dışa aktarılan raporlar web'e açılır.
3. cPanel → **Domains** → `staging.profit360.app` → **Yönet** → **Site klasörü**: `staging/public` → **Kaydet**.
   Bu sunucuda cPanel belge kökünü `public_html` altına yazar (`/home/profit360/public_html/staging/public`) ve o klasörü boş olarak açar.
4. Sunucu konsolunda **root** olarak — boş klasörü uygulamanın `public` klasörüne giden kısayolla değiştirin ve izinleri düzeltin
   (sunucu suPHP kullanır: grubun yazabildiği PHP dosyalarını çalıştırmaz → "500 Internal Server Error"):
```bash
rmdir /home/profit360/public_html/staging/public
ln -s /home/profit360/staging/public /home/profit360/public_html/staging/public
chown -h profit360:profit360 /home/profit360/public_html/staging/public
find /home/profit360/staging -type d -exec chmod 755 {} +
find /home/profit360/staging -type f -exec chmod 644 {} +
chown -R profit360:profit360 /home/profit360/staging
```
   Not: bu sunucuda `rm` onay sorar; soruya `y` deyin ya da `rm -f` kullanın. Komutları elle yazın — web konsoluna yapıştırırken başa görünmez karakter eklenebilir.

## 6) SSL
cPanel → **SSL/TLS Status** → **Run AutoSSL** → `profit360.app`, `www`, `staging`, `mail` yeşil kilit. (DNS yayılmadan AutoSSL başarısız olur; 1. adımı bekleyin.)

## 7) Kurulum sihirbazı
Terminal'de:
```bash
cd ~/staging && /opt/cpanel/ea-php83/root/usr/bin/php bin/install.php
```
| Soru | Cevap |
|---|---|
| Ortam | `staging` (Enter) |
| Uygulama adresi | Enter → `https://staging.profit360.app` |
| Veritabanı öneki | Enter → `p360s_` |
| MySQL sunucusu / portu | Enter / Enter |
| MySQL kullanıcısı | `profit360_stg` |
| MySQL şifresi | 3. adımdaki şifre (görünmez) |

Sihirbaz root olarak değil `profit360` kullanıcısıyla çalıştırılır: önce `su -s /bin/bash - profit360`. PHP 8.3'te **sodium** yoksa (sihirbaz söyler) root olarak: `yum install -y ea-php83-php-sodium`.
| Gönderen adres | Enter → `bildirim@profit360.app` |
| SMTP | `e` → Enter (`mail.profit360.app`), Enter (`465`), Enter (kullanıcı), `bildirim@` hesabının şifresi |
| Destek e-postası | Enter → `destek@profit360.app` |
| Super Admin | kendi e-postanız, adınız, güçlü bir şifre |

## 8) Cron ve gizli dosyaların izinleri
cPanel → **Cron Jobs** → sihirbazın ekrana yazdığı üç satırı ekleyin (ya da `profit360` kullanıcısıyla `crontab -e`).
Root olarak gizli kısımları yalnız hesaba açın:
```bash
chmod 600 /home/profit360/staging/config/config.php
chmod -R go-rwx /home/profit360/staging/storage /home/profit360/staging/config
```

## 9) (Önerilir) Staging'i dışarıya kapat
cPanel → **Directory Privacy** → `staging.profit360.app` → şifre koruması. Staging yalnız ekibinize açık olur (PayTR testinde geçici kaldırırız).
Not: staging'de `robots.txt` arama motorlarını zaten engeller.

## 10) Kontrol listesi — sonuçları bana yazın (şifre değil; ✓/✗ ve hata metni)
- [ ] `https://staging.profit360.app/api/v1/health` → `{"ok":true,...}`
- [ ] `https://staging.profit360.app/` satış sitesi açılıyor
- [ ] `/app/register` ile test hesabı açılıyor, doğrulama e-postası **gelen kutusuna** düşüyor
- [ ] "Demo verileriyle keşfet" → genel bakış dolu
- [ ] Super Admin hesabıyla `/app/admin` açılıyor
- [ ] 5 dk sonra Super Admin → Sistem sağlığı: kuyruk birikmemiş (cron çalışıyor)
- [ ] phpMyAdmin "Server version"
- [ ] `~/staging/config/config.php` dosyasını bilgisayarınıza indirip güvenli yere koydunuz (app_key içinde)

## Sorun olursa
- **"veritabanı oluşturma yetkisi yok"** → 3. adımdaki GRANT'ı tekrar çalıştırın (`p360s\_%` ters bölüyle).
- **Beyaz sayfa / 500** → File Manager → `staging/storage/logs/` → son `app-*.log` dosyasının son satırlarını bana yapıştırın (hassas alanlar otomatik temizlenir).
- **Geri alma** → `~/staging` klasörünü silin, phpMyAdmin'de `p360s_` önekli veritabanlarını kaldırın. KOBIFIX360 hiçbir adımda etkilenmez.

## Canlıya geçiş (staging + HİKWO pilotu doğrulandıktan sonra)
Aynı adımlar: yeni paket → `~/production`; cPanel → Domains → `profit360.app` belge kökü `production/public` (ana alan adında değiştirilemiyorsa: `public_html`'i yedekleyip `ln -s ~/production/public ~/public_html`); veritabanı kullanıcısı `profit360_prod` + `GRANT ALL PRIVILEGES ON \`p360\_%\`.*`; sihirbazda ortam `production`, adres `https://profit360.app`, önek `p360_`. Ayrıntı: DEPLOYMENT.md.

## Güncelleme (her yeni paket)
Zip'i File Manager'da **ev dizinine** (`/home/profit360`, hiçbir klasörün içine değil) yükleyin, açmayın. Konsolda (`su -s /bin/bash - profit360` sonrası):
```bash
cd ~ && unzip -o -q profit360-<sürüm>.zip && bash ~/profit360-<sürüm>/bin/update.sh ~/staging && rm -rf ~/profit360-<sürüm> ~/profit360-<sürüm>.zip
```
Betik: yedek alır, kodu yeniler (config ve storage korunur), veritabanını günceller, izinleri düzeltir, kârlılığı motorun güncel sürümüyle yeniden hesaba kuyruğa alır.
