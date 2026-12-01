import { useMemo, useState } from 'react';
import { Crosshair, RefreshCw, TrendingDown, Trophy, Users } from 'lucide-react';
import { api, type Query } from '@/api/client';
import { useApi, useApiMutation } from '@/api/hooks';
import { useAuth } from '@/auth/AuthContext';
import { DataTable } from '@/components/DataTable';
import { Money } from '@/components/finance';
import { useToast } from '@/components/overlay';
import { EmptyState, ErrorState, LockedFeature } from '@/components/states';
import { Badge, Button, Card, PageHeader, SkeletonRows } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx, fmt, num } from '@/lib/format';

type Eval = { price: string; commission_pct: string | null; profit?: string; margin_pct?: string; below_target?: boolean; shipping?: string; shipping_note?: string; commission?: string; net_sales?: string; unit_cost?: string };
type Row = { barcode: string; product_id: number | null; name: string | null; sku: string | null; order: number | null; multiple_sellers: boolean | null; status: 'winning' | 'losing' | 'single' | 'unknown';
  list_price: string | null; own_price: string | null; own_price_basis: 'buybox' | 'promo_ratio' | 'list' | null; buybox_price: string | null; second_price: string | null; third_price: string | null; own: Eval | null; at_buybox: Eval | null; cost_missing: boolean; unmatched: boolean };
type Res = { store_id: number | null; last_checked_at: string | null; summary: { total: number; winning: number; losing: number; single: number; competitive: number; losing_profitable: number; win_rate_pct: string | null } | null; data: Row[]; notes?: string[] };
type F = 'all' | 'losing' | 'winning' | 'single' | 'losing_profitable';

function ProfitChip({ e, missing }: { e: Eval | null; missing?: string }) {
  if (!e) return <span className="text-faint">—</span>;
  if (e.profit === undefined) return <span className="text-[11px] text-warn">{missing}</span>;
  const p = num(e.profit) ?? 0;
  return (
    <span title={e.shipping_note ? `${t.buybox.shipping}: ${fmt.money(e.shipping)} · ${e.shipping_note}` : undefined}
      className={cx('inline-flex items-center rounded-md px-1.5 py-0.5 text-[11px] font-semibold tabular', p < 0 ? 'bg-loss-soft text-loss' : e.below_target ? 'bg-warn-soft text-warn' : 'bg-gain-soft text-gain')}>
      {p < 0 ? f(t.buybox.loss, { v: fmt.money(String(Math.abs(p))) }) : f(t.buybox.profit, { v: fmt.money(e.profit) })} (%{Number(e.margin_pct).toLocaleString('tr-TR')})
    </span>
  );
}

function Manual({ row }: { row: Row }) {
  const b = t.buybox;
  const [v, setV] = useState('');
  const [res, setRes] = useState<Eval | null>(null);
  const m = useApiMutation((price: string) => api.get<Eval>('/buybox/quote', { barcode: row.barcode, price }), { onSuccess: (r) => setRes(r) });
  return (
    <div className="flex min-w-[180px] flex-col gap-1">
      <div className="flex gap-1">
        <input className="input h-8 w-24 py-0 text-[12px]" inputMode="decimal" placeholder={b.manualPh} value={v} onChange={(e) => { setV(e.target.value); setRes(null); }} aria-label={b.manual} />
        <Button size="sm" variant="secondary" loading={m.isPending} disabled={!v} onClick={() => m.mutate(v)}>{b.calc}</Button>
      </div>
      {m.error && <span className="text-[11px] text-loss">{m.error.message}</span>}
      {res && <ProfitChip e={res} missing={b.needCost} />}
    </div>
  );
}

export default function Buybox() {
  const { hasFeature, can, writable } = useAuth();
  const b = t.buybox;
  const toast = useToast();
  const [flt, setFlt] = useState<F>('all');
  const [q, setQ] = useState('');
  const [limit, setLimit] = useState(100);
  const res = useApi<Res>(['buybox'], hasFeature('pricing') ? '/buybox' : null, undefined as Query | undefined, { retry: false });
  const refresh = useApiMutation(() => api.post<{ queued: number }>('/buybox/refresh', {}), { onSuccess: () => toast.success(b.refreshQueued) });
  const rows = useMemo(() => {
    const s = q.trim().toLocaleLowerCase('tr-TR');
    return (res.data?.data ?? []).filter((r) => {
      if (s && !`${r.name ?? ''} ${r.barcode} ${r.sku ?? ''}`.toLocaleLowerCase('tr-TR').includes(s)) return false;
      if (flt === 'losing_profitable') return r.status === 'losing' && (num(r.at_buybox?.profit ?? null) ?? -1) > 0;
      return flt === 'all' || r.status === flt;
    });
  }, [res.data, q, flt]);
  if (!hasFeature('pricing')) return <div><PageHeader title={b.title} subtitle={b.subtitle} /><Card><LockedFeature feature="pricing" /></Card></div>;
  const d = res.data; const s = d?.summary;
  const cards: { k: F; label: string; v: number | string; sub: string; icon: JSX.Element; tone: string }[] = s ? [
    { k: 'winning', label: b.winning, v: fmt.int(s.winning), sub: f(b.ofCompetitive, { n: fmt.int(s.competitive) }), icon: <Trophy className="h-5 w-5" />, tone: 'text-gain bg-gain-soft' },
    { k: 'losing', label: b.losing, v: fmt.int(s.losing), sub: b.competitorsAhead, icon: <TrendingDown className="h-5 w-5" />, tone: 'text-loss bg-loss-soft' },
    { k: 'losing_profitable', label: b.losingProfitable, v: fmt.int(s.losing_profitable), sub: b.losingProfitableSub, icon: <Crosshair className="h-5 w-5" />, tone: 'text-warn bg-warn-soft' },
    { k: 'all', label: b.winRate, v: s.win_rate_pct === null ? '—' : `%${Number(s.win_rate_pct).toLocaleString('tr-TR')}`, sub: f(b.competitiveOf, { n: fmt.int(s.competitive), t: fmt.int(s.total) }), icon: <Users className="h-5 w-5" />, tone: 'text-info bg-info-soft' },
  ] : [];
  return (
    <div>
      <PageHeader title={b.title} subtitle={b.subtitle} actions={<div className="flex items-center gap-3">
        {d?.last_checked_at && <span className="hidden text-xs text-faint sm:inline">{b.lastUpdate}: {fmt.dateTime(d.last_checked_at)}</span>}
        {can('pricing.use') && <Button icon={<RefreshCw className="h-4 w-4" />} loading={refresh.isPending} disabled={!writable} onClick={() => refresh.mutate(undefined)}>{b.refresh}</Button>}
      </div>} />
      {refresh.error && <Card className="mb-4 p-4 text-sm text-loss">{refresh.error.message}</Card>}
      {res.isLoading ? <SkeletonRows rows={8} /> : res.isError ? <Card><ErrorState error={res.error} onRetry={() => res.refetch()} /></Card> : !d?.data.length ? (
        <Card><EmptyState icon={<Trophy className="h-6 w-6" />} title={b.emptyTitle} body={b.emptyBody} /></Card>
      ) : (
        <>
          <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            {cards.map((c) => (
              <button key={c.label} type="button" onClick={() => { setFlt(c.k); setLimit(100); }} className={cx('card flex items-center gap-3 p-4 text-left transition-colors', flt === c.k ? 'ring-2 ring-accent' : 'hover:bg-subtle')}>
                <span className={cx('flex h-10 w-10 shrink-0 items-center justify-center rounded-xl', c.tone)}>{c.icon}</span>
                <span className="min-w-0"><span className="block text-xs text-muted">{c.label}</span><span className="block text-xl font-semibold tabular">{c.v}</span><span className="block truncate text-[11px] text-faint">{c.sub}</span></span>
              </button>
            ))}
          </div>
          <Card className="mb-4 p-4 text-[13px] text-muted"><ul className="list-disc space-y-1 pl-5">{(d.notes ?? []).map((n) => <li key={n}>{n}</li>)}</ul></Card>
          <Card className="overflow-hidden">
            <DataTable<Row> rows={rows.slice(0, limit)} rowKey={(r) => r.barcode}
              toolbar={<>
                <input className="input h-9 max-w-xs py-0 text-[13px]" placeholder={b.search} value={q} onChange={(e) => { setQ(e.target.value); setLimit(100); }} aria-label={b.search} />
                <select className="input h-9 w-auto py-0 text-[13px]" value={flt} onChange={(e) => { setFlt(e.target.value as F); setLimit(100); }} aria-label={b.status}>
                  {(['all', 'losing', 'losing_profitable', 'winning', 'single'] as F[]).map((k) => <option key={k} value={k}>{b.filters[k]}</option>)}
                </select>
                <span className="text-xs text-faint">{f(b.showing, { n: fmt.int(Math.min(limit, rows.length)), t: fmt.int(rows.length) })}</span>
              </>}
              rowClassName={(r) => (r.status === 'losing' ? 'bg-loss-soft/20 hover:bg-loss-soft/40' : 'hover:bg-subtle')}
              columns={[
                { key: 'name', header: b.product, render: (r) => <span className="block max-w-[300px]"><span className="line-clamp-2 text-ink">{r.name ?? '—'}</span><span className="font-mono text-[10.5px] text-faint">{r.barcode}</span>
                  {r.unmatched && <Badge tone="orange" className="ml-1">{b.unmatched}</Badge>}{r.cost_missing && <Badge tone="orange" className="ml-1">{b.costMissing}</Badge>}</span> },
                { key: 'list', header: b.listPrice, render: (r) => <span className="flex flex-col items-start gap-1"><Money value={r.own_price} className="font-semibold" /><ProfitChip e={r.own} missing={r.unmatched ? b.needMatch : b.needCost} />
                  <span className={cx('text-[10.5px]', r.own_price_basis === 'list' ? 'text-warn' : 'text-faint')}>{r.own_price_basis ? b.ownBasis[r.own_price_basis] : ''}{r.list_price && r.own_price_basis !== 'list' ? ` · TSF ${fmt.money(r.list_price)}` : ''}</span></span> },
                { key: 'bb', header: b.buyboxPrice, render: (r) => <span className="flex flex-col items-start gap-1"><Money value={r.buybox_price} className="font-semibold" /><ProfitChip e={r.at_buybox} missing={r.unmatched ? b.needMatch : b.needCost} />
                  {(r.second_price || r.third_price) && <span className="text-[10.5px] text-faint">{b.next}: {[r.second_price, r.third_price].filter(Boolean).map((x) => fmt.money(x)).join(' · ')}</span>}</span> },
                { key: 'order', header: b.order, align: 'center', render: (r) => <span className="font-semibold tabular">{r.order ?? '—'}</span> },
                { key: 'status', header: b.status, render: (r) => <Badge tone={r.status === 'winning' ? 'green' : r.status === 'losing' ? 'red' : r.status === 'single' ? 'gray' : 'orange'}>{b.statuses[r.status]}</Badge> },
                { key: 'manual', header: b.manual, render: (r) => <Manual row={r} /> },
              ]} />
            {rows.length > limit && <div className="border-t border-line p-3 text-center"><Button variant="secondary" onClick={() => setLimit(limit + 100)}>{b.more}</Button></div>}
            {!rows.length && <EmptyState compact title={b.noRows} />}
          </Card>
        </>
      )}
    </div>
  );
}
