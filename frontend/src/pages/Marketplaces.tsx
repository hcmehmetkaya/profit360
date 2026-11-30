import { useState } from 'react';
import { CheckCircle2, ExternalLink, Pause, Play, PlugZap, RefreshCw, Settings2, ShieldCheck, Store as StoreIcon, Trash2, Clock, AlertCircle } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Marketplace, Store, SyncRun } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { ConfirmDialog, Drawer, Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Input, PageHeader, Select, Skeleton, SkeletonRows, Tabs } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx, fmt, isoDate } from '@/lib/format';

const mpInitials = (n: string) => n.split(/\s+/).map((s) => s[0]).join('').slice(0, 2).toLocaleUpperCase('tr-TR');

export default function Marketplaces() {
  const { can, writable, me } = useAuth();
  const mq = useApi<unknown>(qk.stores.marketplaces, '/marketplaces', undefined, { retry: false, staleTime: 10 * 60_000 });
  const sq = useApi<unknown>(qk.stores.all, '/stores', undefined, { retry: false });
  const mps = asList<Marketplace>(mq.data, 'marketplaces');
  const stores = asList<Store>(sq.data);
  const [connect, setConnect] = useState<Marketplace | null | 'pick'>(null);
  const [manage, setManage] = useState<Store | null>(null);
  const manageable = can('stores.manage') && writable;
  const limit = me?.subscription?.limits.stores;

  return (
    <div>
      <PageHeader title={t.marketplaces.title} subtitle={t.marketplaces.subtitle}
        actions={can('stores.manage') && <Button icon={<PlugZap className="h-4 w-4" />} disabled={!writable} onClick={() => setConnect('pick')}>{t.marketplaces.connect}</Button>} />

      <Card className="mb-5 overflow-hidden">
        <CardHeader title={t.marketplaces.connected} subtitle={limit ? f(t.marketplaces.storeLimit, { n: limit }) : undefined} />
        {sq.isLoading ? <SkeletonRows rows={3} /> : sq.isError ? <ErrorState error={sq.error} onRetry={() => sq.refetch()} /> : !stores.length ? (
          <EmptyState icon={<StoreIcon className="h-6 w-6" />} title={t.marketplaces.noStores} body={t.marketplaces.noStoresBody}
            actions={can('stores.manage') && <Button disabled={!writable} onClick={() => setConnect('pick')}>{t.marketplaces.connect}</Button>} />
        ) : (
          <ul className="divide-y divide-line border-t border-line">
            {stores.map((s) => <StoreRow key={s.id} s={s} mpName={mps.find((m) => m.code === s.marketplace)?.name ?? s.marketplace} manageable={manageable} onManage={() => setManage(s)} />)}
          </ul>
        )}
      </Card>

      <h2 className="mb-3 text-[15px] font-semibold">{t.marketplaces.available}</h2>
      {mq.isLoading ? <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">{Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-28" />)}</div>
        : mq.isError ? <Card><ErrorState error={mq.error} compact /></Card> : (
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            {mps.map((m) => {
              const soon = m.status === 'coming_soon';
              return (
                <div key={m.code} className={cx('card flex flex-col p-4', soon && 'opacity-70')}>
                  <div className="flex items-center gap-3">
                    <span className={cx('flex h-10 w-10 items-center justify-center rounded-xl text-sm font-bold', soon ? 'bg-subtle text-faint' : 'bg-navy-800 text-accent dark:bg-navy-700')}>{mpInitials(m.name)}</span>
                    <div className="min-w-0"><div className="truncate font-semibold text-ink">{m.name}</div>{soon ? <Badge tone="gray" icon={<Clock className="h-3 w-3" />}>{t.marketplaces.comingSoon}</Badge> : <Badge tone="green">API</Badge>}</div>
                  </div>
                  <div className="mt-auto pt-4">
                    <Button size="sm" variant={soon ? 'ghost' : 'secondary'} className="w-full" disabled={soon || !manageable} onClick={() => setConnect(m)}>{soon ? t.marketplaces.comingSoon : t.marketplaces.connect}</Button>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      {connect && <ConnectWizard initial={connect === 'pick' ? null : connect} marketplaces={mps} onClose={() => setConnect(null)} />}
      {manage && <StoreDrawer store={manage} manageable={manageable} onClose={() => setManage(null)} />}
    </div>
  );
}

function StoreRow({ s, mpName, manageable, onManage }: { s: Store; mpName: string; manageable: boolean; onManage: () => void }) {
  const toast = useToast();
  const test = useApiMutation(() => api.post<{ ok: boolean; message?: string }>(`/stores/${s.id}/test`), { onSuccess: (r) => (r.ok ? toast.success(r.message || t.marketplaces.testOk) : toast.error(r.message || t.errors.generic)) });
  const sync = useApiMutation((kind: string) => api.post(`/stores/${s.id}/sync`, { kind }), { invalidate: [qk.stores.all, qk.stores.runs(s.id)], onSuccess: () => toast.success(t.marketplaces.syncQueued) });
  const statusTone = s.status === 'active' ? 'green' : s.status === 'paused' ? 'gray' : 'red';
  return (
    <li className="flex flex-col gap-3 px-5 py-4 lg:flex-row lg:items-center">
      <div className="flex min-w-0 flex-1 items-center gap-3">
        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy-800 text-sm font-bold text-accent dark:bg-navy-700">{mpInitials(mpName)}</span>
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2"><span className="truncate font-semibold text-ink">{s.name}</span><Badge tone={statusTone}>{t.status.store[s.status] ?? s.status}</Badge>{s.is_test_env && <Badge tone="orange">{t.marketplaces.testEnv}</Badge>}</div>
          <div className="mt-0.5 text-xs text-muted">{mpName}{s.external_seller_id && ` · #${s.external_seller_id}`}{s.credentials_hint && ` · ${s.credentials_hint}`}</div>
          {s.last_error && <div className="mt-1 flex items-center gap-1 text-xs text-loss"><AlertCircle className="h-3.5 w-3.5" />{s.last_error}</div>}
        </div>
      </div>
      <div className="grid grid-cols-2 gap-x-6 gap-y-1 text-xs lg:w-72">
        <span className="text-faint">{t.marketplaces.lastSync}</span><span className="text-ink">{s.last_sync_at ? fmt.dateTime(s.last_sync_at) : t.marketplaces.never}</span>
        <span className="text-faint">{t.marketplaces.lastSuccess}</span><span className="text-ink">{s.last_success_at ? fmt.dateTime(s.last_success_at) : t.marketplaces.never}</span>
      </div>
      <div className="flex flex-wrap gap-2">
        {manageable && <Button size="sm" variant="secondary" icon={<ShieldCheck className="h-3.5 w-3.5" />} loading={test.isPending} onClick={() => test.mutate(undefined, { onError: (e) => toast.error(e.message) })}>{t.marketplaces.test}</Button>}
        {manageable && <Button size="sm" variant="secondary" icon={<RefreshCw className="h-3.5 w-3.5" />} loading={sync.isPending} disabled={s.status === 'paused'} onClick={() => sync.mutate('full', { onError: (e) => toast.error(e.message) })}>{t.marketplaces.sync}</Button>}
        <Button size="sm" variant="ghost" icon={<Settings2 className="h-3.5 w-3.5" />} onClick={onManage}>{t.marketplaces.manage}</Button>
      </div>
    </li>
  );
}

function ConnectWizard({ initial, marketplaces, onClose }: { initial: Marketplace | null; marketplaces: Marketplace[]; onClose: () => void }) {
  const toast = useToast();
  const [mp, setMp] = useState<Marketplace | null>(initial);
  const [step, setStep] = useState(initial ? 1 : 0);
  const [name, setName] = useState(initial?.name ?? '');
  const [creds, setCreds] = useState<Record<string, string>>({});
  const d = new Date(); d.setDate(d.getDate() - 90);
  const [syncFrom, setSyncFrom] = useState(isoDate(d));
  const m = useApiMutation((b: unknown) => api.post<Store>('/stores', b), { invalidate: [qk.stores.all, qk.onboarding], onSuccess: () => { setStep(3); toast.success(t.marketplaces.connectedOk); } });
  const credErr = m.error?.fields.credentials;
  const available = marketplaces.filter((x) => x.status === 'available');
  const steps = t.marketplaces.steps;
  const canNext = step === 0 ? !!mp : step === 1 ? !!name.trim() && (mp?.credential_fields ?? []).every((cf) => (creds[cf.key] ?? '').trim()) : true;
  return (
    <Modal open onClose={onClose} size="lg" title={mp ? f(t.marketplaces.connectTitle, { name: mp.name }) : t.marketplaces.connect}
      footer={step < 3 ? <>
        {step > 0 && <Button variant="ghost" onClick={() => setStep(step - 1)} disabled={m.isPending}>{t.common.back}</Button>}
        {step < 2 ? <Button disabled={!canNext} onClick={() => setStep(step + 1)}>{t.common.next}</Button>
          : <Button loading={m.isPending} onClick={() => m.mutate({ marketplace: mp!.code, name: name.trim(), credentials: creds, sync_from: syncFrom }, { onError: (e) => { if (e.fields.credentials || Object.keys(e.fields).some((k) => k.startsWith('credentials'))) setStep(1); } })}>{m.isPending ? t.marketplaces.testing : t.marketplaces.connect}</Button>}
      </> : <Button onClick={onClose}>{t.common.finish}</Button>}>
      <ol className="mb-5 flex gap-2" aria-label="Adımlar">
        {steps.map((s, i) => <li key={s} className={cx('h-1.5 flex-1 rounded-full', i <= step ? 'bg-accent' : 'bg-subtle')} title={s} aria-current={i === step ? 'step' : undefined}><span className="sr-only">{s}</span></li>)}
      </ol>
      <p className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted">{step + 1}. {steps[step]}</p>
      {step === 0 && (
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
          {marketplaces.map((x) => (
            <button key={x.code} type="button" disabled={x.status !== 'available'} onClick={() => { setMp(x); setName(x.name); }} aria-pressed={mp?.code === x.code}
              className={cx('rounded-xl border p-3 text-left text-sm transition', mp?.code === x.code ? 'border-accent bg-accent-soft/40 ring-2 ring-accent/30' : 'border-line hover:bg-subtle', x.status !== 'available' && 'cursor-not-allowed opacity-50')}>
              <span className="block font-semibold text-ink">{x.name}</span>
              <span className="text-xs text-muted">{x.status === 'available' ? 'API' : t.marketplaces.comingSoon}</span>
            </button>
          ))}
          {!available.length && <p className="col-span-full text-sm text-muted">{t.errors.notImplemented}</p>}
        </div>
      )}
      {step === 1 && mp && (
        <div className="space-y-4">
          <FormError error={m.error} />
          {credErr && <p className="rounded-lg bg-loss-soft px-3 py-2 text-sm text-loss" role="alert">{credErr}</p>}
          <Input label={t.marketplaces.storeName} value={name} onChange={(e) => setName(e.target.value)} error={m.error?.fields.name} required />
          {mp.credential_fields.map((cf) => (
            <Input key={cf.key} label={cf.label} type={cf.secret ? 'password' : 'text'} autoComplete="off" value={creds[cf.key] ?? ''} help={cf.help ?? undefined} required
              onChange={(e) => setCreds((c) => ({ ...c, [cf.key]: e.target.value }))} error={m.error?.fields[`credentials.${cf.key}`]} />
          ))}
          <p className="flex items-start gap-2 text-xs text-muted"><ShieldCheck className="mt-0.5 h-3.5 w-3.5 shrink-0 text-accent" />{t.marketplaces.credentialsSafe}</p>
          {mp.docs_url && <a href={mp.docs_url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-sm link">{t.marketplaces.howTo}<ExternalLink className="h-3.5 w-3.5" /></a>}
        </div>
      )}
      {step === 2 && (
        <div className="space-y-4">
          <FormError error={m.error} />
          <Input type="date" label={t.marketplaces.syncFrom} value={syncFrom} max={isoDate(new Date())} onChange={(e) => setSyncFrom(e.target.value)} help={t.marketplaces.syncFromHelp} error={m.error?.fields.sync_from} />
        </div>
      )}
      {step === 3 && <div className="flex flex-col items-center py-6 text-center"><CheckCircle2 className="h-12 w-12 text-gain" /><p className="mt-3 font-semibold">{t.marketplaces.connectedOk}</p></div>}
    </Modal>
  );
}

const RULE_FIELDS = ['commission_rate', 'shipping_estimate', 'service_fee_estimate', 'return_shipping_estimate'] as const;

function StoreDrawer({ store, manageable, onClose }: { store: Store; manageable: boolean; onClose: () => void }) {
  const toast = useToast();
  const [tab, setTab] = useState<'history' | 'rules' | 'credentials'>('history');
  const runs = useApi<unknown>(qk.stores.runs(store.id), `/stores/${store.id}/sync-runs`, undefined, { retry: false, refetchInterval: 15_000 });
  const [rules, setRules] = useState<Record<string, string>>(() => Object.fromEntries(RULE_FIELDS.map((k) => [k, store.rules?.[k] != null ? String(store.rules[k]) : ''])));
  const [creds, setCreds] = useState<Record<string, string>>({});
  const [confirmDel, setConfirmDel] = useState(false);
  const [kind, setKind] = useState('full');
  const mps = useApi<unknown>(qk.stores.marketplaces, '/marketplaces', undefined, { retry: false });
  const mp = asList<Marketplace>(mps.data, 'marketplaces').find((m) => m.code === store.marketplace);
  const update = useApiMutation((b: unknown) => api.put(`/stores/${store.id}`, b), { invalidate: [qk.stores.all], onSuccess: () => toast.success(t.common.changesSaved) });
  const del = useApiMutation(() => api.del(`/stores/${store.id}`), { invalidate: [qk.stores.all], onSuccess: () => { toast.success(t.common.deleted); onClose(); } });
  const sync = useApiMutation((k: string) => api.post(`/stores/${store.id}/sync`, { kind: k }), { invalidate: [qk.stores.runs(store.id)], onSuccess: () => toast.success(t.marketplaces.syncQueued) });
  return (
    <Drawer open onClose={onClose} title={store.name} subtitle={mp?.name ?? store.marketplace}
      actions={manageable && <Button size="sm" variant="secondary" icon={store.status === 'paused' ? <Play className="h-3.5 w-3.5" /> : <Pause className="h-3.5 w-3.5" />} loading={update.isPending}
        onClick={() => update.mutate({ status: store.status === 'paused' ? 'active' : 'paused' })}>{store.status === 'paused' ? t.marketplaces.activate : t.marketplaces.pause}</Button>}>
      <Tabs className="mb-4" value={tab} onChange={setTab} tabs={[{ value: 'history', label: t.marketplaces.history }, { value: 'rules', label: t.marketplaces.rules }, { value: 'credentials', label: t.marketplaces.updateCredentials, hidden: !manageable }]} />
      {tab === 'history' && (
        <Card className="overflow-hidden">
          {manageable && (
            <div className="flex flex-wrap items-end gap-2 border-b border-line p-4">
              <Select wrapClass="w-40" label={t.marketplaces.kind} value={kind} onChange={(e) => setKind(e.target.value)} options={Object.entries(t.marketplaces.syncKinds).map(([value, label]) => ({ value, label }))} />
              <Button icon={<RefreshCw className="h-4 w-4" />} loading={sync.isPending} onClick={() => sync.mutate(kind, { onError: (e) => toast.error(e.message) })}>{t.marketplaces.sync}</Button>
            </div>
          )}
          {runs.isLoading ? <SkeletonRows /> : runs.isError ? <ErrorState error={runs.error} compact /> : !asList(runs.data).length ? <p className="p-5 text-sm text-muted">{t.marketplaces.historyEmpty}</p> : (
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-subtle"><tr><th className="th">{t.marketplaces.kind}</th><th className="th">{t.common.status}</th><th className="th">{t.marketplaces.started}</th><th className="th">{t.marketplaces.finished}</th><th className="th">{t.marketplaces.stats}</th></tr></thead>
              <tbody>{asList<SyncRun>(runs.data).map((r) => (
                <tr key={r.id} className="border-t border-line align-top">
                  <td className="td">{t.marketplaces.syncKinds[r.kind] ?? r.kind}<div className="text-[11px] text-faint">{r.trigger_type}</div></td>
                  <td className="td"><Badge tone={r.status === 'success' || r.status === 'done' ? 'green' : r.status === 'failed' ? 'red' : 'blue'}>{t.status.sync[r.status] ?? r.status}</Badge>{r.error && <div className="mt-1 max-w-[220px] whitespace-normal text-xs text-loss">{r.error}</div>}</td>
                  <td className="td text-muted">{fmt.dateTime(r.started_at)}</td>
                  <td className="td text-muted">{fmt.dateTime(r.finished_at)}</td>
                  <td className="td text-xs text-muted">{r.stats ? Object.entries(r.stats).map(([k, v]) => `${k}: ${v}`).join(' · ') : '—'}</td>
                </tr>
              ))}</tbody>
            </table></div>
          )}
        </Card>
      )}
      {tab === 'rules' && (
        <Card className="p-5">
          <p className="mb-4 text-sm text-muted">{t.marketplaces.rulesHelp}</p>
          <FormError error={update.error} />
          <div className="grid gap-4 sm:grid-cols-2">
            {RULE_FIELDS.map((k) => <Input key={k} label={t.settings.rules[k]} inputMode="decimal" disabled={!manageable} value={rules[k]} onChange={(e) => setRules((r) => ({ ...r, [k]: e.target.value }))} error={update.error?.fields[`rules.${k}`]} placeholder="—" />)}
          </div>
          {manageable && <Button className="mt-5" loading={update.isPending} onClick={() => update.mutate({ rules: Object.fromEntries(Object.entries(rules).map(([k, v]) => [k, v.trim() === '' ? null : v.trim()])) })}>{t.common.save}</Button>}
        </Card>
      )}
      {tab === 'credentials' && (
        <Card className="p-5">
          <div className="space-y-4">
            <FormError error={update.error} />
            {(mp?.credential_fields ?? []).map((cf) => <Input key={cf.key} label={cf.label} type={cf.secret ? 'password' : 'text'} autoComplete="off" value={creds[cf.key] ?? ''} onChange={(e) => setCreds((c) => ({ ...c, [cf.key]: e.target.value }))} help={cf.help ?? undefined} />)}
            <Button loading={update.isPending} disabled={!Object.values(creds).some(Boolean)} onClick={() => update.mutate({ credentials: creds })}>{t.common.save}</Button>
          </div>
          <div className="mt-8 border-t border-line pt-5">
            <Button variant="danger" icon={<Trash2 className="h-4 w-4" />} onClick={() => setConfirmDel(true)}>{t.marketplaces.remove}</Button>
          </div>
        </Card>
      )}
      <ConfirmDialog open={confirmDel} onClose={() => setConfirmDel(false)} danger title={t.marketplaces.remove} body={t.marketplaces.removeConfirm} loading={del.isPending} onConfirm={() => del.mutate(undefined)} confirmLabel={t.marketplaces.remove} />
    </Drawer>
  );
}
