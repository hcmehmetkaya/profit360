<?php
declare(strict_types=1);

namespace Profit360\Core;

use RuntimeException;
use ZipArchive;

/**
 * Bağımlılıksız Excel (XLSX) ve CSV okuma/yazma.
 *  - CSV yazma: UTF-8 BOM + ';' ayırıcı (Türkçe Excel varsayılanı) — sayılar "1234,56" biçiminde.
 *  - XLSX yazma: tek sayfa, kalın başlık, sayı hücreleri gerçek sayı (Excel'de toplanabilir).
 *  - Okuma: XLSX (ilk sayfa) ya da CSV (ayırıcı ve Windows-1254 kodlaması otomatik algılanır).
 * Güvenlik: XML dış varlıkları kapalı (XXE yok), formül hücreleri metin olarak okunur, CSV enjeksiyonuna karşı =,+,-,@ ile başlayan metinlere ' eklenir.
 */
final class Spreadsheet
{
    public const MAX_ROWS = 200000;

    /** @param array<int,array{key:string,label:string,type?:string}> $columns type: text|money|pct|int|date */
    public static function csv(array $columns, iterable $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(fn($c) => $c['label'], $columns), ';');
        foreach ($rows as $r) {
            $line = [];
            foreach ($columns as $c) {
                $v = $r[$c['key']] ?? null;
                $t = $c['type'] ?? 'text';
                if ($v === null) $line[] = '';
                elseif (in_array($t, ['money', 'pct'], true)) $line[] = str_replace('.', ',', (string)$v);
                else $line[] = self::safeText((string)$v);
            }
            fputcsv($out, $line, ';');
        }
        rewind($out); $s = stream_get_contents($out); fclose($out);
        return (string)$s;
    }

    public static function xlsx(array $columns, iterable $rows, string $sheetName = 'Rapor'): string
    {
        $xml = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string { $s = ''; $i++; while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); } return $s; };
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>';
        foreach ($columns as $i => $c) $sheet .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (($c['type'] ?? 'text') === 'text' ? 28 : 16) . '" customWidth="1"/>';
        $sheet .= '</cols><sheetData><row r="1">';
        foreach ($columns as $i => $c) $sheet .= '<c r="' . $col($i) . '1" t="inlineStr" s="1"><is><t>' . $xml($c['label']) . '</t></is></c>';
        $sheet .= '</row>';
        $r = 1;
        foreach ($rows as $row) {
            $r++; if ($r > self::MAX_ROWS) break;
            $sheet .= '<row r="' . $r . '">';
            foreach ($columns as $i => $c) {
                $v = $row[$c['key']] ?? null; $ref = $col($i) . $r; $t = $c['type'] ?? 'text';
                if ($v === null || $v === '') continue;
                if (in_array($t, ['money', 'pct', 'int'], true) && is_numeric($v)) $sheet .= '<c r="' . $ref . '" s="' . ($t === 'int' ? 0 : 2) . '"><v>' . $v . '</v></c>';
                else $sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $xml((string)$v) . '</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $xml(mb_substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf/><xf fontId="1" applyFont="1"/><xf numFmtId="164" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $z->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $z->close();
        $data = (string)file_get_contents($tmp); @unlink($tmp);
        return $data;
    }

    /**
     * Dosyayı satır dizisine çevirir (ilk satır başlık dahil). $ext: xlsx | csv | txt
     * @return array<int, array<int, string>>
     */
    public static function read(string $path, string $ext, int $maxRows = self::MAX_ROWS): array
    {
        $ext = strtolower($ext);
        if ($ext === 'xlsx') return self::readXlsx($path, $maxRows);
        if (in_array($ext, ['csv', 'txt'], true)) return self::readCsv($path, $maxRows);
        throw new RuntimeException('Desteklenmeyen dosya türü. Excel (.xlsx) ya da CSV yükleyin.');
    }

    private static function readCsv(string $path, int $maxRows): array
    {
        $raw = (string)file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'Windows-1254');
        $first = strtok($raw, "\n") ?: '';
        $delim = ';'; $best = 0;
        foreach ([';', ',', "\t", '|'] as $d) { $n = substr_count($first, $d); if ($n > $best) { $best = $n; $delim = $d; } }
        $fh = fopen('php://temp', 'w+'); fwrite($fh, $raw); rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if ($r === [null]) continue;
            $rows[] = array_map(fn($v) => trim((string)$v), $r);
            if (count($rows) > $maxRows) throw new RuntimeException("Dosya en fazla $maxRows satır olabilir.");
        }
        fclose($fh);
        return $rows;
    }

    private static function readXlsx(string $path, int $maxRows): array
    {
        $z = new ZipArchive();
        if ($z->open($path) !== true) throw new RuntimeException('Excel dosyası açılamadı.');
        $load = function (string $name) use ($z): ?\SimpleXMLElement {
            $s = $z->getFromName($name);
            if ($s === false) return null;
            if (strlen($s) > 200 * 1024 * 1024) throw new RuntimeException('Excel dosyası çok büyük.');
            if (preg_match('/<!DOCTYPE|<!ENTITY/i', $s)) throw new RuntimeException('Güvenli olmayan Excel içeriği.');
            $x = simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
            return $x === false ? null : $x;
        };
        $shared = [];
        if ($ss = $load('xl/sharedStrings.xml')) foreach ($ss->si as $si) {
            if (isset($si->t)) $shared[] = (string)$si->t; else { $t = ''; foreach ($si->r as $run) $t .= (string)$run->t; $shared[] = $t; }
        }
        // ilk sayfanın yolu
        $sheetPath = 'xl/worksheets/sheet1.xml';
        $wb = $load('xl/workbook.xml'); $rels = $load('xl/_rels/workbook.xml.rels');
        if ($wb && $rels && isset($wb->sheets->sheet[0])) {
            $rid = (string)$wb->sheets->sheet[0]->attributes('r', true)->id;
            foreach ($rels->Relationship as $rel) if ((string)$rel['Id'] === $rid) { $t = ltrim((string)$rel['Target'], '/'); $sheetPath = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t; }
        }
        $sh = $load($sheetPath) ?? throw new RuntimeException('Excel sayfası okunamadı.');
        $rows = [];
        foreach ($sh->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string)$c['r']; $letters = preg_replace('/\d/', '', $ref); $idx = 0;
                foreach (str_split($letters) as $ch) $idx = $idx * 26 + (ord($ch) - 64);
                $idx--;
                $t = (string)$c['t'];
                $v = match ($t) {
                    's' => $shared[(int)$c->v] ?? '',
                    'inlineStr' => (string)($c->is->t ?? ''),
                    'b' => ((string)$c->v) === '1' ? '1' : '0',
                    default => (string)$c->v,
                };
                $cells[$idx >= 0 ? $idx : count($cells)] = trim($v);
            }
            if (!$cells) continue;
            $max = max(array_keys($cells));
            $line = []; for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? '';
            $rows[] = $line;
            if (count($rows) > $maxRows) throw new RuntimeException("Dosya en fazla $maxRows satır olabilir.");
        }
        $z->close();
        return $rows;
    }

    /** Excel seri tarihi ya da "31.12.2026" / "2026-12-31" → Y-m-d */
    public static function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        if (is_numeric($v) && (float)$v > 20000 && (float)$v < 80000) return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400));
        if (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})/', $v, $m)) return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
        return null;
    }

    private static function safeText(string $v): string { return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($v) ? "'" . $v : $v; }
}
