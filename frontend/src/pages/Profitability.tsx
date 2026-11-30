import { asList, type Query } from '@/api/client';
import { qk, useApi } from '@/api/hooks';
import type { BreakdownRow, Product } from '@/api/types';
import { ProfitBars } from '@/components/charts';
import { DataTable } from '@/components/DataTable';
import { FilterBar } from '@/components/FilterBar';
import { Money, PctValue, ProfitabilityDot, ProfitValue } from '@/components/finance';
import { EmptyState, ErrorState } from '@/components/states';
import { Card, CardHeader, PageHeader, Tabs } from '@/components/ui';
import { ChartSkeleton } from '@/layout/PageSkeleton';
import { t } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { fmt, num, profitability, profitRowClass } from '@/lib/format';
import { useLowMarginThreshold } from '@/lib/settings';

type By = 'marketplace' | 'store' | 'category' | 'brand' | 'product';

export default function Profitability() {
  const { filters } = useGlobalFilters();
  const u = useUrlState();
  const by = u.get('by', 'marketplace') as By;
  const threshold = useLowMarginThreshold();
  const isProduct = by === 'product';
  const query: Query = isProduct ? { ...filters, sort: 'profit', dir: 'desc', per_page: 100 } : { ...filters, by };
  const q = useApi<unknown>(isProduct ? qk.products.list(query) : qk.dashboard.part('bd-' + by, query), isProduct ? '/products' : '/dashboard/breakdown', query, { retry: false });
  const rows: BreakdownRow[] = isProduct
    ? asList<Product>(q.data).map((p) => ({ key: String(p.id), label: p.name, net_sales: p.period?.net_sales ?? null, contribution_profit: p.period?.contribution_profit ?? null, margin_pct: p.period?.margin_pct ?? null, units_sold: p.period?.units_sold }))
    : asList<BreakdownRow>(q.data);
  const totalProfit = rows.reduce((s, r) => s + Math.max(0, num(r.contribution_profit) ?? 0), 0);
  const sorted = [...rows].sort((a, b) => (num(b.contribution_profit) ?? -Infinity) - (num(a.contribution_profit) ?? -Infinity));
  return (
    <div>
      <PageHeader title={t.profitability.title} subtitle={t.profitability.subtitle} />
      <FilterBar />
      <Tabs<By> className="mb-5" value={by} onChange={(v) => u.set({ by: v })} tabs={(['marketplace', 'store', 'category', 'brand', 'product'] as By[]).map((v) => ({ value: v, label: t.profitability.by[v] }))} />
      {q.isError ? <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card> : (
        <div className="grid gap-4 xl:grid-cols-5">
          <Card className="xl:col-span-2">
            <CardHeader title={`${t.profitability.by[by]} · ${t.dashboard.charts.profit}`} />
            <div className="px-4 pb-4">{q.isLoading ? <ChartSkeleton h={300} /> : !rows.length ? <EmptyState compact title={t.profitability.empty} /> : <ProfitBars data={[...sorted.slice(0, 8), ...sorted.slice(8).slice(-4)]} threshold={threshold} />}</div>
          </Card>
          <Card className="overflow-hidden xl:col-span-3">
            {q.isLoading ? <ChartSkeleton h={300} /> : rows.length > 0 && (
              <DataTable<BreakdownRow> rows={sorted} rowKey={(r) => r.key}
                rowClassName={(r) => profitRowClass[profitability(r.contribution_profit, r.margin_pct, threshold)]}
                columns={[
                  { key: 'label', header: t.profitability.by[by], render: (r) => <span className="flex items-center gap-2"><ProfitabilityDot kind={profitability(r.contribution_profit, r.margin_pct, threshold)} /><span className="max-w-[260px] truncate font-medium text-ink">{r.label}</span></span> },
                  { key: 'net_sales', header: t.orders.cols.net_sales, align: 'right', render: (r) => <Money value={r.net_sales} /> },
                  { key: 'contribution_profit', header: t.orders.cols.contribution_profit, align: 'right', render: (r) => <ProfitValue value={r.contribution_profit} margin={r.margin_pct} threshold={threshold} /> },
                  { key: 'margin_pct', header: t.orders.cols.margin_pct, align: 'right', render: (r) => <PctValue value={r.margin_pct} /> },
                  { key: 'share', header: t.profitability.share, align: 'right', render: (r) => { const p = num(r.contribution_profit); return p !== null && p > 0 && totalProfit ? <span className="text-muted">%{fmt.int(Math.round((p / totalProfit) * 100))}</span> : <span className="text-faint">—</span>; } },
                ]} />
            )}
          </Card>
        </div>
      )}
    </div>
  );
}
