import { useState, type ReactNode } from 'react';
import { BarChart3, Download, FileSpreadsheet, FileText, Info, Table2 } from 'lucide-react';
import { api, asList, ApiError, type Query } from '@/api/client';
import { qk, useApi } from '@/api/hooks';
import type { ExportStatus, ReportColumn, ReportDef, ReportResult } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { GenericChart } from './charts';
import { Money, PctValue } from './finance';
import { useToast } from './overlay';
import { EmptyState, ErrorState } from './states';
import { Button, Card, Segmented, SkeletonRows } from './ui';
import { t } from '@/i18n';
import { fmt } from '@/lib/format';

export function useReportCatalog() {
  const { can } = useAuth();
  return useApi<unknown>(qk.reports.catalog, can('reports.view') ? '/reports' : null, undefined, { retry: false, staleTime: 10 * 60_000 });
}

export function cell(type: ReportColumn['type'], v: unknown): ReactNode {
  if (type === 'money') return <Money value={v as string | null} />;
  if (type === 'pct') return <PctValue value={v as string | null} />;
  if (type === 'int') return fmt.int(v as number);
  if (type === 'date') return fmt.date(v as string);
  return v === null || v === undefined || v === '' ? <span className="text-faint">—</span> : String(v);
}

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

/** Dışa aktarma: küçük raporlar doğrudan iner; büyükler `export_id` ile asenkron hazırlanır ve durumu yoklanır. */
export function useReportExport() {
  const toast = useToast();
  const [busy, setBusy] = useState<string | null>(null);
  const run = async (key: string, format: 'csv' | 'xlsx' | 'pdf', filters: Query) => {
    setBusy(format);
    try {
      const r = (await api.download('POST', `/reports/${key}/export`, { body: { format, filters }, fallbackName: `${key}.${format === 'pdf' ? 'html' : format}` })) as { export_id?: number } | null;
      if (r && r.export_id) {
        toast.info(t.reports.exportAsync);
        for (let i = 0; i < 120; i++) {
          await sleep(i < 5 ? 1500 : 3000);
          const s = await api.get<ExportStatus>(`/exports/${r.export_id}`);
          if (s.status === 'done' || s.status === 'completed') { await api.download('GET', `/exports/${r.export_id}/download`, { fallbackName: s.file_name ?? `${key}.${format}` }); toast.success(t.reports.exportReady); return; }
          if (s.status === 'failed') throw new ApiError(500, 'export_failed', s.error || t.reports.exportFailed);
        }
      }
    } catch (e) { toast.error((e as Error).message || t.reports.exportFailed); }
    finally { setBusy(null); }
  };
  return { run, busy };
}

export function ExportButtons({ reportKey, filters }: { reportKey: string; filters: Query }) {
  const { can } = useAuth();
  const ex = useReportExport();
  if (!can('reports.export')) return null;
  return (
    <div className="flex gap-1.5">
      <Button size="sm" variant="secondary" icon={<Download className="h-3.5 w-3.5" />} loading={ex.busy === 'csv'} disabled={!!ex.busy} onClick={() => ex.run(reportKey, 'csv', filters)}>{t.reports.exportCsv}</Button>
      <Button size="sm" variant="secondary" icon={<FileSpreadsheet className="h-3.5 w-3.5" />} loading={ex.busy === 'xlsx'} disabled={!!ex.busy} onClick={() => ex.run(reportKey, 'xlsx', filters)}>{t.reports.exportXlsx}</Button>
      <Button size="sm" variant="secondary" icon={<FileText className="h-3.5 w-3.5" />} loading={ex.busy === 'pdf'} disabled={!!ex.busy} onClick={() => ex.run(reportKey, 'pdf', filters)}>{t.reports.exportPdf}</Button>
    </div>
  );
}

/** Rapor gövdesi: notlar + grafik + tablo (toplam satırıyla). */
export function ReportView({ reportKey, def, filters, header }: { reportKey: string; def?: ReportDef; filters: Query; header?: ReactNode }) {
  const q = useApi<ReportResult>(qk.reports.one(reportKey, filters), `/reports/${reportKey}`, filters, { retry: false, placeholderData: (p) => p });
  const [view, setView] = useState<'both' | 'table'>('both');
  if (q.isLoading) return <Card><SkeletonRows rows={8} /></Card>;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const r = q.data!;
  const cols = asList<ReportColumn>(r.columns).length ? r.columns : def?.columns ?? [];
  const rows = asList<Record<string, unknown>>(r.rows);
  const chart = def?.chart;
  const chartData = asList<Record<string, unknown>>(r.chart_data).length ? (r.chart_data as Record<string, unknown>[]) : rows;
  const yKeys = chart ? (Array.isArray(chart.y) ? chart.y : [chart.y]) : cols.filter((c) => c.type === 'money').slice(0, 2).map((c) => c.key);
  const xKey = chart?.x ?? cols[0]?.key;
  const labels = Object.fromEntries(cols.map((c) => [c.key, c.label]));
  const xIsDate = cols.find((c) => c.key === xKey)?.type === 'date' || /date|day|month|week/.test(xKey ?? '');
  return (
    <div className="space-y-4">
      {header}
      {asList<string>(r.notes).length > 0 && (
        <div className="flex gap-2 rounded-xl border border-info/25 bg-info-soft/60 px-4 py-3 text-sm text-info" role="note">
          <Info className="mt-0.5 h-4 w-4 shrink-0" />
          <ul className="space-y-0.5 text-ink/80">{r.notes.map((n, i) => <li key={i}>{n}</li>)}</ul>
        </div>
      )}
      {!rows.length ? <Card><EmptyState compact title={t.reports.noRows} /></Card> : (
        <>
          {view === 'both' && xKey && yKeys.length > 0 && chartData.length > 1 && (
            <Card className="p-4 sm:p-5">
              <div className="mb-2 flex justify-end"><Segmented label={t.reports.chart} value={view} onChange={setView} options={[{ value: 'both', label: <span className="flex items-center gap-1"><BarChart3 className="h-3.5 w-3.5" />{t.reports.chart}</span> }, { value: 'table', label: <span className="flex items-center gap-1"><Table2 className="h-3.5 w-3.5" />{t.reports.table}</span> }]} /></div>
              <GenericChart type={chart?.type ?? (xIsDate ? 'area' : 'bar')} data={chartData.slice(0, 60)} x={xKey} y={yKeys} labels={labels} xIsDate={xIsDate} />
            </Card>
          )}
          {view === 'table' && <div className="flex justify-end"><Button size="sm" variant="ghost" icon={<BarChart3 className="h-3.5 w-3.5" />} onClick={() => setView('both')}>{t.reports.chart}</Button></div>}
          <Card className="overflow-hidden">
            <div className="max-h-[640px] overflow-auto">
              <table className="w-full border-separate border-spacing-0 text-sm">
                <thead className="sticky top-0 z-10 bg-subtle"><tr>{cols.map((c) => <th key={c.key} scope="col" className={`th border-b border-line ${c.type === 'text' || c.type === 'date' ? '' : 'text-right'}`}>{c.label}</th>)}</tr></thead>
                <tbody>{rows.map((row, i) => <tr key={i} className="hover:bg-subtle">{cols.map((c) => <td key={c.key} className={`td border-b border-line ${c.type === 'text' || c.type === 'date' ? '' : 'text-right tabular'}`}>{cell(c.type, row[c.key])}</td>)}</tr>)}</tbody>
                {r.totals && <tfoot className="sticky bottom-0 bg-subtle"><tr>{cols.map((c, i) => <td key={c.key} className={`td font-semibold ${c.type === 'text' || c.type === 'date' ? '' : 'text-right tabular'}`}>{i === 0 && r.totals![c.key] === undefined ? t.common.total : r.totals![c.key] !== undefined ? cell(c.type, r.totals![c.key]) : ''}</td>)}</tr></tfoot>}
              </table>
            </div>
          </Card>
        </>
      )}
    </div>
  );
}
