# PROFIT360 staging kurulumu — KOBIFIX360 VPS'i (fix.kobifix360.com)

| | Staging (şimdi) | Canlı (sonra) |
|---|---|---|
| Adres | https://profit-staging.kobifix360.com | **https://profit.kobifix360.com** |
| cPanel hesabı | `p360stg` | `profit360` |
| Veritabanı öneki | `p360s_` | `p360_` |
| Ortam | `staging` | `production` |

> **KOBIFIX360'a dokunulmaz.** PROFIT360 ayrı bir cPanel hesabında, ayrı veritabanlarıyla çalışır. `kobifix` hesabının dosyaları, veritabanları ve cron'ları değişmez.
> **DNS değişikliği gerekmez:** `*.kobifix360.com` joker kaydı zaten VPS'i gösteriyor.
> **Şifreleri hiçbir sohbete yazmayın.** Her şifre yalnız WHM/cPanel ekranına ya da kurulum sihirbazına girilir.

Süre: yaklaşık 30 dakika. Gerekenler: WHM root girişi ve `profit360-0.5.1-staging.zip` kurulum paketi.

---

## 1) WHM: ayrı hesap aç
WHM → **Account Functions → Create a New Account**
- Domain: `profit-staging.kobifix360.com`
- Username: `p360stg`
- Password: WHM'nin ürettiği güçlü şifre (kaydedin)
- Paket: KOBIFIX hesabınızla aynı ya da varsayılan

WHM "bu alan adı başka bir hesaba ait bir alan adının alt alanı" uyarısı verirse: **Server Configuration → Tweak Settings → Domains → "Allow WHM users to create subdomains across accounts" = On**, sonra tekrar deneyin.

WHM → **Software → MultiPHP Manager**: `profit-staging.kobifix360.com` için **PHP 8.3**. (KOBIFIX360 için açılan eklentiler — sodium, zip, curl, mbstring, pdo_mysql, openssl — yeterli.)

## 2) Veritabanı kullanıcısı (WHM phpMyAdmin)
PROFIT360 her müşteri firmasına **ayrı veritabanı** açar; bu yüzden kullanıcının `p360s_` önekli veritabanı oluşturabilmesi gerekir (cPanel'in sihirbazı bunu veremez).

WHM → **SQL Services → phpMyAdmin** → üst menüden **SQL** → aşağıyı yapıştırın, `BURAYA_GUCLU_SIFRE` yerine kendi şifrenizi yazın → **Go**:
```sql
CREATE USER 'p360stg_app'@'localhost' IDENTIFIED BY 'BURAYA_GUCLU_SIFRE';
GRANT ALL PRIVILEGES ON `p360s\_%`.* TO 'p360stg_app'@'localhost';
FLUSH PRIVILEGES;
```
Bu kullanıcı **yalnız** `p360s_` ile başlayan veritabanlarına erişebilir; KOBIFIX360 veritabanlarını göremez.
phpMyAdmin ana sayfasındaki **"Server version"** değerini not edin (MySQL 8.0+ ya da MariaDB 10.6+ önerilir; daha eskiyse de çalışır, bana bildirin).

## 3) Paketi yükle
cPanel'e **p360stg** ile girin (WHM → List Accounts → cP simgesi).
- **File Manager** → ev dizini (`/home/p360stg`) → **Upload** → `profit360-0.5.1-staging.zip`
- Zip'e sağ tık → **Extract** → çıkan `profit360-0.5.1-staging` klasörünü **Rename** ile `profit360` yapın.

## 4) Sitenin belge kökünü bağla
cPanel → **Terminal** (yoksa: WHM → Packages → Feature Manager → "Terminal" açın, ya da SSH):
```bash
cd ~ && mv public_html public_html.eski && ln -s ~/profit360/public ~/public_html
```
(Uygulamanın yalnız `public/` klasörü web'e açılır; kod, yapılandırma ve dosyalar dışarıda kalır.)

## 5) Kurulum sihirbazı
Aynı Terminal'de:
```bash
cd ~/profit360 && /opt/cpanel/ea-php83/root/usr/bin/php bin/install.php
```
Sorulara cevaplar:
| Soru | Cevap |
|---|---|
| Ortam | `staging` (Enter) |
| Uygulama adresi | Enter (`https://profit-staging.kobifix360.com`) |
| Veritabanı öneki | Enter (`p360s_`) |
| MySQL sunucusu / portu | Enter / Enter |
| MySQL kullanıcısı | `p360stg_app` |
| MySQL şifresi | 2. adımdaki şifre (ekranda görünmez) |
| Gönderen adres | Enter (`bildirim@kobifix360.com`) |
| SMTP | `e` → sunucu `mail.kobifix360.com`, port `465`, kullanıcı `bildirim@kobifix360.com`, şifresi (görünmez) |
| Destek e-postası | Enter (`destek@kobifix360.com`) |
| Super Admin | kendi e-postanız, adınız, güçlü bir şifre |

Sihirbaz bitince **cron satırlarını** ekranda yazar.

## 6) Cron
cPanel → **Cron Jobs** → sihirbazın yazdığı üç satırı tek tek ekleyin (Minute/Hour/Day/Month/Weekday alanlarına `*` veya `15 2 * * *`, Command alanına komut).

## 7) SSL
cPanel → **SSL/TLS Status** → **Run AutoSSL** → `profit-staging.kobifix360.com` yeşil kilit.

## 8) (Önerilir) Staging'i dışarıya kapat
cPanel → **Directory Privacy** → `public_html` → "Password protect this directory" → kullanıcı ve şifre. Böylece staging yalnız sizin ekibinize açık olur. (PayTR testinden önce bunu geçici kaldırmamız gerekecek.)

## 9) Kontrol listesi — sonuçları bana yazın (şifre değil, yalnız ✓ / ✗ ve ekrandaki hata metni)
- [ ] `https://profit-staging.kobifix360.com/api/v1/health` → `{"ok":true,...}`
- [ ] `https://profit-staging.kobifix360.com/` satış sitesi açılıyor
- [ ] `/app/register` ile yeni bir test hesabı açılıyor, doğrulama e-postası geliyor
- [ ] Panelde "Demo verileriyle keşfet" → genel bakış dolu görünüyor
- [ ] Super Admin hesabıyla `/app/admin` açılıyor
- [ ] 5 dakika sonra Super Admin → Sistem sağlığı: kuyruk birikmemiş (cron çalışıyor)
- [ ] phpMyAdmin "Server version" değeri
- [ ] `config/config.php` dosyasını File Manager'dan bilgisayarınıza indirip güvenli bir yere koydunuz

## Sorun olursa
- **"Kullanıcının ... veritabanı oluşturma yetkisi yok"** → 2. adımdaki GRANT satırını tekrar çalıştırın (alt çizgiler `\_` ile yazılmalı).
- **Beyaz sayfa / 500** → File Manager → `profit360/storage/logs/` altındaki son `app-*.log` dosyasının son satırlarını bana yapıştırın (şifre içermez; hassas alanlar otomatik temizlenir).
- **Geri alma**: `rm ~/public_html && mv ~/public_html.eski ~/public_html`; phpMyAdmin'de `p360s_` önekli veritabanlarını silin; WHM'de `p360stg` hesabını kaldırın. KOBIFIX360 hiçbir adımda etkilenmez.

## Sonraki adım: HİKWO pilotu
Staging çalışınca: HİKWO firması staging'de kaydolur → **Pazaryerleri → Trendyol bağla** ekranına Satıcı ID, API Key ve API Secret'ı **kendiniz** girersiniz (bana iletmeyin; anahtarlar sunucuda şifrelenerek saklanır) → ilk senkronizasyon → `docs/MARKETPLACE_MAPPING.md` doğrulaması.
