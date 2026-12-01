import { useState } from 'react';
import { CheckCircle2, SearchCheck } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { PageMeta, Payout, PayoutDay, SettlementSummary, SettlementTx } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { PayoutChart } from '@/components/charts';
import { DataTable } from '@/components/DataTable';
import { FilterBar } from '@/components/FilterBar';
import { Money } from '@/components/finance';
import { Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError, LockedFeature } from '@/components/states';
import { Badge, Button, Card, CardHeader, PageHeader, Select, SkeletonRows, Tabs, Textarea } from '@/components/ui';
import { KpiSkeleton } from '@/layout/PageSkeleton';
import { OrderDrawer } from './OrderDrawer';
import { useLowMarginThreshold } from '@/lib/settings';
import { t } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { cx, fmt, isoDate, num } from '@/lib/format';

type Tab = 'summary' | 'calendar' | 'payouts' | 'transactions' | 'review' | 'desi';

export default function Settlements() {
  const { hasFeature } = useAuth();
  const u = useUrlState();
  const tab = u.get('tab', 'summary') as Tab;
  const review = useApi<unknown>(qk.settlements.part('review', {}), hasFeature('settlements') ? '/settlements/review' : null, undefined, { retry: false });
  const reviewCount = asList(review.data).length;
  if (!hasFeature('settlements')) return <div><PageHeader title={t.settlements.title} subtitle={t.settlements.subtitle} /><Card><LockedFeature feature="settlements" /></Card></div>;
  return (
    <div>
      <PageHeader title={t.settlements.title} subtitle={t.settlements.subtitle} />
      <FilterBar hide={['category', 'brand', 'product']} />
      <Tabs<Tab> className="mb-5" value={tab} onChange={(v) => u.set({ tab: v })} tabs={[
        { value: 'summary', label: t.settlements.tabs.summary }, { value: 'calendar', label: t.settlements.tabs.calendar }, { value: 'payouts', label: t.settlements.tabs.payouts },
        { value: 'transactions', label: t.settlements.tabs.transactions }, { value: 'desi', label: t.settlements.tabs.desi }, { value: 'review', label: t.settlements.tabs.review, badge: reviewCount > 0 && <span className="rounded-full bg-warn-soft px-1.5 text-[11px] font-semibold text-warn">{reviewCount}</span> },
      ]} />
      {tab === 'summary' && <Summary />}
      {tab === 'calendar' && <Calendar />}
      {tab === 'payouts' && <Payouts />}
      {tab === 'transactions' && <Transactions />}
      {tab === 'review' && <Review />}
      {tab === 'desi' && <DesiCheck />}
    </div>
  );
}

function Summary() {
  const { filters } = useGlobalFilters();
  const q = useApi<SettlementSummary>(qk.settlements.part('summary', filters), '/settlements/summary', filters as Query, { retry: false });
  if (q.isLoading) return <KpiSkeleton />;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const s = q.data!;
  const diff = num(s.difference_total);
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {([['expected_total', t.settlements.expected], ['received_total', t.settlements.received], ['overdue_total', t.settlements.overdue], ['difference_total', t.settlements.difference]] as const).map(([k, label]) => (
          <div key={k} className="card p-4"><div className="text-xs text-muted">{label}</div><div className={cx('mt-1 text-xl font-semibold tabular', k === 'overdue_total' && num(s[k]) ? 'text-warn' : k === 'difference_total' && diff ? 'text-loss' : '')}><Money value={s[k]} /></div></div>
        ))}
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card><CardHeader title={t.settlements.upcoming} />
          {!asList(s.upcoming).length ? <p className="px-5 pb-5 text-sm text-muted">{t.dashboard.charts.noData}</p> : <ul className="divide-y divide-line border-t border-line">{s.upcoming.slice(0, 10).map((x) => <li key={x.date} className="flex justify-between px-5 py-2.5 text-sm"><span className="text-muted">{fmt.date(x.date)}</span><Money value={x.amount} className="font-medium" /></li>)}</ul>}
        </Card>
        <Card className="overflow-hidden"><CardHeader title={t.settlements.byStore} />
          <DataTable rows={asList<SettlementSummary['by_store'][number]>(s.by_store)} rowKey={(r) => r.store_id} columns={[
            { key: 'store_name', header: t.common.store, render: (r) => r.store_name },
            { key: 'expected', header: t.settlements.expected, align: 'right', render: (r) => <Money value={r.expected} /> },
            { key: 'received', header: t.settlements.received, align: 'right', render: (r) => <Money value={r.received} /> },
            { key: 'difference', header: t.settlements.difference, align: 'right', render: (r) => <Money value={r.difference ?? null} className={num(r.difference ?? null) ? 'text-loss' : ''} /> },
          ]} />
        </Card>
      </div>
    </div>
  );
}

function Calendar() {
  const today = new Date();
  const q0 = { from: isoDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 7)), to: isoDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() + 45)) };
  const q = useApi<unknown>(qk.dashboard.part('pay-cal', q0), '/dashboard/payout-calendar', q0, { retry: false });
  const rows = asList<PayoutDay>(q.data);
  return (
    <Card>
      <CardHeader title={t.settlements.tabs.calendar} subtitle={`${fmt.date(q0.from)} – ${fmt.date(q0.to)}`} />
      <div className="px-5 pb-5">
        {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} compact /> : !rows.length ? <p className="py-8 text-center text-sm text-muted">{t.dashboard.charts.noData}</p> : (
          <>
            <PayoutChart data={rows} height={260} />
            <div className="mt-5 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
              {rows.filter((r) => num(r.expected) || num(r.received)).map((r) => (
                <div key={r.date} className={cx('rounded-lg border p-2.5 text-xs', r.date === isoDate(today) ? 'border-accent' : 'border-line')}>
                  <div className="font-semibold text-ink">{fmt.dateShort(r.date)}</div>
                  <div className="mt-1 text-muted">{t.settlements.expected}: <Money value={r.expected} /></div>
                  <div className="text-muted">{t.settlements.received}: <Money value={r.received} /></div>
                </div>
              ))}
            </div>
          </>
        )}
      </div>
    </Card>
  );
}

function Payouts() {
  const { filters } = useGlobalFilters();
  const q = useApi<unknown>(qk.settlements.part('payouts', filters), '/settlements/payouts', filters as Query, { retry: false });
  const rows = asList<Payout>(q.data);
  return (
    <Card className="overflow-hidden">
      {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? <EmptyState compact title={t.settlements.payoutsEmpty} /> : (
        <DataTable<Payout> rows={rows} rowKey={(r) => r.id} rowClassName={(r) => r.status === 'matched' ? 'hover:bg-subtle' : 'bg-warn-soft/40 hover:bg-warn-soft/70'} columns={[
          { key: 'payout_date', header: t.settlements.payoutDate, render: (r) => fmt.date(r.payout_date) },
          { key: 'store', header: t.common.store, render: (r) => r.store_name ?? `#${r.store_id}` },
          { key: 'reference', header: t.settlements.reference, render: (r) => <span className="font-mono text-xs text-muted">{r.reference ?? '—'}</span> },
          { key: 'expected', header: t.settlements.expected, align: 'right', render: (r) => <Money value={r.expected} /> },
          { key: 'received', header: t.settlements.received, align: 'right', render: (r) => <Money value={r.received} /> },
          { key: 'difference', header: t.settlements.difference, align: 'right', render: (r) => <Money value={r.difference} className={num(r.difference) ? 'font-semibold text-loss' : ''} /> },
          { key: 'status', header: t.common.status, render: (r) => <Badge tone={r.status === 'matched' ? 'green' : r.status === 'difference' ? 'orange' : 'gray'}>{t.status.payout[r.status] ?? r.status}</Badge> },
        ]} />
      )}
    </Card>
  );
}

function Transactions() {
  const { filters } = useGlobalFilters();
  const u = useUrlState();
  const query: Query = { ...filters, is_paid: u.get('is_paid') || undefined, needs_review: u.get('needs_review') || undefined, type: u.get('type') || undefined, page: Number(u.get('page', '1')), per_page: 50 };
  const q = useApi<{ data: SettlementTx[]; meta: PageMeta }>(qk.settlements.part('tx', query), '/settlements/transactions', query, { retry: false, placeholderData: (p) => p });
  const rows = asList<SettlementTx>(q.data);
  const sel = 'input h-9 w-auto py-0 text-[13px]';
  return (
    <Card className="overflow-hidden">
      <DataTable<SettlementTx> rows={rows} rowKey={(r) => r.id} meta={q.data?.meta} onPage={(p) => u.set({ page: p }, false)}
        toolbar={<>
          <select aria-label={t.settlements.paidFilter} className={sel} value={u.get('is_paid')} onChange={(e) => u.set({ is_paid: e.target.value })}>
            <option value="">{t.settlements.paidFilter}: {t.common.all}</option><option value="1">{t.settlements.paid}</option><option value="0">{t.settlements.unpaid}</option>
          </select>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="accent-[rgb(var(--accent))]" checked={u.get('needs_review') === '1'} onChange={(e) => u.set({ needs_review: e.target.checked ? '1' : null })} />{t.settlements.reviewFilter}</label>
        </>}
        rowClassName={(r) => (r.needs_review ? 'bg-warn-soft/40 hover:bg-warn-soft/70' : 'hover:bg-subtle')}
        columns={[
          { key: 'tx_date', header: t.common.date, render: (r) => fmt.date(r.tx_date) },
          { key: 'type', header: t.common.type, render: (r) => <span><span className="text-ink">{r.type_label}</span>{r.raw_type && <span className="block font-mono text-[10px] text-faint">{r.raw_type}</span>}</span> },
          { key: 'order', header: t.settlements.order, render: (r) => r.order_number ?? '—' },
          { key: 'description', header: t.common.description, render: (r) => <span className="block max-w-[260px] truncate text-muted">{r.description ?? '—'}</span> },
          { key: 'due', header: t.settlements.dueDate, render: (r) => fmt.date(r.due_date) },
          { key: 'amount', header: t.common.amount, align: 'right', render: (r) => <Money value={r.amount} signed className={num(r.amount) !== null && Number(r.amount) < 0 ? 'text-loss' : 'text-gain'} /> },
          { key: 'paid', header: t.common.status, render: (r) => <span className="flex gap-1"><Badge tone={r.is_paid ? 'green' : 'gray'}>{r.is_paid ? t.settlements.paid : t.settlements.unpaid}</Badge>{r.needs_review && <Badge tone="orange">{t.settlements.reviewFilter}</Badge>}</span> },
        ]} />
      {q.isLoading && <SkeletonRows />}
      {q.isError && <ErrorState error={q.error} onRetry={() => q.refetch()} />}
      {q.isSuccess && !rows.length && <EmptyState compact title={t.settlements.txEmpty} />}
    </Card>
  );
}

function Review() {
  const { can, writable } = useAuth();
  const q = useApi<unknown>(qk.settlements.part('review', {}), '/settlements/review', undefined, { retry: false });
  const rows = asList<SettlementTx>(q.data);
  const [sel, setSel] = useState<SettlementTx | null>(null);
  return (
    <Card className="overflow-hidden">
      <CardHeader title={t.settlements.reviewTitle} subtitle={t.settlements.reviewHelp} icon={<SearchCheck className="h-4 w-4" />} />
      {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? <EmptyState compact icon={<CheckCircle2 className="h-6 w-6" />} title={t.settlements.reviewEmpty} /> : (
        <ul className="divide-y divide-line border-t border-line">
          {rows.map((r) => (
            <li key={r.id} className="flex flex-wrap items-center gap-3 px-5 py-3">
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2"><Badge tone="orange">{t.settlements.reviewTitle}</Badge><span className="text-sm font-medium text-ink">{r.type_label}</span>{r.raw_type && <span className="font-mono text-[11px] text-faint">{r.raw_type}</span>}</div>
                <p className="mt-1 text-xs text-muted">{r.description ?? '—'} · {fmt.date(r.tx_date)}{r.store_name && ` · ${r.store_name}`}{r.order_number && ` · ${r.order_number}`}</p>
              </div>
              <Money value={r.amount} className="font-semibold text-loss" />
              {can('settlements.view') && <Button size="sm" variant="secondary" disabled={!writable} onClick={() => setSel(r)}>{t.settlements.resolve}</Button>}
            </li>
          ))}
        </ul>
      )}
      {sel && <ResolveModal tx={sel} onClose={() => setSel(null)} />}
    </Card>
  );
}

function ResolveModal({ tx, onClose }: { tx: SettlementTx; onClose: () => void }) {
  const toast = useToast();
  const [resolution, setResolution] = useState('explained');
  const [note, setNote] = useState('');
  const m = useApiMutation((b: unknown) => api.post(`/settlements/transactions/${tx.id}/review`, b), { invalidate: [qk.settlements.all], onSuccess: () => { toast.success(t.settlements.resolved); onClose(); } });
  return (
    <Modal open onClose={onClose} title={t.settlements.resolve} description={`${tx.type_label} · ${fmt.money(tx.amount)}`}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ resolution, note })}>{t.common.save}</Button></>}>
      <div className="space-y-4">
        <FormError error={m.error} />
        <Select label={t.common.status} value={resolution} onChange={(e) => setResolution(e.target.value)} options={Object.entries(t.settlements.resolutions).map(([value, label]) => ({ value, label }))} />
        <Textarea label={t.common.note} value={note} onChange={(e) => setNote(e.target.value)} error={m.error?.fields.note} />
      </div>
    </Modal>
  );
}

type DesiRow = { tx_id: number; order_id: number; order_number: string; order_date: string; invoice: string; products: string; cargo_provider: string | null; band_label: string;
  order_desi: number; billed_desi: number; billed: string; expected: string | null; expected_basis: 'learned' | 'tariff' | null; expected_note: string | null; excess: string | null };
type DesiProduct = { product_id: number; sku: string | null; name: string; count: number; excess: string; most_common: string };
type DesiResult = { summary: { checked: number; higher: number; lower: number; excess_total: string; without_reference: number; truncated: boolean }; data: DesiRow[]; products: DesiProduct[]; notes: string[] };

function DesiCheck() {
  const { filters } = useGlobalFilters();
  const [open, setOpen] = useState<number | null>(null);
  const threshold = useLowMarginThreshold();
  const q = useApi<DesiResult>(qk.settlements.part('desi', filters), '/settlements/desi-check', filters as Query, { retry: false });
  if (q.isLoading) return <KpiSkeleton />;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const r = q.data!;
  const d = t.settlements.desi;
  const s = r.summary;
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div className="card p-4"><div className="text-xs text-muted">{d.checked}</div><div className="mt-1 text-xl font-semibold tabular">{fmt.int(s.checked)}</div></div>
        <div className="card p-4"><div className="text-xs text-muted">{d.higher}</div><div className={cx('mt-1 text-xl font-semibold tabular', s.higher ? 'text-warn' : '')}>{fmt.int(s.higher)}</div>
          <div className="mt-0.5 text-[11px] text-faint">{s.checked ? `%${((s.higher / s.checked) * 100).toLocaleString('tr-TR', { maximumFractionDigits: 1 })}` : ''}</div></div>
        <div className="card p-4"><div className="text-xs text-muted">{d.excess} <Badge tone="blue">{t.status.basis?.estimated ?? 'Tahmini'}</Badge></div><div className={cx('mt-1 text-xl font-semibold tabular', num(s.excess_total) ? 'text-loss' : '')}><Money value={s.excess_total} /></div></div>
        <div className="card p-4"><div className="text-xs text-muted">{d.lower}</div><div className="mt-1 text-xl font-semibold tabular">{fmt.int(s.lower)}</div></div>
      </div>
      <Card className="p-4 text-[13px] text-muted"><ul className="list-disc space-y-1 pl-5">{r.notes.map((n) => <li key={n}>{n}</li>)}</ul>
        {s.truncated && <p className="mt-2 text-warn">{d.truncated}</p>}</Card>
      {!r.data.length ? <Card><EmptyState compact icon={<CheckCircle2 className="h-6 w-6" />} title={d.empty} /></Card> : (
        <>
          {r.products.length > 0 && (
            <Card className="overflow-hidden"><CardHeader title={d.byProduct} subtitle={d.byProductHelp} />
              <DataTable<DesiProduct> rows={r.products.slice(0, 20)} rowKey={(x) => x.product_id} columns={[
                { key: 'name', header: t.common.product, render: (x) => <span><span className="text-ink">{x.name}</span>{x.sku && <span className="block font-mono text-[10px] text-faint">{x.sku}</span>}</span> },
                { key: 'count', header: d.count, align: 'right', render: (x) => fmt.int(x.count) },
                { key: 'most_common', header: d.mostCommon, render: (x) => <span className="font-mono text-xs">{x.most_common} desi</span> },
                { key: 'excess', header: d.excess, align: 'right', render: (x) => <Money value={x.excess} className={num(x.excess) ? 'font-semibold text-loss' : ''} /> },
              ]} />
            </Card>
          )}
          <Card className="overflow-hidden"><CardHeader title={d.shipments} subtitle={d.shipmentsHelp} />
            <DataTable<DesiRow> rows={r.data} rowKey={(x) => x.tx_id} rowClassName={(x) => num(x.excess) ? 'bg-loss-soft/30 hover:bg-loss-soft/50 cursor-pointer' : 'hover:bg-subtle cursor-pointer'} onRowClick={(x) => setOpen(x.order_id)} columns={[
              { key: 'order', header: t.settlements.order, render: (x) => <span><span className="text-ink">{x.order_number}</span><span className="block text-[11px] text-faint">{fmt.date(x.order_date)}</span></span> },
              { key: 'products', header: t.common.product, render: (x) => <span className="block max-w-[240px] truncate text-muted" title={x.products}>{x.products || '—'}</span> },
              { key: 'band', header: d.band, render: (x) => <span className="text-xs text-muted">{x.band_label}</span> },
              { key: 'desi', header: d.desi, align: 'center', render: (x) => <span className="font-mono text-xs"><span className="text-ink">{x.order_desi}</span> → <span className="font-semibold text-warn">{x.billed_desi}</span></span> },
              { key: 'billed', header: d.billed, align: 'right', render: (x) => <Money value={x.billed} /> },
              { key: 'expected', header: d.expected, align: 'right', render: (x) => <span title={x.expected_note ?? undefined}><Money value={x.expected} />{x.expected_basis === 'tariff' && <span className="block text-[10px] text-faint">{d.tariff}</span>}</span> },
              { key: 'excess', header: d.excess, align: 'right', render: (x) => <Money value={x.excess} className={num(x.excess) ? 'font-semibold text-loss' : 'text-faint'} /> },
              { key: 'invoice', header: d.invoice, render: (x) => <span className="font-mono text-[11px] text-faint">{x.invoice}</span> },
            ]} />
          </Card>
        </>
      )}
      {open && <OrderDrawer id={open} onClose={() => setOpen(null)} threshold={threshold} />}
    </div>
  );
}
