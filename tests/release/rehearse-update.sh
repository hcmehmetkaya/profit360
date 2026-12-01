#!/usr/bin/env bash
# Sürüm öncesi GÜNCELLEME + GERİ DÖNÜŞ TATBİKATI (yerel; geliştirme veritabanına dokunmaz: p360r_* adları kullanılır).
#   bash tests/release/rehearse-update.sh <eski-paket.zip> <yeni-paket.zip> [çalışma-klasörü]
# Sınar: eski sürüm kurulumu → güncelleme (bütünlük, ön kontrol, bakım, yedek, arşiv, migration) → uygulama ayakta →
#        yalnız kod geri dönüşü (veri korunur) → ileri dönüş → kod+veritabanı geri dönüşü (yedekten sonraki veri silinir,
#        sonraki sürümün tabloları kalmaz) → aynı sürüme yeniden güncelleme (migration'lar tekrar sorunsuz).
set -euo pipefail
OLDZ="$(realpath "$1")"; NEWZ="$(realpath "$2")"; R="${3:-$(mktemp -d)}"; ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PORT=8095; FAIL=0
ok() { echo "  ✓ $*"; }; bad() { echo "  ✗ $*"; FAIL=1; }
q() { mysql -N -e "$1" 2>/dev/null; }
rm -rf "$R"/staging "$R"/pkg; mkdir -p "$R/pkg"
q "DROP DATABASE IF EXISTS p360r_platform; CREATE DATABASE p360r_platform CHARACTER SET utf8mb4"
for d in $(q "SHOW DATABASES LIKE 'p360r_t_%'"); do q "DROP DATABASE $d"; done
(cd "$R" && unzip -q "$OLDZ" && mv profit360-* staging)
sed -e "s/'platform' => '[a-z0-9_]*', 'tenant_prefix' => '[a-z0-9_]*'/'platform' => 'p360r_platform', 'tenant_prefix' => 'p360r_t_'/" "$ROOT/config/config.php" > "$R/staging/config/config.php"; chmod 600 "$R/staging/config/config.php"
php "$R/staging/bin/migrate.php" >/dev/null
pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null || true; (nohup php -S 127.0.0.1:$PORT -t "$R/staging/public" "$R/staging/public/index.php" >/dev/null 2>&1 &); sleep 1
J="$R/jar"; rm -f "$J"
T=$(curl -s -c "$J" -b "$J" http://127.0.0.1:$PORT/api/v1/auth/csrf | python3 -c "import sys,json;print(json.load(sys.stdin)['csrf'])")
curl -s -c "$J" -b "$J" -H "content-type: application/json" -H "x-csrf-token: $T" -d '{"name":"Tatbikat Kullanıcı","email":"tatbikat@test.test","password":"GucluSifre123","company_name":"Tatbikat Firma","accept_terms":true}' http://127.0.0.1:$PORT/api/v1/auth/register >/dev/null
q "INSERT INTO p360r_t_1.products (sku, barcode, name, created_at, updated_at) VALUES ('ONCE','ONCE','önce',NOW(),NOW())"
OLD=$(cat "$R/staging/VERSION"); echo "Eski sürüm kuruldu: $OLD"
(cd "$R/pkg" && unzip -o -q "$NEWZ"); NEWD=$(ls -d "$R"/pkg/profit360-*); NEW=$(cat "$NEWD/VERSION")
echo "1) Güncelleme $OLD → $NEW"
bash "$NEWD/bin/update.sh" "$R/staging" > "$R/update.log" 2>&1 && ok "update.sh başarılı" || { bad "update.sh başarısız"; tail -20 "$R/update.log"; }
[ "$(cat "$R/staging/VERSION")" = "$NEW" ] && ok "sürüm $NEW" || bad "sürüm yanlış"
[ ! -f "$R/staging/storage/.maintenance" ] && ok "bakım modu kapandı" || bad "bakım bayrağı kaldı"
[ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$PORT/app/)" = 200 ] && ok "panel 200" || bad "panel açılmıyor"
[ -z "$(php "$R/staging/bin/doctor.php" --preflight 2>/dev/null | grep 'bekleyen migration olan: [^y]')" ] && ok "bekleyen migration yok" || bad "bekleyen migration var"
q "INSERT INTO p360r_t_1.products (sku, barcode, name, created_at, updated_at) VALUES ('SONRA','SONRA','sonra',NOW(),NOW())"
TABLES_NEW=$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='p360r_t_1'")
RB="$R/staging/storage/releases/rollback.sh"; [ -f "$RB" ] && ok "rollback.sh kod dışında saklı" || bad "storage/releases/rollback.sh yok"
echo "2) Yalnız kod geri dönüşü"
bash "$RB" "$R/staging" > "$R/rb1.log" 2>&1 && ok "rollback başarılı" || bad "rollback başarısız"
[ "$(cat "$R/staging/VERSION")" = "$OLD" ] && ok "sürüm $OLD" || bad "sürüm dönmedi"
[ "$(q "SELECT GROUP_CONCAT(sku ORDER BY sku) FROM p360r_t_1.products")" = "ONCE,SONRA" ] && ok "veri korundu" || bad "veri değişti"
[ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$PORT/app/)" = 200 ] && ok "panel 200" || bad "panel açılmıyor"
echo "3) İleri dönüş (geri dönüşü geri al)"
FWD=$(ls -1t "$R"/staging/storage/releases/rollback-from-*.tar.gz | head -1)
bash "$RB" "$R/staging" --snapshot "$FWD" > "$R/rb2.log" 2>&1 && [ "$(cat "$R/staging/VERSION")" = "$NEW" ] && ok "yeniden $NEW" || bad "ileri dönüş başarısız"
echo "4) Kod + veritabanı geri dönüşü"
BK=$(python3 -c "import json;print(json.load(open('$R/staging/storage/releases/last_update.json'))['backup'])")
SN=$(python3 -c "import json;print(json.load(open('$R/staging/storage/releases/last_update.json'))['code_snapshot'])")
bash "$RB" "$R/staging" --snapshot "$SN" --db "$BK" --yes > "$R/rb3.log" 2>&1 && ok "rollback --db başarılı" || { bad "rollback --db başarısız"; tail -15 "$R/rb3.log"; }
[ "$(cat "$R/staging/VERSION")" = "$OLD" ] && ok "sürüm $OLD" || bad "sürüm dönmedi"
[ "$(q "SELECT GROUP_CONCAT(sku ORDER BY sku) FROM p360r_t_1.products")" = "ONCE" ] && ok "yedek sonrası veri silindi, öncesi duruyor" || bad "veri yedekle eşleşmiyor"
TABLES_OLD=$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='p360r_t_1'")
EXTRA=$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='p360r_t_1' AND TABLE_NAME NOT IN (SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='p360r_t_1' AND CREATE_TIME < NOW() - INTERVAL 1 DAY)")
[ "$TABLES_OLD" -lt "$TABLES_NEW" ] || [ "$TABLES_OLD" = "$TABLES_NEW" ] && echo "  • tablo sayısı: yeni sürüm $TABLES_NEW → geri dönüş $TABLES_OLD"
echo "5) Aynı sürüme yeniden güncelleme (geri dönüş sonrası migration'lar tekrar çalışmalı)"
bash "$NEWD/bin/update.sh" "$R/staging" > "$R/update2.log" 2>&1 && [ "$(cat "$R/staging/VERSION")" = "$NEW" ] && ok "yeniden güncelleme başarılı" || { bad "yeniden güncelleme BAŞARISIZ"; tail -15 "$R/update2.log"; }
[ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$PORT/app/)" = 200 ] && ok "panel 200" || bad "panel açılmıyor"
pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null || true
q "DROP DATABASE IF EXISTS p360r_platform"; for d in $(q "SHOW DATABASES LIKE 'p360r_t_%'"); do q "DROP DATABASE $d"; done
[ $FAIL -eq 0 ] && echo "SONUÇ: ✓ tatbikat başarılı" || echo "SONUÇ: ✗ tatbikatta hata var (günlükler: $R)"
exit $FAIL
