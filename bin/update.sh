#!/usr/bin/env bash
# Kurulu bir PROFIT360'ı yeni paketle günceller. config/config.php ve storage/ (veriler, kayıtlar, yedekler) KORUNUR.
# Kullanım (hesap kullanıcısıyla, ör. profit360):
#   cd ~ && unzip -o -q profit360-<sürüm>.zip && bash ~/profit360-<sürüm>/bin/update.sh ~/staging
set -euo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DST="${1:?Hedef klasör gerekli, ör. ~/staging}"
DST="$(cd "$DST" && pwd)"
PHP="${PHP:-/opt/cpanel/ea-php83/root/usr/bin/php}"; [ -x "$PHP" ] || PHP="$(command -v php)"
[ -f "$DST/config/config.php" ] || { echo "Hedefte config/config.php yok: $DST kurulu bir PROFIT360 değil." >&2; exit 1; }
[ "$SRC" != "$DST" ] || { echo "Kaynak ve hedef aynı klasör." >&2; exit 1; }
echo "• Güncelleme: $(cat "$DST/VERSION" 2>/dev/null || echo ?) → $(cat "$SRC/VERSION" 2>/dev/null || echo ?)"
echo "• Yedek (veritabanları)…"; "$PHP" "$DST/bin/backup.php" >/dev/null 2>&1 || echo "  ! yedek alınamadı — devam etmeden önce kontrol edin (Ctrl+C ile durdurabilirsiniz)"; sleep 2
for d in src bin vendor public contracts docs; do rm -rf "$DST/$d.new"; cp -a "$SRC/$d" "$DST/$d.new"; done
for d in src bin vendor public contracts docs; do rm -rf "$DST/$d.old"; [ -e "$DST/$d" ] && mv "$DST/$d" "$DST/$d.old"; mv "$DST/$d.new" "$DST/$d"; done
for f in composer.json composer.lock VERSION ARCHITECTURE.md DEPLOYMENT.md CHANGELOG.md; do [ -f "$SRC/$f" ] && cp -a "$SRC/$f" "$DST/$f"; done
cp -a "$SRC/config/config.example.php" "$DST/config/config.example.php"
find "$DST" -path "$DST/storage" -prune -o -path "$DST/config" -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} +
chmod 600 "$DST/config/config.php"; chmod -R go-rwx "$DST/storage" "$DST/config"
echo "• Veritabanı güncellemesi…"; "$PHP" "$DST/bin/migrate.php" | tail -n 3
echo "• Kârlılık yeniden hesabı kuyruğa…"; "$PHP" "$DST/bin/recalc-all.php" || true
for d in src bin vendor public contracts docs; do rm -rf "$DST/$d.old"; done
echo "✓ Güncellendi. Eski sürüme dönmek gerekirse: önceki paketle aynı komutu çalıştırın."
