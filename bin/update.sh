#!/usr/bin/env bash
# Kurulu bir PROFIT360'ı yeni paketle GÜVENLİ biçimde günceller. config/config.php ve storage/ (veriler, kayıtlar, yedekler) KORUNUR.
# Kullanım (hesap kullanıcısıyla, ör. profit360):
#   cd ~ && unzip -o -q profit360-<sürüm>.zip && bash ~/profit360-<sürüm>/bin/update.sh ~/staging
# Adımlar:
#   1) Paket bütünlüğü (SHA256SUMS) ve ön kontroller (PHP, eklentiler, veritabanı, disk) — sorun varsa HİÇBİR ŞEY DEĞİŞMEDEN durur
#   2) Bakım modu (dosya bayrağı; worker ve cron iş almaz)
#   3) Veritabanı yedeği — alınamazsa durur (yalnız --no-backup ile atlanabilir; ÖNERİLMEZ)
#   4) Mevcut kodun arşivi: storage/releases/<eski-sürüm>-<zaman>.tar.gz (son 5 tutulur)
#   5) Kod değişimi → migration → (hata olursa kod otomatik geri alınır, bakım modu açık kalır)
#   6) Kâr yeniden hesabı kuyruğa, sağlık raporu, bakım modu kapanır
# Geri dönüş: bash ~/staging/storage/releases/rollback.sh ~/staging   (ayrıntı: DEPLOYMENT.md "Geri dönüş")
set -euo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DST="${1:?Hedef klasör gerekli, ör. ~/staging}"; shift || true
NOBACKUP=0; for a in "$@"; do [ "$a" = "--no-backup" ] && NOBACKUP=1; done
DST="$(cd "$DST" && pwd)"
PHP="${PHP:-/opt/cpanel/ea-php83/root/usr/bin/php}"; [ -x "$PHP" ] || PHP="$(command -v php)"
DIRS="src bin vendor public contracts docs"
FILES="composer.json composer.lock VERSION MANIFEST.json SHA256SUMS ARCHITECTURE.md DEPLOYMENT.md CHANGELOG.md"
say() { echo "• $*"; }; die() { echo "✗ $*" >&2; exit 1; }

[ -f "$DST/config/config.php" ] || die "Hedefte config/config.php yok: $DST kurulu bir PROFIT360 değil."
[ "$SRC" != "$DST" ] || die "Kaynak ve hedef aynı klasör."
OLD="$(cat "$DST/VERSION" 2>/dev/null || echo bilinmiyor)"; NEW="$(cat "$SRC/VERSION" 2>/dev/null || echo bilinmiyor)"
say "Güncelleme: $OLD → $NEW ($DST)"

# 1) bütünlük
if [ -f "$SRC/SHA256SUMS" ]; then
  (cd "$SRC" && sha256sum --quiet -c SHA256SUMS) || die "Paket bütünlük kontrolü BAŞARISIZ (dosya eksik/bozuk). Paketi yeniden indirin; hiçbir şey değiştirilmedi."
  say "Paket bütünlüğü doğrulandı ($(wc -l < "$SRC/SHA256SUMS") dosya)"
else echo "  ! SHA256SUMS yok (eski paket biçimi) — bütünlük kontrolü atlandı"; fi
# ön kontroller: yeni kodun gereksinimleri, mevcut yapılandırmayla
# (paket klasörü geçici olarak mevcut yapılandırma ve storage'a bağlanır, sonra eski hâline döner — paket yeniden kullanılabilir kalır)
cp "$DST/config/config.php" "$SRC/config/config.php"; chmod 600 "$SRC/config/config.php"
[ -e "$SRC/storage.pkg" ] || mv "$SRC/storage" "$SRC/storage.pkg"; ln -sfn "$DST/storage" "$SRC/storage"
PRE=0; "$PHP" "$SRC/bin/doctor.php" --preflight > /tmp/p360-preflight.$$ 2>&1 || PRE=$?
rm -f "$SRC/config/config.php" "$SRC/storage"; mv "$SRC/storage.pkg" "$SRC/storage"
if [ "$PRE" -ge 2 ]; then cat /tmp/p360-preflight.$$; rm -f /tmp/p360-preflight.$$; die "Ön kontrolde KRİTİK sorun var; hiçbir şey değiştirilmedi."; fi
rm -f /tmp/p360-preflight.$$; say "Ön kontroller tamam (PHP, eklentiler, veritabanı, disk)"

# 2) bakım modu
MFLAG="$DST/storage/.maintenance"; echo "update $OLD -> $NEW $(date -Is)" > "$MFLAG"
trap 'echo "✗ Güncelleme yarıda kaldı. Bakım modu AÇIK bırakıldı ($MFLAG). Durum: php $DST/bin/doctor.php — geri dönüş: bash $REL/rollback.sh $DST" >&2' ERR
say "Bakım modu açıldı (kullanıcılar kısa bir bakım mesajı görür; worker/cron iş almaz)"
sleep 3   # çalışan worker döngüsünün bitmesi için

# 3) veritabanı yedeği
BK=""
if [ "$NOBACKUP" -eq 0 ]; then
  say "Veritabanı yedeği alınıyor…"
  OUT="$("$PHP" "$DST/bin/backup.php" 2>&1)" || { rm -f "$MFLAG"; trap - ERR; echo "$OUT" >&2; die "Yedek ALINAMADI; güncelleme durduruldu, hiçbir şey değiştirilmedi (bakım modu kapatıldı)."; }
  BK="$(echo "$OUT" | sed -n 's/^tamam: \([^ ]*\).*/\1/p' | tail -1)"; say "Yedek: ${BK:-?}"
else echo "  ! --no-backup: yedek ATLANDI"; fi

# 4) mevcut kodun arşivi
REL="$DST/storage/releases"; mkdir -p "$REL"; chmod 700 "$REL"
SNAP="$REL/${OLD//[^A-Za-z0-9._-]/_}-$(date +%Y%m%d-%H%M%S).tar.gz"
EXIST=""; for d in $DIRS; do [ -e "$DST/$d" ] && EXIST="$EXIST $d"; done
for f in $FILES; do [ -f "$DST/$f" ] && EXIST="$EXIST $f"; done
tar -C "$DST" -czf "$SNAP" $EXIST; say "Kod arşivi: $SNAP"
cp "$SRC/bin/rollback.sh" "$REL/rollback.sh"; chmod 700 "$REL/rollback.sh"   # eski sürüme dönülse de geri dönüş aracı kalsın
ls -1t "$REL"/*.tar.gz 2>/dev/null | tail -n +6 | xargs -r rm -f

# 5) kod değişimi + migration
for d in $DIRS; do rm -rf "$DST/$d.new"; cp -a "$SRC/$d" "$DST/$d.new"; done
for d in $DIRS; do rm -rf "$DST/$d.old"; [ -e "$DST/$d" ] && mv "$DST/$d" "$DST/$d.old"; mv "$DST/$d.new" "$DST/$d"; done
for f in $FILES; do [ -f "$SRC/$f" ] && cp -a "$SRC/$f" "$DST/$f"; done
cp -a "$SRC/config/config.example.php" "$DST/config/config.example.php"
find "$DST" -path "$DST/storage" -prune -o -path "$DST/config" -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} +
chmod 600 "$DST/config/config.php"; chmod -R go-rwx "$DST/storage" "$DST/config"
say "Veritabanı güncellemesi…"
if ! "$PHP" "$DST/bin/migrate.php" > /tmp/p360-migrate.$$ 2>&1; then
  tail -n 15 /tmp/p360-migrate.$$ >&2; rm -f /tmp/p360-migrate.$$
  echo "✗ Migration BAŞARISIZ. Kod eski sürüme geri alınıyor…" >&2
  for d in $DIRS; do rm -rf "$DST/$d"; [ -e "$DST/$d.old" ] && mv "$DST/$d.old" "$DST/$d"; done
  tar -C "$DST" -xzf "$SNAP" $(for f in $FILES; do tar -tzf "$SNAP" | grep -qx "$f" && echo "$f"; done) 2>/dev/null || true
  trap - ERR
  die "Kod $OLD sürümüne geri alındı; bakım modu AÇIK. Veritabanı kısmen güncellenmiş olabilir: php $DST/bin/doctor.php ile kontrol edin; gerekirse veritabanını yedekten dönün: bash $REL/rollback.sh $DST --db ${BK:-<yedek-klasörü>}"
fi
tail -n 3 /tmp/p360-migrate.$$; rm -f /tmp/p360-migrate.$$
for d in $DIRS; do rm -rf "$DST/$d.old"; done
echo "{\"from\":\"$OLD\",\"to\":\"$NEW\",\"at\":\"$(date -Is)\",\"backup\":\"$BK\",\"code_snapshot\":\"$SNAP\"}" > "$REL/last_update.json"

# 6) son adımlar
say "Kârlılık yeniden hesabı kuyruğa…"; "$PHP" "$DST/bin/recalc-all.php" >/dev/null 2>&1 || echo "  ! recalc-all çalışmadı (worker sonra yeniden dener)"
rm -f "$MFLAG"; trap - ERR
say "Bakım modu kapatıldı"
"$PHP" "$DST/bin/doctor.php" --preflight | tail -n 4 || true
echo "✓ Güncellendi: $OLD → $NEW. Tam sağlık raporu: php $DST/bin/doctor.php"
echo "  Geri dönüş gerekirse: bash $REL/rollback.sh $DST            (yalnız kod)"
echo "                         bash $REL/rollback.sh $DST --db $BK   (kod + veritabanı)"
