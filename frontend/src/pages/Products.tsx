import { useMemo, useState, type ChangeEvent } from 'react';
import { Package, Plus } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { PageMeta, Product, ProductDetail } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { CostModal, CostTimeline } from '@/components/costs';
import { DataTable, type Column } from '@/components/DataTable';
import { DebouncedInput, FilterBar } from '@/components/FilterBar';
import { Money, PctValue, ProfitValue } from '@/components/finance';
import { Drawer, Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, Input, KeyValue, PageHeader, SkeletonRows } from '@/components/ui';
import { t } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { fmt, profitability, profitRowClass } from '@/lib/format';
import { useLowMarginThreshold } from '@/lib/settings';

export default function Products() {
  const { filters } = useGlobalFilters();
  const u = useUrlState();
  const { can, writable } = useAuth();
  const threshold = useLowMarginThreshold();
  const [costFor, setCostFor] = useState<Product | null>(null);
  const [adding, setAdding] = useState(false);
  const sort = { key: u.get('sort', 'net_sales'), dir: u.get('dir', 'desc') as 'asc' | 'desc' };
  const query: Query = { ...filters, page: Number(u.get('page', '1')), per_page: Number(u.get('per_page', '50')), sort: sort.key, dir: sort.dir, missing_cost: u.get('missing_cost') || undefined };
  const q = useApi<{ data: Product[]; meta: PageMeta }>(qk.products.list(query), '/products', query, { placeholderData: (p) => p, retry: false });
  const rows = asList<Product>(q.data);
  const openId = u.get('product');

  const columns: Column<Product>[] = useMemo(() => [
    { key: 'name', header: t.products.cols.name, sortable: true, hideable: false, render: (r) => <span className="block max-w-[280px]"><span className="block truncate font-medium text-ink">{r.name}</span><span className="text-[11px] text-faint">{[r.sku, r.barcode].filter(Boolean).join(' · ')}</span></span> },
    { key: 'brand', header: t.products.cols.brand, render: (r) => r.brand ?? <span className="text-faint">—</span> },
    { key: 'category', header: t.products.cols.category, render: (r) => r.category ?? <span className="text-faint">—</span> },
    { key: 'current_cost', header: t.products.cols.current_cost, align: 'right', sortable: true, render: (r) => r.current_cost == null
      ? (can('costs.manage') && writable ? <Button size="sm" variant="outline" onClick={(e) => { e.stopPropagation(); setCostFor(r); }}>{t.products.setCost}</Button> : <Badge tone="orange">{t.products.noCost}</Badge>)
      : <Money value={r.current_cost} /> },
    { key: 'listings', header: t.products.cols.listings, align: 'right', render: (r) => r.listings?.[0] ? <span><Money value={r.listings[0].list_price} />{r.listings.length > 1 && <span className="text-[11px] text-faint"> +{r.listings.length - 1}</span>}</span> : <span className="text-faint">—</span> },
    { key: 'units_sold', header: t.products.cols.units_sold, align: 'right', render: (r) => fmt.int(r.period?.units_sold) },
    { key: 'net_sales', header: t.products.cols.net_sales, align: 'right', sortable: true, render: (r) => <Money value={r.period?.net_sales} /> },
    { key: 'profit', header: t.products.cols.contribution_profit, align: 'right', sortable: true, render: (r) => <ProfitValue value={r.period?.contribution_profit} margin={r.period?.margin_pct} threshold={threshold} /> },
    { key: 'margin_pct', header: t.products.cols.margin_pct, align: 'right', render: (r) => <PctValue value={r.period?.margin_pct} /> },
  ], [threshold, can, writable]);

  return (
    <div>
      <PageHeader title={t.products.title} subtitle={t.products.subtitle} actions={can('costs.manage') && <Button icon={<Plus className="h-4 w-4" />} disabled={!writable} onClick={() => setAdding(true)}>{t.products.add}</Button>} />
      <FilterBar hide={['product']} />
      <Card className="overflow-hidden">
        <DataTable<Product> caption={t.products.title}
          toolbar={<>
            <DebouncedInput label={t.common.search} placeholder={t.products.searchPlaceholder} value={filters.q ?? ''} onCommit={(v) => u.set({ q: v })} className="w-64" />
            <Checkbox label={t.products.missingOnly} checked={u.get('missing_cost') === '1'} onChange={(v) => u.set({ missing_cost: v ? '1' : null })} />
          </>}
          columns={columns} rows={rows} rowKey={(r) => r.id} sort={sort} onSort={(key, dir) => u.set({ sort: key, dir })}
          meta={q.data?.meta} onPage={(p) => u.set({ page: p }, false)} onPerPage={(n) => u.set({ per_page: n })}
          rowClassName={(r) => r.current_cost == null ? profitRowClass.missing : profitRowClass[profitability(r.period?.contribution_profit, r.period?.margin_pct, threshold)]}
          onRowClick={(r) => u.set({ product: r.id }, false)} />
        {q.isLoading && <SkeletonRows rows={8} />}
        {q.isError && <ErrorState error={q.error} onRetry={() => q.refetch()} />}
        {q.isSuccess && !rows.length && <EmptyState icon={<Package className="h-6 w-6" />} title={t.products.empty} body={t.products.emptyBody} />}
      </Card>
      {openId && <ProductDrawer id={Number(openId)} onClose={() => u.set({ product: null }, false)} onCost={(p) => setCostFor(p)} />}
      {costFor && <CostModal product={costFor} onClose={() => setCostFor(null)} />}
      {adding && <AddProductModal onClose={() => setAdding(false)} />}
    </div>
  );
}

function ProductDrawer({ id, onClose, onCost }: { id: number; onClose: () => void; onCost: (p: Product) => void }) {
  const { can, writable } = useAuth();
  const q = useApi<ProductDetail | { product: ProductDetail }>(qk.products.one(id), `/products/${id}`, undefined, { retry: false });
  const p: ProductDetail | undefined = q.data && 'product' in q.data ? (q.data as { product: ProductDetail }).product : (q.data as ProductDetail | undefined);
  const period = p?.last30 ?? p?.period;
  return (
    <Drawer open onClose={onClose} title={p?.name ?? t.products.detailTitle} subtitle={p && [p.sku, p.barcode, p.brand].filter(Boolean).join(' · ')}
      actions={p && can('costs.manage') && <Button size="sm" disabled={!writable} onClick={() => onCost(p)}>{t.costs.add}</Button>}>
      {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : p && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Card><CardHeader title={t.products.last30} />
            <div className="px-5 pb-4"><KeyValue items={[
              { k: t.products.cols.current_cost, v: <Money value={p.current_cost} /> },
              { k: t.products.cols.units_sold, v: fmt.int(period?.units_sold) },
              { k: t.products.cols.net_sales, v: <Money value={period?.net_sales} /> },
              { k: t.products.cols.contribution_profit, v: <ProfitValue value={period?.contribution_profit} margin={period?.margin_pct} /> },
              { k: t.products.cols.margin_pct, v: <PctValue value={period?.margin_pct} /> },
              { k: t.products.vat, v: <PctValue value={p.vat_pct} /> },
            ]} /></div>
          </Card>
          <Card><CardHeader title={t.products.listingsTitle} />
            <div className="px-5 pb-4">{!p.listings?.length ? <p className="text-sm text-muted">—</p> : <KeyValue items={p.listings.map((l) => ({ k: `${l.marketplace} #${l.store_id}`, v: <Money value={l.list_price} /> }))} />}</div>
          </Card>
          <Card className="lg:col-span-2"><CardHeader title={t.products.costHistory} /><div className="px-5 pb-5"><CostTimeline productId={p.id} /></div></Card>
        </div>
      )}
    </Drawer>
  );
}

function AddProductModal({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const [v, setV] = useState({ sku: '', barcode: '', name: '', brand: '', category: '', vat_pct: '20', is_manufactured: false });
  const m = useApiMutation((b: typeof v) => api.post('/products', b), { invalidate: [qk.products.all], onSuccess: () => { toast.success(t.products.created); onClose(); } });
  const fe = m.error?.fields ?? {};
  const s = (k: keyof typeof v) => (e: ChangeEvent<HTMLInputElement>) => setV((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Modal open onClose={onClose} title={t.products.addTitle}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate(v)}>{t.common.save}</Button></>}>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input wrapClass="sm:col-span-2" label={t.products.name} value={v.name} onChange={s('name')} error={fe.name} required autoFocus />
        <Input label={t.products.sku} value={v.sku} onChange={s('sku')} error={fe.sku} required />
        <Input label={t.products.barcode} value={v.barcode} onChange={s('barcode')} error={fe.barcode} />
        <Input label={t.products.brand} value={v.brand} onChange={s('brand')} error={fe.brand} />
        <Input label={t.products.category} value={v.category} onChange={s('category')} error={fe.category} />
        <Input label={t.products.vat} inputMode="decimal" value={v.vat_pct} onChange={s('vat_pct')} error={fe.vat_pct} />
        <Checkbox className="sm:col-span-2" label={t.products.manufactured} checked={v.is_manufactured} onChange={(x) => setV((y) => ({ ...y, is_manufactured: x }))} />
      </div>
    </Modal>
  );
}
