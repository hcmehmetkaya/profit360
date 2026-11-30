import { useEffect, useRef, useState } from 'react';
import { CheckCircle2, Download, FileUp, XCircle } from 'lucide-react';
import { api, asList, ApiError } from '@/api/client';
import { qk, useApi, useInvalidate } from '@/api/hooks';
import type { ImportKind, ImportStatus, ImportUpload } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { useToast } from './overlay';
import { ErrorState, FormError, LockedFeature } from './states';
import { Badge, Button, Input, Select, Spinner } from './ui';
import { t } from '@/i18n';
import { cx, fmt, isoDate } from '@/lib/format';

const KINDS: ImportKind[] = ['costs', 'products', 'orders', 'transactions', 'expenses', 'ad_spends'];
/** Sunucu `fields` döndürmezse kullanılacak varsayılan hedef alanlar. */
const DEFAULT_FIELDS: Record<ImportKind, string[]> = {
  costs: ['sku', 'barcode', 'purchase', 'total'],
  products: ['sku', 'barcode', 'name', 'brand', 'category', 'vat_pct'],
  orders: ['order_number', 'date', 'sku', 'barcode', 'qty', 'unit_price'],
  transactions: ['order_number', 'type', 'amount', 'date', 'description'],
  expenses: ['expense_date', 'category_name', 'description', 'amount'],
  ad_spends: ['spend_date', 'channel', 'sku', 'amount'],
};

type Step = 0 | 1 | 2 | 3 | 4;

/** Excel / CSV aktarım sihirbazı: yükle → önizleme → sütun eşleme → aktar → satır hataları. */
export function ImportWizard({ defaultKind = 'costs', lockKind }: { defaultKind?: ImportKind; lockKind?: boolean }) {
  const { can, hasFeature, writable } = useAuth();
  const toast = useToast();
  const inv = useInvalidate();
  const [kind, setKind] = useState<ImportKind>(defaultKind);
  const [step, setStep] = useState<Step>(0);
  const [upload, setUpload] = useState<ImportUpload | null>(null);
  const [mapping, setMapping] = useState<Record<string, string>>({});
  const [validFrom, setValidFrom] = useState(isoDate(new Date()));
  const [err, setErr] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const [drag, setDrag] = useState(false);
  const [importId, setImportId] = useState<number | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const status = useApi<ImportStatus>(qk.imports.one(importId ?? 0), importId ? `/imports/${importId}` : null, undefined, {
    refetchInterval: (q) => (q.state.data && ['done', 'failed', 'completed'].includes(q.state.data.status) ? false : 1500), retry: false,
  });
  useEffect(() => {
    if (status.data && ['done', 'failed', 'completed'].includes(status.data.status)) { setStep(4); void inv(qk.products.all, qk.costs.all, qk.orders.all, qk.dashboard.all, qk.imports.all); }
  }, [status.data, inv]);

  if (!hasFeature('imports')) return <LockedFeature feature="imports" />;
  if (!can('imports.manage')) return <ErrorState error={new ApiError(403, 'forbidden', '')} />;

  const fields = upload?.fields?.map((x) => x.key) ?? DEFAULT_FIELDS[kind];
  const fieldLabel = (k: string) => upload?.fields?.find((x) => x.key === k)?.label ?? t.imports.fieldLabel[k] ?? k;

  const onFile = async (file: File | undefined) => {
    if (!file) return;
    setErr(null); setBusy(true);
    const fd = new FormData(); fd.append('file', file); fd.append('kind', kind);
    try {
      const r = await api.upload<ImportUpload>('/imports', fd);
      setUpload(r);
      const m: Record<string, string> = {};
      Object.entries(r.suggested_mapping ?? {}).forEach(([k, v]) => {
        if (v === null || v === undefined) return;
        const idx = typeof v === 'number' ? v : r.columns.indexOf(String(v));
        if (idx >= 0) m[k] = String(idx);
      });
      setMapping(m); setStep(1);
    } catch (e) { setErr(e as ApiError); }
    finally { setBusy(false); if (fileRef.current) fileRef.current.value = ''; }
  };

  const commit = async () => {
    if (!upload) return;
    setErr(null); setBusy(true);
    try {
      const map = Object.fromEntries(Object.entries(mapping).filter(([, v]) => v !== '').map(([k, v]) => [k, Number(v)]));
      await api.post<{ job_id?: number }>(`/imports/${upload.id}/commit`, { mapping: map, options: kind === 'costs' ? { cost_valid_from: validFrom } : {} });
      setImportId(upload.id); setStep(3);
    } catch (e) { setErr(e as ApiError); toast.error((e as Error).message); }
    finally { setBusy(false); }
  };

  const reset = () => { setStep(0); setUpload(null); setMapping({}); setImportId(null); setErr(null); };

  return (
    <div>
      <ol className="mb-6 flex flex-wrap items-center gap-2 text-xs" aria-label="Adımlar">
        {t.imports.steps.map((s, i) => (
          <li key={s} className="flex items-center gap-2" aria-current={i === step ? 'step' : undefined}>
            <span className={cx('flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-semibold', i < step ? 'bg-accent text-white dark:text-navy-950' : i === step ? 'bg-navy-800 text-white dark:bg-accent dark:text-navy-950' : 'bg-subtle text-faint')}>{i < step ? '✓' : i + 1}</span>
            <span className={cx(i === step ? 'font-semibold text-ink' : 'text-muted')}>{s}</span>
            {i < t.imports.steps.length - 1 && <span className="mx-1 h-px w-6 bg-line" aria-hidden />}
          </li>
        ))}
      </ol>
      {err && <div className="mb-4"><FormError error={err} />{err.isNotImplemented && <p className="mt-2 text-xs text-muted">{t.errors.notImplementedBody}</p>}</div>}

      {step === 0 && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3">
            {!lockKind && <Select wrapClass="w-56" label={t.imports.kind} value={kind} onChange={(e) => setKind(e.target.value as ImportKind)} options={KINDS.map((k) => ({ value: k, label: t.imports.kinds[k] }))} />}
            <Button variant="secondary" icon={<Download className="h-4 w-4" />} onClick={() => api.download('GET', `/imports/templates/${kind}`, { query: { format: 'xlsx' }, fallbackName: `${kind}-sablon.xlsx` }).catch((e: Error) => toast.error(e.message))}>{t.imports.template}</Button>
          </div>
          <label onDragOver={(e) => { e.preventDefault(); setDrag(true); }} onDragLeave={() => setDrag(false)} onDrop={(e) => { e.preventDefault(); setDrag(false); void onFile(e.dataTransfer.files[0]); }}
            className={cx('flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed px-6 py-12 text-center transition-colors', drag ? 'border-accent bg-accent-soft/40' : 'border-line hover:border-accent/50 hover:bg-subtle', !writable && 'pointer-events-none opacity-60')}>
            {busy ? <Spinner className="h-8 w-8" /> : <FileUp className="h-9 w-9 text-accent" aria-hidden />}
            <span className="mt-3 font-medium text-ink">{busy ? t.imports.uploading : t.imports.drop}</span>
            <span className="mt-1 text-xs text-muted">{t.imports.dropHelp}</span>
            <input ref={fileRef} type="file" className="sr-only" accept=".xlsx,.xls,.csv" disabled={!writable || busy} onChange={(e) => void onFile(e.target.files?.[0])} />
          </label>
        </div>
      )}

      {step === 1 && upload && (
        <div>
          <h3 className="mb-2 text-sm font-semibold">{t.imports.previewTitle}</h3>
          <PreviewTable upload={upload} />
          <div className="mt-4 flex justify-between"><Button variant="ghost" onClick={reset}>{t.common.back}</Button><Button onClick={() => setStep(2)}>{t.common.next}</Button></div>
        </div>
      )}

      {step === 2 && upload && (
        <div>
          <h3 className="text-sm font-semibold">{t.imports.mappingTitle}</h3>
          <p className="mb-4 mt-1 text-sm text-muted">{t.imports.mappingHelp}</p>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {fields.map((k) => (
              <Select key={k} label={fieldLabel(k)} value={mapping[k] ?? ''} onChange={(e) => setMapping((m) => ({ ...m, [k]: e.target.value }))} error={err?.fields[`mapping.${k}`] ?? err?.fields[k]}
                placeholder={t.imports.notMapped} options={upload.columns.map((c, i) => ({ value: String(i), label: `${String.fromCharCode(65 + (i % 26))} · ${c}` }))} />
            ))}
          </div>
          {kind === 'costs' && <Input wrapClass="mt-4 max-w-xs" type="date" label={t.imports.costValidFrom} value={validFrom} onChange={(e) => setValidFrom(e.target.value)} />}
          <div className="mt-5 flex justify-between"><Button variant="ghost" onClick={() => setStep(1)}>{t.common.back}</Button><Button loading={busy} onClick={commit}>{t.imports.commit}</Button></div>
        </div>
      )}

      {step === 3 && <div className="flex flex-col items-center py-12 text-center" role="status"><Spinner className="h-8 w-8" /><p className="mt-3 font-medium">{t.imports.running}</p>{status.data?.stats && <Stats s={status.data.stats} />}{status.isError && <ErrorState error={status.error} compact />}</div>}

      {step === 4 && status.data && (
        <div>
          <div className={cx('flex items-center gap-3 rounded-xl p-4', status.data.status === 'failed' ? 'bg-loss-soft text-loss' : 'bg-gain-soft text-gain')}>
            {status.data.status === 'failed' ? <XCircle className="h-5 w-5" /> : <CheckCircle2 className="h-5 w-5" />}
            <span className="font-semibold">{status.data.status === 'failed' ? t.imports.failedTitle : t.imports.doneTitle}</span>
          </div>
          {status.data.stats && <Stats s={status.data.stats} />}
          <h3 className="mb-2 mt-5 text-sm font-semibold">{t.imports.rowErrors}</h3>
          {!asList(status.data.errors).length ? <p className="text-sm text-muted">{t.imports.noErrors}</p> : (
            <div className="max-h-80 overflow-auto rounded-xl border border-line">
              <table className="w-full text-sm"><thead className="sticky top-0 bg-subtle"><tr><th className="th">{t.imports.row}</th><th className="th">{t.imports.field}</th><th className="th">{t.imports.message}</th></tr></thead>
                <tbody>{status.data.errors.map((e, i) => <tr key={i} className="border-t border-line"><td className="td tabular">{e.row}</td><td className="td">{fieldLabel(e.field)}</td><td className="td whitespace-normal text-loss">{e.message}</td></tr>)}</tbody></table>
            </div>
          )}
          <Button className="mt-5" onClick={reset}>{t.imports.again}</Button>
        </div>
      )}
    </div>
  );
}

function PreviewTable({ upload }: { upload: ImportUpload }) {
  return (
    <div className="max-h-[360px] overflow-auto rounded-xl border border-line">
      <table className="w-full text-xs">
        <thead className="sticky top-0 bg-subtle"><tr><th className="th">#</th>{upload.columns.map((c, i) => <th key={i} className="th">{String.fromCharCode(65 + (i % 26))} · {c}</th>)}</tr></thead>
        <tbody>{upload.preview.map((r, i) => <tr key={i} className="border-t border-line"><td className="td text-faint tabular">{i + 1}</td>{r.map((c, j) => <td key={j} className="td max-w-[200px] truncate">{c ?? ''}</td>)}</tr>)}</tbody>
      </table>
    </div>
  );
}

function Stats({ s }: { s: Record<string, number> }) {
  return <div className="mt-4 flex flex-wrap gap-2">{Object.entries(s).map(([k, v]) => <Badge key={k} tone={k === 'failed' && v ? 'red' : 'gray'}>{t.imports.statsLabel[k] ?? k}: {fmt.int(v)}</Badge>)}</div>;
}

export function ImportHistory() {
  const q = useApi<unknown>(qk.imports.all, '/imports', undefined, { retry: false });
  if (q.isLoading) return <div className="p-4"><Spinner /></div>;
  if (q.isError) return <ErrorState error={q.error} compact />;
  const rows = asList<ImportStatus>(q.data);
  if (!rows.length) return <p className="px-5 pb-5 text-sm text-muted">{t.imports.historyEmpty}</p>;
  return (
    <ul className="divide-y divide-line">
      {rows.slice(0, 10).map((r) => (
        <li key={r.id} className="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
          <span className="min-w-0"><span className="block truncate text-ink">{r.file_name ?? `#${r.id}`}</span><span className="text-xs text-faint">{t.imports.kinds[r.kind] ?? r.kind} · {fmt.dateTime(r.created_at)}</span></span>
          <Badge tone={r.status === 'failed' ? 'red' : r.status === 'done' ? 'green' : 'blue'}>{t.status.sync[r.status] ?? r.status}</Badge>
        </li>
      ))}
    </ul>
  );
}
