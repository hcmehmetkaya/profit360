<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

use Profit360\Core\Audit;
use Profit360\Core\Auth\Permissions;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Response;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Spreadsheet;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;
use ZipArchive;

/**
 * Excel/CSV aktarım çerçevesi: yükleme (yalnız xlsx/csv, ≤ 20 MB, içerik koklama, rastgele dosya adı, sha256) →
 * önizleme (ilk 20 satır + eş anlamlılarla önerilen eşleme) → commit (kuyruk işi; kayıtlı ImportHandler çalışır) →
 * satır hataları imports.errors'ta. Her türün işleyicisi sahibi modülde ImportRegistry'ye kaydolur; çerçeve hepsiyle çalışır.
 */
final class ImportService
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const PREVIEW_ROWS = 20;
    public const KINDS = ['costs', 'products', 'orders', 'transactions', 'expenses', 'ad_spends'];

    /** İşleyici + izin/özellik denetimi (rota düzeyindeki imports.manage/imports'a ek olarak işleyicinin kendi kuralları). */
    public static function handler(string $kind, ?string $role): ImportHandler
    {
        $h = ImportRegistry::get($kind) ?? throw HttpError::notFound('Aktarım türü');
        if (!Permissions::has($role, $h->permission())) throw HttpError::forbidden();
        $c = Tenant::require();
        if ($h->feature() && !Entitlements::hasFeature($c, $h->feature()))
            throw HttpError::planLimit('Bu veri türünün aktarımı mevcut paketinizde bulunmuyor.', ['feature' => $h->feature()]);
        return $h;
    }

    public static function dir(): string
    {
        $d = rtrim((string)Config::get('storage'), '/') . '/uploads/' . (int)Tenant::id();
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) throw new \RuntimeException('Yükleme dizini oluşturulamadı.');
        return $d;
    }

    /** @param array{name?:string,tmp_name?:string,size?:int,error?:int}|null $file */
    public static function upload(?array $file, string $kind, mixed $storeId, int $userId, ?string $role): array
    {
        $h = self::handler($kind, $role);
        if (!$file || !isset($file['tmp_name'])) throw HttpError::validation(['file' => 'Bir dosya seçin.']);
        $err = (int)($file['error'] ?? UPLOAD_ERR_OK);
        if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw HttpError::validation(['file' => 'Dosya en fazla 20 MB olabilir.']);
        if ($err !== UPLOAD_ERR_OK) throw HttpError::validation(['file' => 'Dosya yüklenemedi. Lütfen tekrar deneyin.']);
        $tmp = (string)$file['tmp_name'];
        $isUpload = is_uploaded_file($tmp);
        if (!$isUpload && PHP_SAPI !== 'cli') throw HttpError::validation(['file' => 'Geçersiz dosya yüklemesi.']);
        $size = (int)@filesize($tmp);
        if ($size <= 0) throw HttpError::validation(['file' => 'Dosya boş.']);
        if ($size > self::MAX_BYTES) throw HttpError::validation(['file' => 'Dosya en fazla 20 MB olabilir.']);
        $orig = basename(str_replace('\\', '/', (string)($file['name'] ?? 'dosya')));
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv'], true)) throw HttpError::validation(['file' => 'Yalnız Excel (.xlsx) ya da CSV (.csv) dosyası yükleyebilirsiniz.']);
        self::sniff($tmp, $ext);

        $sid = null;
        if ($storeId !== null && $storeId !== '') {
            $sid = (int)$storeId;
            if (!Database::tenant()->val("SELECT 1 FROM stores WHERE id=? AND deleted_at IS NULL", [$sid])) throw HttpError::validation(['store_id' => 'Mağaza bulunamadı.']);
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = self::dir() . '/' . $stored;
        $ok = $isUpload ? move_uploaded_file($tmp, $dest) : copy($tmp, $dest);
        if (!$ok) throw new \RuntimeException('Dosya kaydedilemedi.');
        @chmod($dest, 0640);
        $hash = (string)hash_file('sha256', $dest);
        $db = Database::tenant();
        $dup = $db->val("SELECT id FROM imports WHERE kind=? AND file_hash=? AND status='done' ORDER BY id DESC LIMIT 1", [$kind, $hash]);
        $id = $db->insert('imports', ['kind' => $kind, 'store_id' => $sid, 'filename' => mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $orig) ?: 'dosya.' . $ext, 0, 255),
            'stored_name' => $stored, 'file_ext' => $ext, 'file_size' => $size, 'file_hash' => $hash, 'status' => 'uploaded', 'created_by' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('import.uploaded', "import:$id", ['kind' => $kind, 'size' => $size]);
        try { $rows = Spreadsheet::read($dest, $ext); }
        catch (\RuntimeException $e) {
            $db->q("UPDATE imports SET status='failed', error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 500), $id]);
            throw HttpError::validation(['file' => $e->getMessage()], 'Dosya okunamadı.');
        }
        $rows = array_values(array_filter($rows, fn($r) => implode('', $r) !== ''));
        if (count($rows) < 2) { $db->q("UPDATE imports SET status='failed', error=? WHERE id=?", ['Dosyada başlık satırı ve en az bir veri satırı olmalı.', $id]); throw HttpError::validation(['file' => 'Dosyada başlık satırı ve en az bir veri satırı olmalı.']); }
        $header = $rows[0];
        $columns = []; foreach ($header as $i => $c) $columns[] = trim((string)$c) !== '' ? mb_substr((string)$c, 0, 120) : 'Sütun ' . ($i + 1);
        $width = count($columns);
        $preview = array_map(fn($r) => array_slice(array_pad(array_map('strval', $r), $width, ''), 0, max($width, count($r))), array_slice($rows, 1, self::PREVIEW_ROWS));
        $db->q("UPDATE imports SET status='previewed', stats=? WHERE id=?", [json_encode(['total_rows' => count($rows) - 1]), $id]);
        return ['id' => $id, 'kind' => $kind, 'store_id' => $sid, 'columns' => $columns, 'preview' => $preview, 'suggested_mapping' => self::suggestMapping($h, $columns),
            'total_rows' => count($rows) - 1, 'fields' => self::fieldList($h), 'duplicate_of' => $dup ? (int)$dup : null];
    }

    /** İçerik koklama: uzantı ile içerik uyuşmalı; makrolu/bozuk/zip bombası dosyalar reddedilir. */
    private static function sniff(string $path, string $ext): void
    {
        $head = (string)file_get_contents($path, false, null, 0, 65536);
        $bad = fn() => HttpError::validation(['file' => 'Dosya içeriği uzantısıyla uyuşmuyor ya da desteklenmiyor. Excel (.xlsx) ya da CSV yükleyin.']);
        if ($ext === 'xlsx') {
            if (!str_starts_with($head, "PK\x03\x04")) throw $bad();
            $z = new ZipArchive();
            if ($z->open($path) !== true) throw $bad();
            try {
                if ($z->locateName('[Content_Types].xml') === false || $z->locateName('xl/workbook.xml') === false) throw $bad();
                if ($z->locateName('xl/vbaProject.bin') !== false) throw HttpError::validation(['file' => 'Makro içeren Excel dosyaları kabul edilmez. Dosyayı .xlsx olarak kaydedin.']);
                $total = 0;
                for ($i = 0; $i < $z->numFiles; $i++) { $st = $z->statIndex($i); $total += (int)($st['size'] ?? 0); }
                if ($total > 300 * 1024 * 1024 || $z->numFiles > 2000) throw HttpError::validation(['file' => 'Excel dosyası çok büyük.']);
            } finally { $z->close(); }
            return;
        }
        // CSV: metin olmalı (ikili / zip / çalıştırılabilir değil)
        if (str_starts_with($head, "PK\x03\x04") || str_contains($head, "\0") || str_starts_with($head, "MZ") || str_starts_with($head, "%PDF") || stripos(ltrim($head), '<html') === 0) throw $bad();
        if (function_exists('finfo_open')) {
            $mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!str_starts_with($mime, 'text/') && !in_array($mime, ['application/csv', 'application/vnd.ms-excel', 'application/octet-stream', 'inode/x-empty'], true)) throw $bad();
        }
    }

    public static function fieldList(ImportHandler $h): array
    {
        $o = [];
        foreach ($h->fields() as $k => $f) $o[] = ['key' => $k, 'label' => $f['label'] ?? $k, 'required' => (bool)($f['required'] ?? false), 'type' => $f['type'] ?? 'text'];
        return $o;
    }

    /** Başlık → alan: önce tam eşleşme (anahtar, etiket, eş anlamlılar; büyük/küçük harf ve Türkçe karakter duyarsız), sonra içerme. */
    public static function suggestMapping(ImportHandler $h, array $columns): array
    {
        $norm = array_map(fn($c) => ImportValue::norm((string)$c), $columns);
        $fields = $h->fields();
        uasort($fields, fn($a, $b) => (int)!empty($b['required']) <=> (int)!empty($a['required']));
        $cands = [];
        foreach ($fields as $k => $f) $cands[$k] = array_values(array_unique(array_filter(array_map(fn($s) => ImportValue::norm((string)$s), [$k, $f['label'] ?? '', ...($f['synonyms'] ?? [])]))));
        $map = []; $used = [];
        foreach ($fields as $k => $f) foreach ($norm as $i => $n) {
            if ($n === '' || isset($used[$i])) continue;
            if (in_array($n, $cands[$k], true)) { $map[$k] = $i; $used[$i] = true; break; }
        }
        foreach ($fields as $k => $f) {
            if (isset($map[$k])) continue;
            foreach ($norm as $i => $n) {
                if (strlen($n) < 3 || isset($used[$i])) continue;
                foreach ($cands[$k] as $c) if (strlen($c) >= 4 && (str_contains($n, $c) || (strlen($n) >= 4 && str_contains($c, $n)))) { $map[$k] = $i; $used[$i] = true; break 2; }
            }
        }
        return $map;
    }

    public static function find(int $id): array
    {
        return Database::tenant()->one("SELECT * FROM imports WHERE id=?", [$id]) ?? throw HttpError::notFound('Aktarım');
    }

    public static function commit(int $id, mixed $mapping, mixed $options, int $userId, ?string $role): int
    {
        $db = Database::tenant(); $imp = self::find($id);
        $h = self::handler($imp['kind'], $role);
        if (!in_array($imp['status'], ['uploaded', 'previewed', 'failed'], true)) throw new HttpError(409, 'already_processed', 'Bu aktarım zaten işlendi ya da işleniyor.');
        if (!$imp['stored_name'] || !is_file(self::dir() . '/' . $imp['stored_name'])) throw HttpError::validation(['file' => 'Aktarım dosyası bulunamadı. Lütfen dosyayı yeniden yükleyin.']);
        $fields = $h->fields();
        $all = Spreadsheet::read(self::dir() . '/' . $imp['stored_name'], (string)$imp['file_ext']);
        $cols = 0; foreach ($all as $r) if (implode('', $r) !== '') { $cols = count($r); break; }
        unset($all);
        if (!is_array($mapping)) throw HttpError::validation(['mapping' => 'Sütun eşlemesi gerekli.']);
        $clean = []; $err = [];
        foreach ($mapping as $k => $v) {
            if (!isset($fields[$k])) continue;
            if ($v === null || $v === '') continue;
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) { $err["mapping.$k"] = 'Geçersiz sütun.'; continue; }
            $v = (int)$v;
            if ($v < 0 || $v >= $cols) { $err["mapping.$k"] = 'Sütun dosyada yok.'; continue; }
            $clean[$k] = $v;
        }
        foreach ($fields as $k => $f) if (!empty($f['required']) && !isset($clean[$k])) $err["mapping.$k"] = ($f['label'] ?? $k) . ' için bir sütun seçin.';
        if ($err) throw HttpError::validation($err, 'Sütun eşlemesini tamamlayın.');
        $opts = [];
        foreach (is_array($options) ? $options : [] as $k => $v) if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) && (is_scalar($v) || $v === null) && count($opts) < 30) $opts[$k] = is_string($v) ? mb_substr($v, 0, 500) : $v;
        if (isset($opts['store_id']) && $opts['store_id'] !== null && $opts['store_id'] !== '') {
            if (!$db->val("SELECT 1 FROM stores WHERE id=? AND deleted_at IS NULL", [(int)$opts['store_id']])) throw HttpError::validation(['options.store_id' => 'Mağaza bulunamadı.']);
            $opts['store_id'] = (int)$opts['store_id'];
        } elseif ($imp['store_id']) $opts['store_id'] = (int)$imp['store_id'];
        $n = $db->q("UPDATE imports SET mapping=?, options=?, status='processing', error=NULL WHERE id=? AND status IN ('uploaded','previewed','failed')", [json_encode($clean), json_encode($opts, JSON_UNESCAPED_UNICODE), $id])->rowCount();
        if (!$n) throw new HttpError(409, 'already_processed', 'Bu aktarım zaten işleniyor.');
        $job = (int)Queue::push('import.process', ['import_id' => $id, 'user_id' => $userId, 'role' => (string)$role], null, 'import:' . Tenant::id() . ':' . $id, 0, 1);
        $db->q("UPDATE imports SET job_id=? WHERE id=?", [$job ?: null, $id]);
        Audit::log('import.committed', "import:$id", ['kind' => $imp['kind'], 'fields' => array_keys($clean)]);
        return $job;
    }

    /** Kuyruk işi: dosyayı okur, eşlemeyle alan anahtarlı satırlara çevirir ve işleyiciyi çalıştırır. */
    public static function run(int $id, ?int $userId, string $role): array
    {
        $db = Database::tenant();
        $imp = $db->one("SELECT * FROM imports WHERE id=?", [$id]);
        if (!$imp || $imp['status'] !== 'processing') return ['skipped' => true];
        $h = ImportRegistry::get($imp['kind']);
        $ctx = new ImportContext($userId, $id, 'import', Permissions::forRole($role));
        try {
            if (!$h) throw new \RuntimeException('Aktarım türü bulunamadı.');
            if (!$ctx->can($h->permission())) throw new \RuntimeException('Bu aktarım için yetkiniz yok.');
            $mapping = json_decode((string)$imp['mapping'], true) ?: [];
            $options = (json_decode((string)$imp['options'], true) ?: []) + ['source' => 'import', 'import_id' => $id];
            $options['source'] = 'import';
            $all = Spreadsheet::read(self::dir() . '/' . $imp['stored_name'], (string)$imp['file_ext']);
            $rows = []; $headerIdx = null;
            foreach ($all as $i => $r) {
                if ($headerIdx === null) { if (implode('', $r) !== '') $headerIdx = $i; continue; }
                $row = []; $any = false;
                foreach ($mapping as $field => $col) { $v = trim((string)($r[$col] ?? '')); $row[$field] = $v; if ($v !== '') $any = true; }
                if ($any) $rows[$i + 1] = $row;                     // dosyadaki satır numarası (başlık = 1)
            }
            $h->process($rows, $options, $ctx);
            $db->q("UPDATE imports SET status='done', stats=?, errors=?, finished_at=NOW() WHERE id=?",
                [json_encode($ctx->stats + ['total_rows' => count($rows)]), json_encode($ctx->errors, JSON_UNESCAPED_UNICODE), $id]);
            Audit::log('import.completed', "import:$id", ['kind' => $imp['kind'], 'stats' => $ctx->stats]);
            return $ctx->stats;
        } catch (\Throwable $e) {
            Log::error('import_failed', ['import' => $id, 'err' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            $msg = $e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage() : 'Aktarım sırasında beklenmeyen bir hata oluştu.';
            $db->q("UPDATE imports SET status='failed', error=?, stats=?, errors=?, finished_at=NOW() WHERE id=?",
                [mb_substr($msg, 0, 500), json_encode($ctx->stats), json_encode($ctx->errors, JSON_UNESCAPED_UNICODE), $id]);
            return ['failed' => true];
        }
    }

    public static function present(array $i, bool $full = false): array
    {
        $o = ['id' => (int)$i['id'], 'kind' => $i['kind'], 'status' => $i['status'], 'store_id' => $i['store_id'] ? (int)$i['store_id'] : null, 'filename' => $i['filename'],
            'stats' => json_decode((string)$i['stats'], true) ?: (object)[], 'error' => $i['error'] ?? null, 'created_at' => $i['created_at'], 'finished_at' => $i['finished_at']];
        if ($full) $o += ['errors' => json_decode((string)$i['errors'], true) ?: [], 'mapping' => json_decode((string)$i['mapping'], true) ?: (object)[]];
        return $o;
    }

    public static function template(ImportHandler $h, string $format): Response
    {
        $cols = [];
        foreach ($h->fields() as $k => $f) $cols[] = ['key' => $k, 'label' => ($f['label'] ?? $k) . (!empty($f['required']) ? ' *' : ''), 'type' => 'text'];
        $rows = $h->sampleRows();
        $name = $h->kind() . '-sablon';
        if ($format === 'csv') return Response::download(Spreadsheet::csv($cols, $rows), "$name.csv", 'text/csv; charset=utf-8');
        return Response::download(Spreadsheet::xlsx($cols, $rows, mb_substr($h->label(), 0, 31)), "$name.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
}
