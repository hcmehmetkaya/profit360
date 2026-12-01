import { useMemo, useState } from 'react';
import { CheckCircle2, ListPlus, Percent } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { MissingCostRow, PageMeta, Product } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { CostModal, parseTr } from '@/components/costs';
import { DataTable, type Column } from '@/components/DataTable';
import { DebouncedInput } from '@/components/FilterBar';
import { ImportHistory, ImportWizard } from '@/components/ImportWizard';
import { Money } from '@/components/finance';
import { Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, Input, PageHeader, SkeletonRows, Tabs, Textarea } from '@/components/ui';
import { t, f } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { fmt } from '@/lib/format';

type Tab = 'missing' | 'products' | 'changes' | 'import';

export default function Costs() {
  const u = useUrlState();
  const tab = (u.get('tab', 'missing') as Tab);
  const { can, writable } = useAuth();
  const [bulk, setBulk] = useState(false);
  const [pct, setPct] = useState<Set<string | number> | null>(null);
  const [selected, setSelected] = useState<Set<string | number>>(new Set());
  return (
    <div>
      <PageHeader title={t.costs.title} subtitle={t.costs.subtitle}
        actions={can('costs.manage') && <>
          <Button variant="secondary" icon={<ListPlus className="h-4 w-4" />} disabled={!writable} onClick={() => setBulk(true)}>{t.costs.bulk}</Button>
          <Button variant="secondary" icon={<Percent className="h-4 w-4" />} disabled={!writable} onClick={() => setPct(selected)}>{t.costs.percent}</Button>
        </>} />
      <Tabs<Tab> className="mb-5" value={tab} onChange={(v) => u.set({ tab: v })}
        tabs={[{ value: 'missing', label: t.costs.tabs.missing }, { value: 'products', label: t.costs.tabs.products }, { value: 'changes', label: t.costs.tabs.changes }, { value: 'import', label: t.costs.tabs.import, hidden: !can('imports.manage') }]} />
      {tab === 'missing' && <MissingTab />}
      {tab === 'products' && <ProductCostsTab selected={selected} onSelected={setSelected} />}
      {tab === 'changes' && <ChangesTab />}
      {tab === 'import' && (
        <div className="grid gap-4 xl:grid-cols-3">
          <Card className="p-5 xl:col-span-2"><ImportWizard defaultKind="costs" /></Card>
          <Card><CardHeader title={t.imports.history} /><ImportHistory /></Card>
        </div>
      )}
      {bulk && <BulkModal onClose={() => setBulk(false)} />}
      {pct && <PercentModal ids={[...pct].map(Number)} onClose={() => setPct(null)} />}
    </div>
  );
}

function MissingTab() {
  const { can, writable } = useAuth();
  const [costFor, setCostFor] = useState<MissingCostRow | null>(null);
  const q = useApi<unknown>(qk.costs.missing({}), '/costs/missing', undefined, { retry: false });
  // API satırı: product_id + affected_net_sales → ekran alanları id + affected_sales
  const rows = asList<MissingCostRow & { product_id?: number; affected_net_sales?: string | null }>(q.data, 'products')
    .map((r) => ({ ...r, id: r.product_id ?? r.id, affected_sales: r.affected_sales ?? r.affected_net_sales ?? null }) as MissingCostRow);
  return (
    <Card className="overflow-hidden">
      <CardHeader title={t.costs.missingTitle} subtitle={t.costs.missingBody}
        actions={rows.length > 0 && <a className="btn btn-secondary inline-flex h-8 items-center gap-1.5 rounded-lg border border-line px-3 text-[13px] font-medium hover:bg-subtle" href="/api/v1/costs/missing/template?format=xlsx" download>{t.costs.missingTemplate}</a>} />
      {rows.length > 0 && <p className="mx-5 mb-3 rounded-lg bg-info-soft px-3 py-2 text-[12.5px] text-info">{t.costs.missingTemplateHint}</p>}
      {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? (
        <EmptyState icon={<CheckCircle2 className="h-6 w-6" />} title={t.costs.missingNone} compact />
      ) : (
        <DataTable<MissingCostRow> rows={rows} rowKey={(r) => r.id} columns={[
          { key: 'name', header: t.products.cols.name, render: (r) => <span><span className="block font-medium text-ink">{r.name}</span><span className="text-[11px] text-faint">{[r.sku, r.barcode].filter(Boolean).join(' · ')}</span></span> },
          { key: 'affected_orders', header: t.costs.affectedOrders, align: 'right', render: (r) => fmt.int(r.affected_orders) },
          { key: 'affected_sales', header: t.costs.affectedSales, align: 'right', render: (r) => <Money value={r.affected_sales} /> },
          { key: 'a', header: '', align: 'right', render: (r) => can('costs.manage') && <Button size="sm" disabled={!writable} onClick={() => setCostFor(r)}>{t.costs.add}</Button> },
        ]} />
      )}
      {costFor && <CostModal product={{ id: costFor.id, name: costFor.name, current_cost: null }} onClose={() => setCostFor(null)} />}
    </Card>
  );
}

function ProductCostsTab({ selected, onSelected }: { selected: Set<string | number>; onSelected: (s: Set<string | number>) => void }) {
  const u = useUrlState();
  const { filters } = useGlobalFilters();
  const { can, writable } = useAuth();
  const [costFor, setCostFor] = useState<Product | null>(null);
  const query: Query = { q: filters.q, page: Number(u.get('page', '1')), per_page: 50, sort: u.get('sort', 'name'), dir: u.get('dir', 'asc') };
  const q = useApi<{ data: Product[]; meta: PageMeta }>(qk.products.list({ ...query, _v: 'costs' }), '/products', query, { placeholderData: (p) => p, retry: false });
  const rows = asList<Product>(q.data);
  const cols: Column<Product>[] = useMemo(() => [
    { key: 'name', header: t.products.cols.name, sortable: true, render: (r) => <span><span className="block max-w-[300px] truncate font-medium text-ink">{r.name}</span><span className="text-[11px] text-faint">{[r.sku, r.barcode].filter(Boolean).join(' · ')}</span></span> },
    { key: 'current_cost', header: t.products.cols.current_cost, align: 'right', sortable: true, render: (r) => r.current_cost == null ? <Badge tone="orange">{t.products.noCost}</Badge> : <Money value={r.current_cost} /> },
    { key: 'cost_updated_at', header: t.common.date, render: (r) => <span className="text-muted">{fmt.date(r.cost_updated_at)}</span> },
    { key: 'a', header: '', align: 'right', render: (r) => can('costs.manage') && <Button size="sm" variant="secondary" disabled={!writable} onClick={(e) => { e.stopPropagation(); setCostFor(r); }}>{t.costs.add}</Button> },
  ], [can, writable]);
  return (
    <Card className="overflow-hidden">
      <DataTable<Product> rows={rows} rowKey={(r) => r.id} columns={cols} meta={q.data?.meta} onPage={(p) => u.set({ page: p }, false)}
        sort={{ key: query.sort as string, dir: query.dir as 'asc' | 'desc' }} onSort={(k, d) => u.set({ sort: k, dir: d })}
        selectable={can('costs.manage') ? { selected, onChange: onSelected } : undefined}
        toolbar={<><DebouncedInput label={t.common.search} placeholder={t.products.searchPlaceholder} value={filters.q ?? ''} onCommit={(v) => u.set({ q: v })} className="w-64" />{selected.size > 0 && <Badge tone="accent">{f(t.costs.selected, { n: selected.size })}</Badge>}</>} />
      {q.isLoading && <SkeletonRows />}
      {q.isError && <ErrorState error={q.error} onRetry={() => q.refetch()} />}
      {costFor && <CostModal product={costFor} onClose={() => setCostFor(null)} />}
    </Card>
  );
}

function ChangesTab() {
  const { filters } = useGlobalFilters();
  const q = useApi<unknown>(qk.costs.changes(filters), '/costs/changes', filters, { retry: false });
  const rows = asList<Record<string, unknown>>(q.data);
  return (
    <Card className="overflow-hidden">
      {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? <EmptyState compact title={t.costs.changesEmpty} /> : (
        <DataTable<Record<string, unknown>> rows={rows} rowKey={(r) => String(r.id ?? `${r.product_id}-${r.valid_from}`)} columns={[
          { key: 'name', header: t.products.cols.name, render: (r) => <span><span className="block font-medium text-ink">{String(r.name ?? r.product_name ?? '')}</span><span className="text-[11px] text-faint">{String(r.sku ?? '')}</span></span> },
          { key: 'valid_from', header: t.costs.validFrom, render: (r) => fmt.date(r.valid_from as string) },
          { key: 'old', header: t.costs.oldCost, align: 'right', render: (r) => <Money value={(r.old_total ?? r.previous_total) as string | null} /> },
          { key: 'new', header: t.costs.newCost, align: 'right', render: (r) => <Money value={(r.new_total ?? r.total) as string | null} /> },
          { key: 'chg', header: t.costs.change, align: 'right', render: (r) => r.change_pct != null ? <span className={Number(r.change_pct) > 0 ? 'text-loss' : 'text-gain'}>{fmt.pct(r.change_pct as string)}</span> : '—' },
          { key: 'reason', header: t.common.reason, render: (r) => <span className="text-muted">{String(r.reason ?? '—')}{r.is_correction ? <Badge tone="orange" className="ml-1">{t.costs.correction}</Badge> : null}</span> },
        ]} />
      )}
    </Card>
  );
}

function BulkModal({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const [text, setText] = useState('');
  const [validFrom, setValidFrom] = useState('');
  const [reason, setReason] = useState('');
  const items = text.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [code, val] = l.split(/[;\t]/).map((x) => x.trim()); return { code, total: val }; }).filter((x) => x.code && x.total && parseTr(x.total) !== null);
  const m = useApiMutation((b: unknown) => api.post<{ updated?: number }>('/costs/bulk', b), {
    invalidate: [qk.products.all, qk.costs.all, qk.orders.all, qk.dashboard.all],
    onSuccess: (r) => { toast.success(f(t.costs.bulkDone, { n: r?.updated ?? items.length })); onClose(); },
  });
  return (
    <Modal open onClose={onClose} title={t.costs.bulkTitle} size="lg"
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button disabled={!items.length} loading={m.isPending} onClick={() => m.mutate({ items: items.map((i) => (/^\d{8,14}$/.test(i.code) ? { barcode: i.code, total: i.total } : { sku: i.code, total: i.total })), valid_from: validFrom || undefined, reason: reason || undefined })}>{t.common.save} ({items.length})</Button></>}>
      <div className="space-y-4">
        <FormError error={m.error} />
        <Textarea label={t.costs.bulkHelp} rows={8} className="font-mono text-xs" placeholder={t.costs.bulkPh} value={text} onChange={(e) => setText(e.target.value)} />
        <div className="grid gap-4 sm:grid-cols-2">
          <Input type="date" label={t.costs.validFrom} value={validFrom} onChange={(e) => setValidFrom(e.target.value)} help={t.costs.validFromHelp} />
          <Input label={t.costs.reason} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t.costs.reasonPh} error={m.error?.fields.reason} />
        </div>
      </div>
    </Modal>
  );
}

function PercentModal({ ids, onClose }: { ids: number[]; onClose: () => void }) {
  const toast = useToast();
  const { filters } = useGlobalFilters();
  const [pct, setPct] = useState('');
  const [reason, setReason] = useState('');
  const [all, setAll] = useState(ids.length === 0);
  const m = useApiMutation((b: unknown) => api.post<{ updated?: number }>('/costs/percent', b), {
    invalidate: [qk.products.all, qk.costs.all, qk.orders.all, qk.dashboard.all],
    onSuccess: (r) => { toast.success(f(t.costs.bulkDone, { n: r?.updated ?? ids.length })); onClose(); },
  });
  return (
    <Modal open onClose={onClose} title={t.costs.percentTitle}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button disabled={!pct || reason.trim().length < 3} loading={m.isPending} onClick={() => m.mutate({ ...(all ? { filters } : { product_ids: ids }), change_pct: pct.replace(',', '.'), reason })}>{t.common.apply}</Button></>}>
      <div className="space-y-4">
        <p className="text-sm text-muted">{t.costs.percentHelp}</p>
        <FormError error={m.error} />
        {ids.length > 0 ? <Checkbox label={t.costs.applyAll} checked={all} onChange={setAll} /> : <Badge tone="orange">{t.costs.applyAll}</Badge>}
        {!all && <Badge tone="accent">{f(t.costs.selected, { n: ids.length })}</Badge>}
        <Input label={t.costs.changePct} inputMode="decimal" placeholder="7,5" value={pct} onChange={(e) => setPct(e.target.value)} error={m.error?.fields.change_pct} />
        <Input label={t.costs.reason} required value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t.costs.reasonPh} error={m.error?.fields.reason} />
      </div>
    </Modal>
  );
}
