<?php
// Panelden yüklenen güncelleme paketini üretir (bin/build-release.sh çağırır):
//   php bin/make-update-package.php <paket-klasörü> <sürüm> <çıktı.zip>
// GUNCELLEME.json: {app, version, commit, built_at, notes (CHANGELOG'daki ilgili bölüm), files: {yol: sha256}}.
// Kurallar panelle aynıdır (Updater::pathError): storage/ ve config/config.php girmez; izin verilmeyen türler atlanır ve listelenir.
declare(strict_types=1);
require dirname(__DIR__) . '/src/Modules/Admin/Updater.php';
require dirname(__DIR__) . '/src/Modules/Admin/UpdateError.php';
use Profit360\Modules\Admin\Updater;

[, $src, $ver, $out] = $argv + [null, null, null, null];
if (!$src || !$ver || !$out || !is_dir($src)) { fwrite(STDERR, "Kullanım: php bin/make-update-package.php <klasör> <sürüm> <çıktı.zip>\n"); exit(2); }
$src = rtrim(realpath($src), '/');
$files = []; $skipped = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = ltrim(substr($f->getPathname(), strlen($src)), '/');
    if (str_starts_with($rel, 'storage/') || $rel === 'config/config.php' || $rel === 'SHA256SUMS') continue;
    if ($e = Updater::pathError($rel)) { $skipped[] = "$rel ($e)"; continue; }
    $files[$rel] = hash_file('sha256', $f->getPathname());
}
ksort($files);
$notes = '';
$cl = (string)@file_get_contents(dirname(__DIR__) . '/CHANGELOG.md');
$core = preg_replace('/-.*$/', '', $ver);
if (preg_match('/^## \[' . preg_quote($core, '/') . '\][^\n]*\n(.*?)(?=^## \[)/sm', $cl, $m)) $notes = trim($m[0]);
$man = json_decode((string)@file_get_contents("$src/MANIFEST.json"), true) ?: [];
$manifest = ['app' => Updater::APP, 'version' => $ver, 'commit' => $man['commit'] ?? null, 'built_at' => $man['built_at'] ?? gmdate('c'), 'notes' => mb_substr($notes, 0, 4000), 'files' => $files];
$z = new ZipArchive();
if ($z->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { fwrite(STDERR, "Zip oluşturulamadı: $out\n"); exit(1); }
foreach (array_keys($files) as $rel) $z->addFile("$src/$rel", $rel);
$z->addFromString('GUNCELLEME.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
$z->close();
echo "Güncelleme paketi: " . basename($out) . " (" . count($files) . " dosya" . ($skipped ? ", atlanan " . count($skipped) . ": " . implode(', ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? ' …' : '') : '') . ")\n";
