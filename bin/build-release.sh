#!/usr/bin/env bash
# Sunucuya yüklenecek kurulum paketini üretir: dist/profit360-<sürüm>.zip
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
# suPHP uyumlu izinler (grup/diğerleri yazamaz)
find "$OUT" -type d -exec chmod 755 {} +; find "$OUT" -type f -exec chmod 644 {} +; chmod 755 "$OUT/bin/build-release.sh"
(cd dist && zip -qr "profit360-$VER.zip" "profit360-$VER")
rm -rf "$OUT"
echo "Hazır: dist/profit360-$VER.zip ($(du -h "dist/profit360-$VER.zip" | cut -f1))"
