<?php
declare(strict_types=1);

namespace Profit360\Modules\Reports;

use Profit360\Core\Audit;
use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Http\HttpError;
use Profit360\Core\Http\Response;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Money;
use Profit360\Core\Spreadsheet;
use Profit360\Core\Tenant;

/**
 * Rapor dışa aktarma: csv / xlsx (Core\Spreadsheet), pdf = yazdırılabilir HTML.
 * ASYNC_THRESHOLD satırdan büyük raporlar kuyruğa alınır: storage/exports/<company_id>/ altına yazılır, `exports` tablosunda izlenir, 24 saat sonra süresi dolar.
 */
final class ExportService
{
    public const ASYNC_THRESHOLD = 5000;
    public const FORMATS = ['csv', 'xlsx', 'pdf'];
    public const TTL_HOURS = 24;

    public static function validateFormat(mixed $format): string
    {
        $f = strtolower((string)$format);
        if (!in_array($f, self::FORMATS, true)) throw HttpError::validation(['format' => 'Biçim csv, xlsx ya da pdf olmalı.']);
        return $f;
    }

    /** Küçük rapor → doğrudan dosya; büyük rapor → ['export_id' => .., 'status' => 'queued']. */
    public static function export(string $key, string $format, array $input, ?int $userId): Response|array
    {
        $def = ReportEngine::definition($key);
        ReportEngine::assertAllowed($def);
        $f = Filters::fromInput($input);
        $opt = ReportEngine::options($def, $input);
        $res = ReportEngine::run($key, $f, $opt + ['limit' => self::ASYNC_THRESHOLD]);
        if (!$res['truncated']) {
            [$body, $name, $mime] = self::render($res, $format);
            Audit::log('report.exported', "report:$key", ['format' => $format, 'rows' => count($res['rows'])]);
            if ($format === 'pdf') return new Response(200, $body, ['Content-Type' => $mime, 'Content-Disposition' => 'inline; filename="' . $name . '"', 'X-Content-Type-Options' => 'nosniff']);
            return Response::download($body, $name, $mime);
        }
        $now = date('Y-m-d H:i:s');
        $id = Database::tenant()->insert('exports', ['report' => $key, 'format' => $format, 'params' => ['filters' => $f->toArray(), 'options' => $opt], 'status' => 'queued',
            'created_by' => $userId, 'created_at' => $now, 'expires_at' => date('Y-m-d H:i:s', strtotime('+' . self::TTL_HOURS . ' hours'))]);
        Queue::push('reports.export', ['export_id' => $id], null, 'export:' . Tenant::id() . ':' . $id);
        Audit::log('report.export_queued', "report:$key", ['format' => $format, 'export_id' => $id]);
        return ['export_id' => $id, 'status' => 'queued', 'message' => 'Rapor ' . self::ASYNC_THRESHOLD . ' satırdan büyük; dosya hazırlanınca indirilebilir olacak.'];
    }

    /** Kuyruk işi: firma bağlamında çalışır. */
    public static function process(int $id): array
    {
        $db = Database::tenant();
        $e = $db->one("SELECT * FROM exports WHERE id=?", [$id]);
        if (!$e || !in_array($e['status'], ['queued', 'running'], true)) return ['skipped' => true];
        $db->q("UPDATE exports SET status='running' WHERE id=?", [$id]);
        try {
            $params = json_decode((string)$e['params'], true) ?: [];
            $f = Filters::fromInput((array)($params['filters'] ?? []));
            $res = ReportEngine::run((string)$e['report'], $f, (array)($params['options'] ?? []) + ['limit' => Spreadsheet::MAX_ROWS]);
            [$body, $name] = self::render($res, (string)$e['format']);
            $cid = (int)Tenant::id();
            $dir = self::dir($cid);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('Dışa aktarma klasörü oluşturulamadı.');
            $file = $id . '_' . bin2hex(random_bytes(8)) . '_' . $name;
            file_put_contents($dir . '/' . $file, $body);
            $db->q("UPDATE exports SET status='done', file_path=?, rows_count=?, finished_at=NOW(), expires_at=DATE_ADD(NOW(), INTERVAL " . self::TTL_HOURS . " HOUR) WHERE id=?",
                ["exports/$cid/$file", count($res['rows']), $id]);
            return ['rows' => count($res['rows'])];
        } catch (\Throwable $ex) {
            Log::error('export_failed', ['export' => $id, 'err' => $ex->getMessage()]);
            $db->q("UPDATE exports SET status='failed', error=?, finished_at=NOW() WHERE id=?", ['Dışa aktarma tamamlanamadı. Lütfen tekrar deneyin.', $id]);
            return ['failed' => true];
        }
    }

    public static function status(int $id): array
    {
        $e = Database::tenant()->one("SELECT id, report, format, status, rows_count, error, created_at, finished_at, expires_at FROM exports WHERE id=?", [$id])
            ?? throw HttpError::notFound('Dışa aktarma');
        $expired = $e['expires_at'] !== null && $e['expires_at'] < date('Y-m-d H:i:s');
        $e['id'] = (int)$e['id'];
        $e['rows_count'] = $e['rows_count'] === null ? null : (int)$e['rows_count'];
        $e['expired'] = $expired;
        $e['download_url'] = $e['status'] === 'done' && !$expired ? '/api/v1/exports/' . $e['id'] . '/download' : null;
        return $e;
    }

    public static function download(int $id): Response
    {
        $e = Database::tenant()->one("SELECT * FROM exports WHERE id=?", [$id]) ?? throw HttpError::notFound('Dışa aktarma');
        if ($e['status'] !== 'done') throw new HttpError(409, 'export_not_ready', 'Dosya henüz hazır değil.');
        if ($e['expires_at'] !== null && $e['expires_at'] < date('Y-m-d H:i:s')) throw new HttpError(410, 'export_expired', 'Dosyanın süresi doldu (24 saat). Raporu yeniden dışa aktarın.');
        // savunma: dosya yalnız etkin firmanın klasöründen okunur
        $base = realpath(self::dir((int)Tenant::id()));
        $path = realpath(Config::get('storage') . '/' . $e['file_path']);
        if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) throw HttpError::notFound('Dışa aktarma');
        $name = preg_replace('/^\d+_[0-9a-f]{16}_/', '', basename($path));
        $mime = self::mime((string)$e['format']);
        Audit::log('report.export_downloaded', 'export:' . $id);
        if ($e['format'] === 'pdf') return new Response(200, (string)file_get_contents($path), ['Content-Type' => $mime, 'Content-Disposition' => 'inline; filename="' . $name . '"', 'X-Content-Type-Options' => 'nosniff']);
        return Response::download((string)file_get_contents($path), $name, $mime);
    }

    /** Süresi dolmuş dosyaları siler (zamanlanmış iş). */
    public static function cleanup(): array
    {
        $db = Database::tenant(); $n = 0;
        foreach ($db->all("SELECT id, file_path FROM exports WHERE expires_at < NOW() AND file_path IS NOT NULL") as $e) {
            $p = Config::get('storage') . '/' . $e['file_path'];
            if (is_file($p)) @unlink($p);
            $db->q("UPDATE exports SET file_path=NULL WHERE id=?", [$e['id']]);
            $n++;
        }
        return ['removed' => $n];
    }

    public static function dir(int $companyId): string { return Config::get('storage') . '/exports/' . $companyId; }

    private static function mime(string $format): string
    {
        return match ($format) {
            'csv' => 'text/csv; charset=utf-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'text/html; charset=utf-8',
        };
    }

    /** @return array{0:string,1:string,2:string} [içerik, dosya adı, mime] */
    public static function render(array $res, string $format): array
    {
        $def = $res['def']; $f = $res['filters'];
        $cols = array_map(fn($c) => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type']], $def['columns']);
        $rows = array_map(fn($r) => ReportEngine::formatRow($def, $r), $res['rows']);
        $totals = ReportEngine::formatTotals($def, $res['totals']);
        $hasTotals = (bool)array_filter($totals, fn($v) => $v !== null);
        $base = $def['key'] . '_' . $f->from . '_' . $f->to;
        if ($format === 'pdf') return [self::html($res, $cols, $rows, $totals, $hasTotals), $base . '.html', self::mime('pdf')];
        if ($hasTotals) { $totals[$cols[0]['key']] = 'TOPLAM'; $rows[] = $totals; }
        if ($format === 'csv') return [Spreadsheet::csv($cols, $rows), $base . '.csv', self::mime('csv')];
        return [Spreadsheet::xlsx($cols, $rows, $def['name']), $base . '.xlsx', self::mime('xlsx')];
    }

    private static function html(array $res, array $cols, array $rows, array $totals, bool $hasTotals): string
    {
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $cell = function (array $c, $v) {
            if ($v === null) return '—';
            return match ($c['type']) {
                'money' => Money::format(Money::parse((string)$v)),
                'pct' => '%' . str_replace('.', ',', (string)$v),
                'int' => number_format((int)$v, 0, ',', '.'),
                default => (string)$v,
            };
        };
        $def = $res['def']; $f = $res['filters'];
        $company = Tenant::current()['name'] ?? '';
        $period = date('d.m.Y', strtotime($f->from)) . ' – ' . date('d.m.Y', strtotime($f->to));
        $o = '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>' . $h($def['name'] . ' · ' . $company) . '</title><style>
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#111;margin:24px;font-size:12px}
h1{font-size:18px;margin:0 0 4px}.meta{color:#444;margin-bottom:12px}.meta div{margin:2px 0}
.dq{border:1px solid #d97706;background:#fffbeb;padding:8px 10px;margin:10px 0;border-radius:4px}
table{border-collapse:collapse;width:100%}th,td{border:1px solid #ccc;padding:4px 6px;text-align:left;vertical-align:top}
th{background:#f3f4f6}td.n{text-align:right;white-space:nowrap}tfoot td{font-weight:700;background:#f9fafb}
.foot{margin-top:12px;color:#666;font-size:10px}
@media print{body{margin:0}.noprint{display:none}thead{display:table-header-group}tr{page-break-inside:avoid}@page{size:A4 landscape;margin:12mm}}
</style></head><body>';
        $o .= '<p class="noprint"><button onclick="window.print()">Yazdır / PDF olarak kaydet</button></p>';
        $o .= '<h1>' . $h($def['name']) . '</h1><div class="meta"><div><strong>Firma:</strong> ' . $h($company) . '</div><div><strong>Dönem:</strong> ' . $h($period) . '</div>';
        if ($res['compare']) $o .= '<div><strong>Karşılaştırma dönemi:</strong> ' . $h(date('d.m.Y', strtotime($res['compare']->from)) . ' – ' . date('d.m.Y', strtotime($res['compare']->to))) . '</div>';
        $o .= '<div><strong>Oluşturulma:</strong> ' . $h(date('d.m.Y H:i')) . '</div></div>';
        $o .= '<div class="dq"><strong>Veri kalitesi:</strong> ' . $h($res['data_quality']['note']) . '</div>';
        foreach (array_diff($res['notes'], $res['data_quality']['notes']) as $n) $o .= '<div class="meta">' . $h($n) . '</div>';
        $o .= '<table><thead><tr>';
        foreach ($cols as $c) $o .= '<th>' . $h($c['label']) . '</th>';
        $o .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $o .= '<tr>';
            foreach ($cols as $c) $o .= '<td' . (in_array($c['type'], ['money', 'pct', 'int'], true) ? ' class="n"' : '') . '>' . $h($cell($c, $r[$c['key']] ?? null)) . '</td>';
            $o .= '</tr>';
        }
        if (!$rows) $o .= '<tr><td colspan="' . count($cols) . '">Seçilen dönemde kayıt yok.</td></tr>';
        $o .= '</tbody>';
        if ($hasTotals) {
            $o .= '<tfoot><tr>';
            foreach ($cols as $i => $c) $o .= '<td' . (in_array($c['type'], ['money', 'pct', 'int'], true) ? ' class="n"' : '') . '>' . ($i === 0 ? 'TOPLAM' : $h($totals[$c['key']] === null ? '' : $cell($c, $totals[$c['key']]))) . '</td>';
            $o .= '</tr></tfoot>';
        }
        $o .= '</table><div class="foot">KOBIFIX PROFIT360 · Tutarlar TL; kâr ve maliyetler KDV hariçtir. Tahmini değerler pazaryeri hareketleri geldikçe kesinleşir.</div></body></html>';
        return $o;
    }
}
