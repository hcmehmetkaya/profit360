# Staging kabul adımları — V0.8.1 (staging.profit360.app)

Bu adımlar sunucuda **sizin** tarafınızdan çalıştırılır (geliştirme ortamının sunucuya erişimi yoktur). Her adımın beklenen çıktısı yazılıdır;
farklı bir çıktı görürseniz **durun** ve ekran görüntüsünü gönderin. Canlı sunucuda değişiklik yapan tek adım **4. adımdır** (onayınızla).

Komutlarda `su` satırını **elle yazın** (kopyalamada görünmez karakter sorunu yaşandı).

## 0. Ön koşul — cron satırları (root)
```bash
crontab -l -u profit360
```
Beklenen: `bin/worker.php` ve `bin/cron.php` için her dakika çalışan iki satır (gece yedeği için `bin/backup.php` satırı önerilir).

## 1. Yedeğin sunucuda çalıştığını doğrula (salt-okunur sayılır: yalnız yedek dosyası üretir)
```bash
su -s /bin/bash - profit360
```
```bash
cd ~/staging && /opt/cpanel/ea-php83/root/usr/bin/php bin/backup.php
```
Beklenen: `tamam: …/storage/backups/<tarih> (N veritabanı)`. **Hata verirse güncellemeye geçmeyin**: yeni güncelleme aracı yedek alınamazsa durur.

## 2. Paketi yükle ve bütünlüğünü doğrula
`profit360-0.8.1-staging.zip` ve `profit360-0.8.1-staging.zip.sha256` dosyalarını `/home/profit360` klasörüne yükleyin.
```bash
cd ~ && sha256sum -c profit360-0.8.1-staging.zip.sha256
```
Beklenen: `profit360-0.8.1-staging.zip: OK`

## 3. Kurulu sürümü ve sağlığı kaydet (salt-okunur)
```bash
cat ~/staging/VERSION
```
Beklenen: `0.6.0-staging` (ya da 0.7.x/0.8.0 kurulduysa o). Bu değeri not edin.

## 4. Güncelleme (CANLI DEĞİŞİKLİK — onaylı)
```bash
cd ~ && unzip -o -q profit360-0.8.1-staging.zip && bash ~/profit360-0.8.1-staging/bin/update.sh ~/staging
```
Beklenen sıra: `Paket bütünlüğü doğrulandı` → `Ön kontroller tamam` → `Bakım modu açıldı` → `Yedek: …` → `Kod arşivi: …` →
`Veritabanı güncellemesi…` → `Bakım modu kapatıldı` → `✓ Güncellendi: … → 0.8.1-staging`.
Son satırlardaki **iki geri dönüş komutunu** bir yere kaydedin.

Bir şey ters giderse: araç kendisi durur ve ne yapılacağını yazar. Elle geri dönüş:
```bash
bash ~/staging/storage/releases/rollback.sh ~/staging
```

## 5. Tam sağlık raporu (salt-okunur)
```bash
cd ~/staging && /opt/cpanel/ea-php83/root/usr/bin/php bin/doctor.php
```
Beklenen: `Sonuç: ✓ sorun yok` ya da yalnız açıklanabilir uyarılar. **Çıktının tamamının ekran görüntüsünü gönderin.**
Özellikle: Worker ve Zamanlayıcı “son çalışma” 5 dakikadan yeni, bekleyen migration yok, HİKWO Trendyol “son başarılı” 3 saatten yeni.

## 6. Buybox servisini gerçek hesapta doğrula (salt-okunur)
```bash
cd ~/staging && /opt/cpanel/ea-php83/root/usr/bin/php bin/probe-trendyol-buybox.php <firma-kodu>
```
Beklenen: `✓ Servis çalışıyor.` ve 3 barkod için sıra/fiyat. Hata olursa mesajı gönderin (gövde biçimi buna göre düzeltilir).
Sonra panelde **Finans → Buybox → Verileri güncelle**; 5 dakika sonra ekran görüntüsü.

## 7. Promosyon Kârlılığı (panelde)
Sırayla yükleyin: Ürün Komisyon Tarifesi → Avantajlı Ürün Etiketi → Flaş Ürünler. Kontrol (Taş Mix, barkod 6456TY4564544):
| Ekran | Beklenen |
|---|---|
| Komisyon tarifesi | 1. aralık 185,08 ve üstü %18 · 2. 174,53–185,07 %14,5 · 3. 165,07–174,52 %12,9 · 4. 165,06 ve altı %11,4; “Şu an” 1. aralık (260,30) |
| Avantajlı etiket | Avantaj 185,07 → %14,5 · Çok Avantaj 174,52 → %12,9 · Süper Avantaj 165,06 → %11,4 (komisyon “tariff” kaynaklı) |
| Flaş | Premium Taş Tozu 5 Kg (5645FHDFHGDF44): 216,82 → %10,1 |
Maliyeti girilmemiş ürünlerde kâr gösterilmemeli (“Kâr için ürün maliyeti girin”).

## 8. Finansal gerileme kontrolü
Sipariş **11867290381**: Pazaryeri karşılaştırması → Komisyon sonrası 205,25 · Beklenen hakediş 101,57 (Trendyol paneliyle aynı).

## Geri bildirim
5, 6, 7 ve 8. adımların ekran görüntüleri. Bunlar `docs/reports/SERVER_ACCEPTANCE_0.8.1.md` raporuna işlenecek.
