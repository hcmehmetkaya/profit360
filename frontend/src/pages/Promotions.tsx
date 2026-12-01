import { useMemo, useRef, useState } from 'react';
import { AlertTriangle, BadgePercent, CheckCircle2, FileSpreadsheet, Star, Upload } from 'lucide-react';
import { api, type Query } from '@/api/client';
import { useApi, useApiMutation } from '@/api/hooks';
import { useAuth } from '@/auth/AuthContext';
import { Money } from '@/components/finance';
import { useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError, LockedFeature } from '@/components/states';
import { Badge, Button, Card, CardHeader, PageHeader, SkeletonRows, Tabs } from '@/components/ui';
import { useUrlState } from '@/lib/filters';
import { t, f } from '@/i18n';
import { cx, fmt, num } from '@/lib/format';

type Opt = { n: number; title?: string; subtitle?: string | null; commission_basis?: 'tariff' | 'current' | 'missing'; min: string | null; max: string | null; commission_pct: string; price: string; tsf_estimate: string | null; is_current: boolean; best: boolean;
  net_sales?: string; commission?: string; shipping?: string; shipping_basis?: string; shipping_note?: string; service_fee?: string; packaging?: string; unit_cost?: string;
  profit?: string; margin_pct?: string; below_target?: boolean };
type Item = { id: number; product_id: number | null; name: string; barcode: string; model_code: string | null; category: string | null; stock: number | null; current_tsf: string | null;
  customer_price: string | null; current_commission_pct: string | null; promotions: string | null; cost_missing: boolean; unmatched: boolean; desi: number | null;
  tariffs: { label: string; days: number | null; current_tier: number | null; options: Opt[] }[] };
type Kind = 'commission_tariff' | 'advantage_label' | 'flash';
type Result = { kind?: Kind; import: { id: number; file_name: string; created_at: string; rows: number; matched: number; valid_from: string | null; valid_until: string | null; expired: boolean } | null; target_margin_pct?: string; cargo_provider?: string | null;
  has_commission_tariff?: boolean; summary: { items: number; matched: number; missing_cost: number; better_option: number; below_target_now: number } | null; data: Item[]; notes?: string[] };

const PAGE = 30;

export default function Promotions() {
  const { hasFeature, can, writable } = useAuth();
  const p = t.promotions;
  const toast = useToast();
  const fileRef = useRef<HTMLInputElement>(null);
  const u = useUrlState();
  const kind = (u.get('kind', 'commission_tariff') as Kind);
  const [filter, setFilter] = useState<'all' | 'better' | 'below' | 'missing'>('all');
  const [q, setQ] = useState('');
  const [limit, setLimit] = useState(PAGE);
  const res = useApi<Result>(['promotions', 'analysis', kind], hasFeature('pricing') ? '/promotions/analysis' : null, { kind } as Query, { retry: false });
  const up = useApiMutation((file: File) => { const fd = new FormData(); fd.append('file', file); return api.upload<{ rows: number; matched: number; kind: Kind; kind_label: string }>('/promotions/import', fd); },
    { invalidate: [['promotions']], onSuccess: (r) => { toast.success(f(p.uploaded, { k: r.kind_label, n: fmt.int(r.rows), m: fmt.int(r.matched) })); u.set({ kind: r.kind }); setFilter('all'); setLimit(PAGE); } });

  const addProducts = useApiMutation((id: number) => api.post<{ created: number; linked: number }>(`/promotions/imports/${id}/add-products`, {}),
    { invalidate: [['promotions'], ['costs']], onSuccess: (r) => toast.success(f(p.productsAdded, { c: fmt.int(r.created), l: fmt.int(r.linked) })) });
  const rows = useMemo(() => {
    const all = res.data?.data ?? [];
    const s = q.trim().toLocaleLowerCase('tr-TR');
    return all.filter((it) => {
      if (s && !`${it.name} ${it.barcode} ${it.model_code ?? ''}`.toLocaleLowerCase('tr-TR').includes(s)) return false;
      const o = it.tariffs[0]?.options ?? [];
      const cur = o.find((x) => x.is_current);
      if (filter === 'better') return !!cur && !cur.best && o.some((x) => x.best);
      if (filter === 'below') return !!cur?.below_target;
      if (filter === 'missing') return it.cost_missing || it.unmatched;
      return true;
    });
  }, [res.data, q, filter]);

  if (!hasFeature('pricing')) return <div><PageHeader title={p.title} subtitle={p.subtitle} /><Card><LockedFeature feature="pricing" /></Card></div>;
  const d = res.data;
  const s = d?.summary;
  return (
    <div>
      <PageHeader title={p.title} subtitle={p.subtitle} />
      <Tabs<Kind> className="mb-4" value={kind} onChange={(v) => { u.set({ kind: v }); setFilter('all'); setLimit(PAGE); }} tabs={[
        { value: 'commission_tariff', label: p.kinds.commission_tariff }, { value: 'advantage_label', label: p.kinds.advantage_label }, { value: 'flash', label: p.kinds.flash },
      ]} />
      <Card className="mb-5">
        <div className="flex flex-col gap-4 p-5 lg:flex-row lg:items-center">
          <div className="flex-1">
            <div className="flex items-center gap-2 text-[15px] font-semibold"><FileSpreadsheet className="h-4 w-4 text-accent" />{p.kinds[kind]}</div>
            <p className="mt-1 text-[13px] text-muted">{p.uploadHelpKind[kind]}</p>
            {kind !== 'commission_tariff' && d?.import && d.has_commission_tariff === false && <p className="mt-2 text-xs text-warn">{p.needTariffFirst}</p>}
            {d?.import?.valid_until && (
              <p className={cx('mt-2 inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 text-xs font-medium', d.import.expired ? 'bg-warn-soft text-warn' : 'bg-gain-soft text-gain')}>
                {d.import.expired ? <AlertTriangle className="h-3.5 w-3.5" /> : <CheckCircle2 className="h-3.5 w-3.5" />}
                {d.import.expired ? f(p.expired, { d: fmt.dateTime(d.import.valid_until) }) : f(p.validUntil, { from: fmt.dateTime(d.import.valid_from), to: fmt.dateTime(d.import.valid_until) })}
              </p>
            )}
            {d?.import && d.import.rows > d.import.matched && can('costs.manage') && (
              <div className="mt-2 flex flex-wrap items-center gap-2 rounded-lg bg-warn-soft/60 px-3 py-2 text-[12.5px] text-warn">
                <span>{f(p.unmatchedInfo, { n: fmt.int(d.import.rows - d.import.matched) })}</span>
                <Button size="sm" variant="secondary" loading={addProducts.isPending} disabled={!writable} onClick={() => addProducts.mutate(d.import!.id)}>{p.addProducts}</Button>
              </div>
            )}
            <FormError error={addProducts.error} />
            {d?.import && <p className="mt-2 text-xs text-faint">{f(p.lastImport, { file: d.import.file_name, date: fmt.dateTime(d.import.created_at), n: fmt.int(d.import.rows), m: fmt.int(d.import.matched) })}</p>}
            <FormError error={up.error} />
          </div>
          <input ref={fileRef} type="file" accept=".xlsx" className="hidden" onChange={(e) => { const fl = e.target.files?.[0]; if (fl) up.mutate(fl); e.target.value = ''; }} />
          {can('pricing.use') && <Button icon={<Upload className="h-4 w-4" />} loading={up.isPending} disabled={!writable} onClick={() => fileRef.current?.click()}>{d?.import ? p.uploadAgain : p.upload}</Button>}
        </div>
      </Card>

      {res.isLoading ? <SkeletonRows rows={6} /> : res.isError ? <Card><ErrorState error={res.error} onRetry={() => res.refetch()} /></Card> : !d?.import ? (
        <Card><EmptyState icon={<BadgePercent className="h-6 w-6" />} title={f(p.emptyTitle, { k: p.kinds[kind] })} body={p.uploadHelpKind[kind]} /></Card>
      ) : (
        <>
          {s && (
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
              {([['all', p.sItems, s.items, ''], ['better', p.sBetter, s.better_option, 'text-gain'], ['below', p.sBelow, s.below_target_now, 'text-loss'], ['missing', p.sMissing, s.missing_cost + (s.items - s.matched), 'text-warn']] as const).map(([k, label, v, tone]) => (
                <button key={k} type="button" onClick={() => { setFilter(k); setLimit(PAGE); }} className={cx('card p-4 text-left transition-colors', filter === k ? 'ring-2 ring-accent' : 'hover:bg-subtle')}>
                  <div className="text-xs text-muted">{label}</div><div className={cx('mt-1 text-xl font-semibold tabular', v ? tone : '')}>{fmt.int(v)}</div>
                </button>
              ))}
            </div>
          )}
          <Card className="mb-4 p-4 text-[13px] text-muted">
            <ul className="list-disc space-y-1 pl-5">{(d.notes ?? []).map((n) => <li key={n}>{n}</li>)}</ul>
            <p className="mt-2 text-xs">{f(p.assumptions, { m: d.target_margin_pct ? Number(d.target_margin_pct).toLocaleString('tr-TR') : '—', c: d.cargo_provider ?? p.unknownCarrier })}</p>
          </Card>
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <input className="input h-9 max-w-xs py-0 text-[13px]" placeholder={p.search} value={q} onChange={(e) => { setQ(e.target.value); setLimit(PAGE); }} aria-label={p.search} />
            <span className="text-xs text-faint">{f(p.showing, { n: fmt.int(Math.min(limit, rows.length)), t: fmt.int(rows.length) })}</span>
          </div>
          {!rows.length ? <Card><EmptyState compact icon={<CheckCircle2 className="h-6 w-6" />} title={p.noRows} /></Card> : (
            <div className="space-y-3">
              {rows.slice(0, limit).map((it) => <ItemCard key={it.id} it={it} />)}
              {rows.length > limit && <div className="text-center"><Button variant="secondary" onClick={() => setLimit(limit + PAGE)}>{p.more}</Button></div>}
            </div>
          )}
        </>
      )}
    </div>
  );
}

function ItemCard({ it }: { it: Item }) {
  const p = t.promotions;
  const set = it.tariffs[0];
  return (
    <Card>
      <CardHeader title={<span className="line-clamp-1" title={it.name}>{it.name}</span>}
        subtitle={<span className="flex flex-wrap gap-x-3 gap-y-0.5 font-mono text-[11px]">
          <span>{it.barcode}</span>{it.stock !== null && <span>{p.stock}: {fmt.int(it.stock)}</span>}{it.desi !== null && <span>{it.desi} desi</span>}
          <span className="font-sans">{p.customerPrice}: <Money value={it.customer_price} /></span><span className="font-sans">TSF: <Money value={it.current_tsf} /></span>
        </span>}
        actions={<span className="flex flex-wrap gap-1">{it.unmatched && <Badge tone="orange">{p.unmatched}</Badge>}{it.cost_missing && <Badge tone="orange">{p.costMissing}</Badge>}{set && <Badge tone="gray">{set.label}</Badge>}</span>} />
      {set && (
        <div className="grid grid-cols-2 gap-2 px-4 pb-4 sm:px-5 sm:pb-5 lg:grid-cols-4">
          {set.options.map((o) => (
            <div key={o.n} className={cx('relative rounded-xl border p-3 text-[13px]', o.best ? 'border-gain/60 bg-gain-soft/40' : o.is_current ? 'border-accent/60' : 'border-line')}>
              <div className="flex flex-wrap items-center justify-between gap-1">
                <span className="text-[11px] font-semibold uppercase tracking-wide text-faint">{o.title ?? f(p.tier, { n: o.n })}</span>
                <span className="flex flex-wrap gap-1">{o.is_current && <Badge tone="accent">{p.current}</Badge>}{o.best && <Badge tone="green" icon={<Star className="h-3 w-3" />}>{p.best}</Badge>}</span>
              </div>
              <div className="mt-1 text-[11px] text-muted">{o.subtitle ? o.subtitle : o.min === null && o.max === null ? p.noLabel : o.max === null ? f(p.andAbove, { v: fmt.money(o.min) }) : o.min === null ? f(p.andBelow, { v: fmt.money(o.max) }) : `${fmt.money(o.min)} – ${fmt.money(o.max)}`}</div>
              <div className="mt-1.5 text-base font-semibold tabular text-ink"><Money value={o.price} /></div>
              <div className="text-[11px] text-muted">{p.commission} <span className="font-semibold text-ink">{o.commission_pct === null ? '—' : `%${Number(o.commission_pct).toLocaleString('tr-TR')}`}</span>{o.commission_basis === 'current' && <span className="text-faint"> ({p.currentCommission})</span>}{o.tsf_estimate && !o.is_current && <> · {p.tsf} ≈ <Money value={o.tsf_estimate} /></>}</div>
              {o.profit === undefined ? <div className="mt-2 text-xs text-warn">{it.unmatched ? p.needMatch : o.commission_pct === null ? p.needCommission : p.needCost}</div> : (
                <div className={cx('mt-2 rounded-lg px-2 py-1.5 text-xs', num(o.profit)! < 0 ? 'bg-loss-soft text-loss' : o.below_target ? 'bg-warn-soft text-warn' : 'bg-gain-soft text-gain')}
                  title={`${p.breakdown}: ${p.net} ${fmt.money(o.net_sales)} − ${p.commission} ${fmt.money(o.commission)} − ${p.shipping} ${fmt.money(o.shipping)} − ${p.service} ${fmt.money(o.service_fee)} − ${p.packaging} ${fmt.money(o.packaging)} − ${p.cost} ${fmt.money(o.unit_cost)}\n${o.shipping_note ?? ''}`}>
                  <span className="font-semibold tabular"><Money value={o.profit} /></span> {p.profit} · %{Number(o.margin_pct).toLocaleString('tr-TR')}
                  {o.below_target && num(o.profit)! >= 0 && <AlertTriangle className="ml-1 inline h-3 w-3" aria-label={p.belowTarget} />}
                  <div className="mt-0.5 text-[10.5px] opacity-80">{p.shipping} <Money value={o.shipping} />{o.shipping_basis === 'tariff' ? ` (${p.tariff})` : o.shipping_basis === 'rule' ? ` (${p.rule})` : ''}</div>
                </div>
              )}
            </div>
          ))}
        </div>
      )}
    </Card>
  );
}
