#!/usr/bin/env bash
# Sunucuya yüklenecek paketleri üretir: dist/profit360-<sürüm>.zip (tam kurulum / terminal güncellemesi)
#                                      dist/profit360-guncelleme-<sürüm>.zip (panelden güncelleme: Süper Yönetici → Sistem güncellemesi)
#   bash bin/build-release.sh [sürüm]
# İçerik: git'teki kod (HEAD) + üretim autoload'u (dev bağımlılıkları yok) + derlenmiş panel (public/app).
# Paketlenmeyenler: tests/, frontend kaynakları, .git, config/config.php (sunucuda install.php üretir).
set -euo pipefail
cd "$(dirname "$0")/.."
VER="${1:-$(git describe --tags --always)}"
OUT="dist/profit360-$VER"
rm -rf "$OUT" "$OUT.zip"; mkdir -p "$OUT"
[ -z "$(git status --porcelain -- src bin public composer.json)" ] || { echo "Kaydedilmemiş değişiklik var; önce commit edin." >&2; exit 1; }
git archive HEAD | tar -x -C "$OUT"
rm -rf "$OUT/tests" "$OUT/frontend" "$OUT/phpunit.xml" "$OUT/docs/screenshots"
(cd frontend && npm ci --silent && npm run build >/dev/null)
cp -r public/app "$OUT/public/app"
(cd "$OUT" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction -q)
mkdir -p "$OUT/storage"/{logs,cache,exports,uploads,backups}
echo "$VER" > "$OUT/VERSION"
# içerik denetimi: sır, test ve geliştirme bağımlılığı paketlenmez; derleme çıktıları eksiksiz olmalı
BAD=""
for f in config/config.php .env tests phpunit.xml frontend vendor/phpunit; do [ -e "$OUT/$f" ] && BAD="$BAD $f"; done
for f in vendor/autoload.php public/app/index.html public/index.php bin/migrate.php bin/update.sh bin/rollback.sh bin/doctor.php; do [ -e "$OUT/$f" ] || BAD="$BAD eksik:$f"; done
if grep -rIlE '(sk_live_|-----BEGIN (RSA |EC )?PRIVATE KEY-----|AKIA[0-9A-Z]{16})' "$OUT" --exclude-dir=vendor --exclude=build-release.sh >/dev/null 2>&1; then BAD="$BAD olası-sır"; fi
[ -z "$BAD" ] || { echo "✗ Paket içerik denetimi başarısız:$BAD" >&2; rm -rf "$OUT"; exit 1; }
MIG=$(cd "$OUT" && ls src/Modules/*/migrations/*/*.sql | sed 's#src/Modules/##; s#/migrations/#/#' | paste -sd, -)
printf '{"version":"%s","commit":"%s","built_at":"%s","php_min":"8.1","migrations":"%s"}\n' "$VER" "$(git rev-parse --short HEAD)" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$MIG" > "$OUT/MANIFEST.json"
# suPHP uyumlu izinler (grup/diğerleri yazamaz)
find "$OUT" -type d -exec chmod 755 {} +; find "$OUT" -type f -exec chmod 644 {} +; chmod 755 "$OUT/bin/build-release.sh"
(cd "$OUT" && find . -type f ! -name SHA256SUMS ! -path './storage/*' -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS)
(cd dist && zip -qr "profit360-$VER.zip" "profit360-$VER")
# panelden yüklenen güncelleme paketi (Süper Yönetici → Sistem güncellemesi)
php bin/make-update-package.php "$OUT" "$VER" "dist/profit360-guncelleme-$VER.zip"
(cd dist && sha256sum "profit360-guncelleme-$VER.zip" > "profit360-guncelleme-$VER.zip.sha256")
(cd dist && sha256sum "profit360-$VER.zip" > "profit360-$VER.zip.sha256")
rm -rf "$OUT"
echo "Hazır: dist/profit360-$VER.zip ($(du -h "dist/profit360-$VER.zip" | cut -f1))"
