#!/usr/bin/env bash
# PROFIT360 geri dönüş (rollback).
# Araç her güncellemede storage/releases/rollback.sh olarak da saklanır (eski sürüme dönüldükten sonra da kullanılabilsin):
#   bash ~/staging/storage/releases/rollback.sh ~/staging           → KOD: son güncellemeden önceki sürüme döner (veritabanına dokunmaz)
#   bash ~/staging/storage/releases/rollback.sh ~/staging --snapshot <arşiv.tar.gz> → belirli kod arşivine döner
#   bash ~/staging/storage/releases/rollback.sh ~/staging --db <yedek-klasörü>      → kod + VERİTABANLARI yedekteki hâline döner
#                                                                       (yedekten SONRA girilen veriler KAYBOLUR; "evet" onayı istenir)
# Dönmeden önce mevcut kod da arşivlenir (storage/releases/rollback-from-…), yani geri dönüş de geri alınabilir.
set -euo pipefail
DST="${1:?Hedef klasör gerekli, ör. ~/staging}"; shift || true
DST="$(cd "$DST" && pwd)"
SNAP=""; DBDIR=""; YES=0
while [ $# -gt 0 ]; do case "$1" in
  --snapshot) SNAP="$2"; shift 2;; --db) DBDIR="$2"; shift 2;; --yes) YES=1; shift;; *) echo "Bilinmeyen seçenek: $1" >&2; exit 2;; esac; done
PHP="${PHP:-/opt/cpanel/ea-php83/root/usr/bin/php}"; [ -x "$PHP" ] || PHP="$(command -v php)"
DIRS="src bin vendor public contracts docs"
FILES="composer.json composer.lock VERSION MANIFEST.json SHA256SUMS ARCHITECTURE.md DEPLOYMENT.md CHANGELOG.md"
REL="$DST/storage/releases"
[ -f "$DST/config/config.php" ] || { echo "✗ $DST kurulu bir PROFIT360 değil." >&2; exit 1; }
if [ -z "$SNAP" ]; then SNAP="$(ls -1t "$REL"/*.tar.gz 2>/dev/null | grep -v '/rollback-from-' | head -1 || true)"; fi
[ -n "$SNAP" ] && [ -f "$SNAP" ] || { echo "✗ Kod arşivi bulunamadı ($REL). Önceki sürümün paketiyle update.sh çalıştırarak da dönebilirsiniz." >&2; exit 1; }
tar -tzf "$SNAP" >/dev/null || { echo "✗ Arşiv bozuk: $SNAP" >&2; exit 1; }
CUR="$(cat "$DST/VERSION" 2>/dev/null || echo bilinmiyor)"; TO="$(tar -xzOf "$SNAP" VERSION 2>/dev/null || echo bilinmiyor)"
echo "• Geri dönüş: $CUR → $TO (arşiv: $(basename "$SNAP"))"
if [ -n "$DBDIR" ]; then
  [ -d "$DBDIR" ] && ls "$DBDIR"/*.sql.gz >/dev/null 2>&1 || { echo "✗ Yedek klasöründe .sql.gz yok: $DBDIR" >&2; exit 1; }
  echo "! VERİTABANLARI şu yedeğe dönecek: $DBDIR ($(ls "$DBDIR"/*.sql.gz | wc -l) veritabanı). Yedekten sonra girilen TÜM veriler kaybolur."
  if [ "$YES" -eq 0 ]; then read -r -p "  Devam etmek için 'evet' yazın: " A; [ "$A" = "evet" ] || { echo "Vazgeçildi."; exit 0; }; fi
fi
MFLAG="$DST/storage/.maintenance"; echo "rollback $CUR -> $TO $(date -Is)" > "$MFLAG"; sleep 3
echo "• Bakım modu açıldı"
mkdir -p "$REL"; CURSNAP="$REL/rollback-from-${CUR//[^A-Za-z0-9._-]/_}-$(date +%Y%m%d-%H%M%S).tar.gz"
EXIST=""; for d in $DIRS; do [ -e "$DST/$d" ] && EXIST="$EXIST $d"; done; for f in $FILES; do [ -f "$DST/$f" ] && EXIST="$EXIST $f"; done
tar -C "$DST" -czf "$CURSNAP" $EXIST; echo "• Mevcut kod arşivlendi: $CURSNAP"
if [ -n "$DBDIR" ]; then
  # veritabanı, kod değişmeden ÖNCE mevcut kodun aracıyla geri yüklenir (--clean: sonraki sürümün eklediği tablolar kalmasın)
  CLEAN=""; grep -q -- '--clean' "$DST/bin/restore.php" 2>/dev/null && CLEAN="--clean"
  [ -n "$CLEAN" ] || echo "  ! Bu sürümün geri yükleme aracı --clean bilmiyor: sonraki sürümün eklediği tablolar kalabilir"
  for f in "$DBDIR"/*.sql.gz; do
    db="$(basename "$f" .sql.gz)"; echo "  ↺ $db"
    "$PHP" "$DST/bin/restore.php" "$f" "$db" --force $CLEAN
  done
  echo "• Veritabanları yedeğe döndürüldü"
fi
for d in $DIRS; do rm -rf "$DST/$d"; done; for f in MANIFEST.json SHA256SUMS; do rm -f "$DST/$f"; done
tar -C "$DST" -xzf "$SNAP"
find "$DST" -path "$DST/storage" -prune -o -path "$DST/config" -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} +
echo "• Kod geri alındı: $(cat "$DST/VERSION" 2>/dev/null || echo ?)"
rm -f "$MFLAG"; echo "• Bakım modu kapatıldı"
[ -f "$DST/bin/doctor.php" ] && "$PHP" "$DST/bin/doctor.php" --preflight | tail -n 3 || true
cp "$0" "$REL/rollback.sh" 2>/dev/null || true; chmod 700 "$REL/rollback.sh" 2>/dev/null || true
echo "✓ Geri dönüş tamam. Bu geri dönüşü geri almak için: bash $REL/rollback.sh $DST --snapshot $CURSNAP"
