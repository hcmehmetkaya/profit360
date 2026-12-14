import { useEffect, useRef, useState } from 'react';
import { AlertTriangle, History, PackageCheck, RotateCcw, Upload } from 'lucide-react';
import { api } from '@/api/client';
import { useApi, useApiMutation } from '@/api/hooks';
import { DataTable } from '@/components/DataTable';
import { Modal, useToast } from '@/components/overlay';
import { ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, Input, PageHeader, SkeletonRows } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx, fmt } from '@/lib/format';

type Hist = { id: string; from: string; to: string; at: string; by: string; files: number; same: number; state: string; rolled_back: string | null; db_backup: string | null; error?: string; notes?: string };
type Info = { current: string; commit: string | null; built_at: string | null; staged: { to: string; at: string; notes: string } | null;
  last: { state?: string; step?: string; file?: string; error?: string; id?: string; t?: string } | null; history: Hist[];
  preflight: { ok: boolean; proc_open: boolean; disk_free_gb: number | null; message: string | null }; limits: { max_upload_mb: number }; maintenance_file: boolean };
type Staged = { from: string; to: string; changed: number; new: number; same: number; notes: string; preflight: Info['preflight'] };

const U = t.admin.update;
const KEY = ['admin', 'system-update'] as const;

export default function SystemUpdate() {
  const toast = useToast();
  const fileRef = useRef<HTMLInputElement>(null);
  const [staged, setStaged] = useState<Staged | null>(null);
  const [pw, setPw] = useState('');
  const [busy, setBusy] = useState(false);
  const [rb, setRb] = useState<Hist | null>(null);
  const q = useApi<Info>(KEY, '/admin/system/update', undefined, { retry: false, refetchInterval: busy ? 1500 : false });
  const stage = useApiMutation((file: File) => { const fd = new FormData(); fd.append('file', file); return api.upload<Staged>('/admin/system/update/stage', fd); },
    { invalidate: [KEY], onSuccess: (r) => setStaged(r) });
  const discard = useApiMutation(() => api.del('/admin/system/update/stage'), { invalidate: [KEY], onSuccess: () => { setStaged(null); setPw(''); } });
  const finalize = useApiMutation((id: string) => api.post<Hist>(`/admin/system/update/${id}/finalize`, {}), {
    invalidate: [KEY], onSuccess: (r) => { setBusy(false); toast.success(f(U.done, { v: r.to })); setTimeout(() => window.location.reload(), 1500); },
  });
  const apply = useApiMutation(() => api.post<{ id: string; to: string }>('/admin/system/update/apply', { password: pw }), {
    onSuccess: (r) => { setStaged(null); setPw(''); finalize.mutate(r.id); },
  });
  useEffect(() => { if (apply.isError || finalize.isError) setBusy(false); }, [apply.isError, finalize.isError]);

  if (q.isLoading) return <SkeletonRows rows={6} />;
  if (q.isError) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
  const d = q.data!;
  const pending = d.history.find((h) => h.state === 'dosyalar_yazildi' || h.state === 'migration_hatasi');
  const s = staged ?? (d.staged ? { from: d.current, to: d.staged.to, changed: -1, new: -1, same: -1, notes: d.staged.notes, preflight: d.preflight } : null);
  const running = busy || apply.isPending || finalize.isPending;

  return (
    <div className="space-y-4">
      <PageHeader title={U.title} subtitle={U.subtitle} />
      <Card className="p-5">
        <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
          <span className="text-muted">{U.current}: <span className="font-semibold text-ink">{d.current}</span></span>
          {d.commit && <span className="text-muted">commit <span className="font-mono text-ink">{d.commit}</span></span>}
          {d.built_at && <span className="text-muted">{U.built}: {fmt.dateTime(d.built_at)}</span>}
          {d.preflight.disk_free_gb !== null && <span className="text-muted">{U.disk}: {d.preflight.disk_free_gb} GB</span>}
        </div>
        {!d.preflight.ok && <p className="mt-3 rounded-lg bg-loss-soft px-3 py-2 text-[13px] text-loss">{d.preflight.message ?? U.preflightBad}</p>}
        {d.maintenance_file && !pending && !running && <p className="mt-3 rounded-lg bg-warn-soft px-3 py-2 text-[13px] text-warn">{U.maintenanceStuck}</p>}
      </Card>

      {pending && !running && (
        <Card className="border-warn/40 p-5">
          <div className="flex items-center gap-2 font-semibold text-warn"><AlertTriangle className="h-4 w-4" />{f(U.pending, { from: pending.from, to: pending.to })}</div>
          <p className="mt-1 text-[13px] text-muted">{pending.state === 'migration_hatasi' ? f(U.migrationFailed, { e: pending.error ?? '' }) : U.pendingBody}</p>
          <div className="mt-3 flex flex-wrap gap-2">
            <Button loading={finalize.isPending} onClick={() => { setBusy(true); finalize.mutate(pending.id); }}>{U.finish}</Button>
            <Button variant="secondary" icon={<RotateCcw className="h-4 w-4" />} onClick={() => setRb(pending)}>{U.rollback}</Button>
          </div>
          <FormError error={finalize.error} />
        </Card>
      )}

      {running && (
        <Card className="p-5">
          <div className="flex items-center gap-2 font-semibold"><span className="h-3 w-3 animate-spin rounded-full border-2 border-accent border-t-transparent" />{U.running}</div>
          <p className="mt-1 text-[13px] text-muted">{U.steps[d.last?.step ?? ''] ?? d.last?.step ?? ''}{d.last?.file ? ` · ${d.last.file}` : ''}</p>
          <p className="mt-1 text-xs text-faint">{U.dontClose}</p>
        </Card>
      )}

      {!pending && !running && (
        <Card className="p-5">
          <CardHeader title={U.upload} subtitle={f(U.uploadHelp, { mb: d.limits.max_upload_mb })} icon={<PackageCheck className="h-4 w-4" />} />
          <input ref={fileRef} type="file" accept=".zip" className="hidden" onChange={(e) => { const fl = e.target.files?.[0]; if (fl) stage.mutate(fl); e.target.value = ''; }} />
          {!s ? (
            <div className="px-5 pb-5"><Button icon={<Upload className="h-4 w-4" />} loading={stage.isPending} onClick={() => fileRef.current?.click()}>{U.choose}</Button><FormError error={stage.error} /></div>
          ) : (
            <div className="space-y-3 px-5 pb-5">
              <div className="rounded-xl border border-line p-4 text-sm">
                <div className="text-base font-semibold">{s.from} → {s.to}</div>
                {s.changed >= 0 && <div className="mt-1 text-[13px] text-muted">{f(U.summary, { c: fmt.int(s.changed), n: fmt.int(s.new), s: fmt.int(s.same) })}</div>}
                {s.notes && <pre className="mt-3 max-h-60 overflow-auto whitespace-pre-wrap rounded-lg bg-subtle p-3 font-sans text-[12.5px] text-ink/85">{s.notes}</pre>}
              </div>
              <ul className="list-disc space-y-1 pl-5 text-[12.5px] text-muted">{U.applyNotes.map((n) => <li key={n}>{n}</li>)}</ul>
              <div className="flex flex-wrap items-end gap-2">
                <div className="w-64"><Input type="password" label={U.password} value={pw} onChange={(e) => setPw(e.target.value)} autoComplete="current-password" error={apply.error?.fields?.password} /></div>
                <Button disabled={!pw || !s.preflight.ok} loading={apply.isPending} onClick={() => { setBusy(true); apply.mutate(undefined); }}>{U.apply}</Button>
                <Button variant="ghost" onClick={() => discard.mutate(undefined)}>{U.cancel}</Button>
              </div>
              {apply.error && !apply.error.fields?.password && <FormError error={apply.error} />}
            </div>
          )}
        </Card>
      )}

      {d.last?.state === 'hata' && !running && <Card className="p-4 text-[13px] text-loss"><AlertTriangle className="mr-1 inline h-4 w-4" />{U.lastError}: {d.last.error}</Card>}

      <Card className="overflow-hidden">
        <CardHeader title={U.history} icon={<History className="h-4 w-4" />} />
        {!d.history.length ? <p className="px-5 pb-5 text-sm text-muted">{U.noHistory}</p> : (
          <DataTable<Hist> rows={d.history} rowKey={(h) => h.id} columns={[
            { key: 'at', header: U.when, render: (h) => <span><span className="block">{fmt.dateTime(h.at)}</span><span className="text-[11px] text-faint">{h.by}</span></span> },
            { key: 'v', header: U.version, render: (h) => <span className="font-medium">{h.from} → {h.to}</span> },
            { key: 'files', header: U.files, align: 'right', render: (h) => fmt.int(h.files) },
            { key: 'state', header: U.state, render: (h) => <Badge tone={h.state === 'tamam' ? 'green' : h.state === 'geri_alindi' ? 'gray' : 'orange'}>{U.states[h.state] ?? h.state}</Badge> },
            { key: 'rb', header: '', align: 'right', render: (h) => h.rolled_back ? <span className="text-[11px] text-faint">{h.rolled_back}</span>
              : <Button size="sm" variant="secondary" icon={<RotateCcw className="h-3.5 w-3.5" />} onClick={() => setRb(h)}>{U.rollback}</Button> },
          ]} />
        )}
      </Card>
      {rb && <RollbackModal h={rb} onClose={() => setRb(null)} />}
    </div>
  );
}

function RollbackModal({ h, onClose }: { h: Hist; onClose: () => void }) {
  const toast = useToast();
  const [pw, setPw] = useState('');
  const [db, setDb] = useState(h.state === 'migration_hatasi');
  const m = useApiMutation(() => api.post(`/admin/system/update/${h.id}/rollback`, { password: pw, with_db: db }), {
    invalidate: [KEY], onSuccess: () => { toast.success(f(U.rolledBack, { v: h.from })); onClose(); setTimeout(() => window.location.reload(), 1500); },
  });
  return (
    <Modal open onClose={onClose} title={f(U.rollbackTitle, { to: h.to, from: h.from })} description={U.rollbackBody}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button variant="danger" disabled={!pw} loading={m.isPending} onClick={() => m.mutate(undefined)}>{U.rollback}</Button></>}>
      <div className="space-y-3">
        <Checkbox checked={db} onChange={(v) => setDb(v)} label={U.withDb} />
        {db && <p className={cx('rounded-lg bg-warn-soft px-3 py-2 text-[12.5px] text-warn')}>{f(U.withDbWarn, { at: fmt.dateTime(h.at) })}</p>}
        <Input type="password" label={U.password} value={pw} onChange={(e) => setPw(e.target.value)} error={m.error?.fields?.password} />
        {m.error && !m.error.fields?.password && <FormError error={m.error} />}
      </div>
    </Modal>
  );
}
