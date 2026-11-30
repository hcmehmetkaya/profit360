import { useMemo, useState } from 'react';
import { Download, FileSpreadsheet, ShoppingCart } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi } from '@/api/hooks';
import type { OrderRow, OrderTotals, PageMeta } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { DataTable, type Column } from '@/components/DataTable';
import { DebouncedInput, FilterBar } from '@/components/FilterBar';
import { Money, PctValue, ProfitStatusBadge, ProfitValue } from '@/components/finance';
import { useToast } from '@/components/overlay';
import { EmptyState, ErrorState } from '@/components/states';
import { Badge, Button, Card, PageHeader, SkeletonRows } from '@/components/ui';
import { OrderDrawer } from './OrderDrawer';
import { t } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { fmt, profitability, profitRowClass } from '@/lib/format';
import { readPref, useLowMarginThreshold, writePref } from '@/lib/settings';

const HIDDEN_KEY = 'p360.orders.hidden.v2';
/** Sütun sırası: kâr sonucu öne, gider kırılımı arkada. */
const ORDER = ['order_number', 'order_date', 'marketplace', 'items', 'item_count', 'sales_incl_vat', 'net_sales', 'contribution_profit', 'margin_pct', 'profit_status', 'product_cost', 'commission', 'shipping', 'ad_cost', 'other_costs', 'status', 'flags'];

export default function Orders() {
  const { filters } = useGlobalFilters();
  const u = useUrlState();
  const { can } = useAuth();
  const toast = useToast();
  const threshold = useLowMarginThreshold();
  const [hidden, setHidden] = useState<string[]>(() => readPref(HIDDEN_KEY, ['sales_incl_vat', 'item_count', 'flags', 'status']));
  const [exporting, setExporting] = useState<string | null>(null);
  const sort = { key: u.get('sort', 'order_date'), dir: (u.get('dir', 'desc') as 'asc' | 'desc') };
  const query: Query = {
    ...filters, page: Number(u.get('page', '1')), per_page: Number(u.get('per_page', '50')), sort: sort.key, dir: sort.dir,
    status: u.get('status') || undefined, profit_status: u.get('profit_status') || undefined, profitability: u.get('profitability') || undefined,
  };
  const q = useApi<{ data: OrderRow[]; meta: PageMeta & { totals?: OrderTotals } }>(qk.orders.list(query), '/orders', query, { placeholderData: (p) => p, retry: false });
  const rows = asList<OrderRow>(q.data);
  const totals = q.data?.meta?.totals;
  const openId = u.get('order');

  const columns: Column<OrderRow>[] = useMemo(() => ([
    { key: 'order_number', header: t.orders.cols.order_number, sortable: true, hideable: false, render: (r) => <span className="font-medium text-ink">{r.order_number}</span>, footer: t.common.total },
    { key: 'order_date', header: t.orders.cols.order_date, sortable: true, render: (r) => <span className="text-muted">{fmt.dateTime(r.order_date)}</span> },
    { key: 'marketplace', header: t.orders.cols.store_name, render: (r) => <span><span className="text-ink">{r.store_name}</span><span className="block text-[11px] text-faint">{r.marketplace}</span></span> },
    { key: 'status', header: t.orders.cols.status, render: (r) => <Badge tone={/iade|iptal/i.test(r.status_label) ? 'orange' : 'gray'}>{r.status_label || r.status}</Badge> },
    { key: 'items', header: t.orders.cols.items, render: (r) => <span className="block max-w-[220px] truncate text-muted" title={r.items.map((i) => `${i.qty}× ${i.name}`).join('\n')}>{r.items[0] ? `${r.items[0].qty}× ${r.items[0].name}` : '—'}{r.items.length > 1 && <span className="text-faint"> +{r.items.length - 1}</span>}</span> },
    { key: 'item_count', header: t.orders.cols.item_count, align: 'right', render: (r) => fmt.int(r.item_count) },
    { key: 'sales_incl_vat', header: t.orders.cols.sales_incl_vat, align: 'right', sortable: true, render: (r) => <Money value={r.sales_incl_vat} />, footer: <Money value={totals?.sales_incl_vat} /> },
    { key: 'net_sales', header: t.orders.cols.net_sales, align: 'right', sortable: true, render: (r) => <Money value={r.net_sales} />, footer: <Money value={totals?.net_sales} /> },
    { key: 'product_cost', header: t.orders.cols.product_cost, align: 'right', render: (r) => <Money value={r.product_cost} className="text-muted" />, footer: <Money value={totals?.product_cost} /> },
    { key: 'commission', header: t.orders.cols.commission, align: 'right', render: (r) => <Money value={r.commission} className="text-muted" />, footer: <Money value={totals?.commission} /> },
    { key: 'shipping', header: t.orders.cols.shipping, align: 'right', render: (r) => <Money value={r.shipping} className="text-muted" />, footer: <Money value={totals?.shipping} /> },
    { key: 'ad_cost', header: t.orders.cols.ad_cost, align: 'right', render: (r) => <Money value={r.ad_cost} className="text-muted" />, footer: <Money value={totals?.ad_cost} /> },
    { key: 'other_costs', header: t.orders.cols.other_costs, align: 'right', render: (r) => <Money value={r.other_costs} className="text-muted" />, footer: <Money value={totals?.other_costs} /> },
    { key: 'contribution_profit', header: t.orders.cols.contribution_profit, align: 'right', sortable: true, hideable: false, render: (r) => <ProfitValue value={r.contribution_profit} margin={r.margin_pct} threshold={threshold} />, footer: <ProfitValue value={totals?.contribution_profit} margin={totals?.margin_pct} threshold={threshold} /> },
    { key: 'margin_pct', header: t.orders.cols.margin_pct, align: 'right', sortable: true, render: (r) => <PctValue value={r.margin_pct} />, footer: totals?.margin_pct !== undefined ? <PctValue value={totals.margin_pct} /> : null },
    { key: 'profit_status', header: t.orders.cols.profit_status, render: (r) => <ProfitStatusBadge status={r.profit_status} label={r.profit_status_label} /> },
    { key: 'flags', header: t.orders.cols.flags, render: (r) => <span className="flex gap-1">{r.flags.slice(0, 3).map((x) => <Badge key={x} tone={x === 'needs_review' ? 'orange' : 'gray'}>{t.orders.flagsLabel[x] ?? x}</Badge>)}</span> },
  ] as Column<OrderRow>[]).sort((a, b) => ORDER.indexOf(a.key) - ORDER.indexOf(b.key)), [threshold, totals]);

  const doExport = async (format: 'csv' | 'xlsx') => {
    setExporting(format);
    try { await api.download('GET', '/orders/export', { query: { ...query, page: undefined, per_page: undefined, format }, fallbackName: `siparisler.${format}` }); }
    catch (e) { toast.error((e as Error).message); }
    finally { setExporting(null); }
  };

  const sel = 'input h-9 w-auto py-0 text-[13px]';
  return (
    <div>
      <PageHeader title={t.orders.title} subtitle={t.orders.subtitle}
        actions={can('reports.export') && <>
          <Button variant="secondary" size="sm" icon={<Download className="h-3.5 w-3.5" />} loading={exporting === 'csv'} onClick={() => doExport('csv')}>{t.orders.exportCsv}</Button>
          <Button variant="secondary" size="sm" icon={<FileSpreadsheet className="h-3.5 w-3.5" />} loading={exporting === 'xlsx'} onClick={() => doExport('xlsx')}>{t.orders.exportXlsx}</Button>
        </>} />
      <FilterBar />
      <Card className="overflow-hidden">
        <DataTable<OrderRow>
          caption={t.orders.title}
          toolbar={<>
            <DebouncedInput label={t.common.search} placeholder={t.orders.searchPlaceholder} value={filters.q ?? ''} onCommit={(v) => u.set({ q: v })} className="w-56" />
            <select aria-label={t.orders.profitStatus} className={sel} value={u.get('profit_status')} onChange={(e) => u.set({ profit_status: e.target.value })}>
              <option value="">{t.orders.profitStatus}: {t.common.all}</option>
              {Object.entries(t.status.profit).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </select>
            <select aria-label={t.orders.profitability} className={sel} value={u.get('profitability')} onChange={(e) => u.set({ profitability: e.target.value })}>
              <option value="">{t.orders.profitability}: {t.common.all}</option>
              {Object.entries(t.status.profitability).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </select>
          </>}
          columns={columns} rows={rows} rowKey={(r) => r.id} sort={sort} onSort={(key, dir) => u.set({ sort: key, dir })}
          meta={q.data?.meta} onPage={(p) => u.set({ page: p }, false)} onPerPage={(n) => u.set({ per_page: n })}
          rowClassName={(r) => profitRowClass[profitability(r.contribution_profit, r.margin_pct, threshold)]}
          onRowClick={(r) => u.set({ order: r.id }, false)}
          hidden={hidden} onHiddenChange={(h) => { setHidden(h); writePref(HIDDEN_KEY, h); }}
          footerRow={!!totals && rows.length > 0}
        />
        {q.isLoading && <SkeletonRows rows={8} cols={7} />}
        {q.isError && <ErrorState error={q.error} onRetry={() => q.refetch()} />}
        {q.isSuccess && !rows.length && (
          Object.keys(query).some((k) => ['q', 'status', 'profit_status', 'profitability', 'store_id', 'marketplace', 'category', 'brand', 'product_id'].includes(k) && query[k])
            ? <EmptyState compact icon={<ShoppingCart className="h-6 w-6" />} title={t.orders.empty} />
            : <EmptyState icon={<ShoppingCart className="h-6 w-6" />} title={t.orders.emptyAll} body={t.orders.emptyAllBody} />
        )}
      </Card>
      {openId && <OrderDrawer id={Number(openId)} onClose={() => u.set({ order: null }, false)} threshold={threshold} />}
    </div>
  );
}
