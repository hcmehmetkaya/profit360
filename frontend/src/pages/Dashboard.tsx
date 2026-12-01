import type { ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { AlertTriangle, ArrowRight, CheckCircle2, Circle, Database, FlaskConical, Store, Upload, Zap } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Alert, BreakdownRow, DashboardActions, DashboardSummary, Kpis, Me, MonthlyRow, PayoutDay, TimeseriesPoint, TopProduct } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { Donut, IncomeExpenseChart, MonthlyChart, PayoutChart, ProfitBars, SalesProfitChart } from '@/components/charts';
import { FilterBar } from '@/components/FilterBar';
import { DeltaBadge, Money, PctValue, ProfitValue } from '@/components/finance';
import { EmptyState, ErrorState } from '@/components/states';
import { Button, ButtonLink, Card, CardHeader, InfoTip, PageHeader, Progress, Skeleton } from '@/components/ui';
import { ChartSkeleton, KpiSkeleton } from '@/layout/PageSkeleton';
import { t, f } from '@/i18n';
import { useGlobalFilters } from '@/lib/filters';
import { cx, fmt, isoDate } from '@/lib/format';

type K = keyof Kpis;
const PRIMARY: { k: K; inverse?: boolean; pct?: boolean; profit?: boolean }[] = [
  { k: 'net_sales' }, { k: 'contribution_profit', profit: true }, { k: 'operating_profit', profit: true }, { k: 'margin_pct', pct: true },
];
const SECONDARY: { k: K; inverse?: boolean; pct?: boolean; int?: boolean }[] = [
  { k: 'orders', int: true }, { k: 'avg_basket' }, { k: 'profit_per_order' }, { k: 'return_rate_pct', pct: true, inverse: true },
  { k: 'commission', inverse: true }, { k: 'shipping', inverse: true }, { k: 'ad_cost', inverse: true }, { k: 'pending_payouts' },
];

function KpiCard({ label, help, value, delta, accent, size = 'lg' }: { label: string; help?: string; value: ReactNode; delta?: ReactNode; accent?: boolean; size?: 'lg' | 'sm' }) {
  return (
    <div className={cx('card relative overflow-hidden', size === 'lg' ? 'p-4 sm:p-5' : 'p-3.5 sm:p-4')}>
      {accent && <span className="absolute inset-x-0 top-0 h-0.5 bg-gradient-to-r from-accent to-accent/0" aria-hidden />}
      <div className="flex items-center gap-1.5 text-[12.5px] font-medium text-muted">{label}{help && <InfoTip content={help} />}</div>
      <div className={cx('mt-1.5 font-semibold tracking-tight text-ink tabular', size === 'lg' ? 'text-[22px] sm:text-[26px]' : 'text-lg')}>{value}</div>
      <div className="mt-1.5 flex min-h-[20px] items-center gap-2 text-xs text-faint">{delta}</div>
    </div>
  );
}

function ChartCard({ title, subtitle, children, className, action }: { title: string; subtitle?: string; children: ReactNode; className?: string; action?: ReactNode }) {
  return <Card className={className}><CardHeader title={title} subtitle={subtitle} actions={action} /><div className="px-4 pb-4 sm:px-5 sm:pb-5">{children}</div></Card>;
}

function Part<T>({ path, query, part, children, h = 220, empty }: { path: string; query: Query; part: string; children: (d: T) => ReactNode; h?: number; empty?: (d: T) => boolean }) {
  const q = useApi<T>(qk.dashboard.part(part, query), path, query, { retry: false });
  if (q.isLoading) return <ChartSkeleton h={h} />;
  if (q.isError) return <ErrorState error={q.error} onRetry={() => q.refetch()} compact />;
  if (q.data === undefined || empty?.(q.data)) return <p className="py-10 text-center text-sm text-muted">{t.dashboard.charts.noData}</p>;
  return <>{children(q.data)}</>;
}

function OnboardingCard({ data }: { data: DashboardActions['onboarding'] }) {
  if (!data || data.percent >= 100) return null;
  return (
    <Card className="mb-5 overflow-hidden">
      <div className="flex flex-col gap-4 p-5 2xl:flex-row 2xl:items-center">
        <div className="2xl:w-72 shrink-0">
          <div className="flex items-center justify-between"><h2 className="text-[15px] font-semibold">{t.dashboard.onboarding}</h2><span className="text-sm font-semibold text-accent-strong dark:text-accent tabular">%{Math.round(data.percent)}</span></div>
          <p className="mt-0.5 text-xs text-muted">{t.dashboard.onboardingBody}</p>
          <Progress value={data.percent} className="mt-3" />
        </div>
        <ol className="grid flex-1 grid-cols-1 gap-2 sm:grid-cols-5">
          {data.steps.map((s, i) => (
            <li key={s.key}>
              <Link to={s.url?.replace(/^\/app/, '') || '/onboarding'} className={cx('flex h-full items-center gap-2 rounded-lg border px-3 py-2 text-[13px] transition-colors', s.done ? 'border-gain/30 bg-gain-soft/50 text-gain' : 'border-line hover:border-accent/40 hover:bg-subtle')}>
                {s.done ? <CheckCircle2 className="h-4 w-4 shrink-0" /> : <Circle className="h-4 w-4 shrink-0 text-faint" />}
                <span className={cx('leading-tight', !s.done && 'text-ink')}><span className="text-faint">{i + 1}. </span>{s.label}</span>
              </Link>
            </li>
          ))}
        </ol>
        <ButtonLink to="/onboarding" variant="secondary" size="sm" className="shrink-0 self-start 2xl:self-auto">{t.dashboard.continueSetup}<ArrowRight className="h-3.5 w-3.5" /></ButtonLink>
      </div>
    </Card>
  );
}

function ActionsCard({ actions }: { actions: Alert[] }) {
  return (
    <Card>
      <CardHeader title={t.dashboard.actions} icon={<Zap className="h-4 w-4" />} actions={<Link to="/notifications" className="text-xs link">{t.topbar.seeAll}</Link>} />
      {!actions.length ? <p className="px-5 pb-5 text-sm text-muted">{t.dashboard.noActions}</p> : (
        <ul className="divide-y divide-line">
          {actions.slice(0, 6).map((a) => (
            <li key={a.id}>
              <Link to={a.action_url?.replace(/^\/app/, '') || '/notifications'} className="flex gap-3 px-5 py-3 hover:bg-subtle">
                <AlertTriangle className={cx('mt-0.5 h-4 w-4 shrink-0', a.severity === 'critical' ? 'text-loss' : a.severity === 'warning' ? 'text-warn' : 'text-info')} aria-label={t.status.severity[a.severity]} />
                <span className="min-w-0 flex-1"><span className="block text-sm font-medium text-ink">{a.title}</span>{a.body && <span className="mt-0.5 line-clamp-2 block text-xs text-muted">{a.body}</span>}</span>
                <ArrowRight className="mt-0.5 h-4 w-4 shrink-0 text-faint" />
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}

function TopList({ rows, kind }: { rows: TopProduct[]; kind: 'profit' | 'loss' }) {
  if (!rows.length) return <p className="py-8 text-center text-sm text-muted">{kind === 'loss' ? t.dashboard.charts.noLoss : t.dashboard.charts.noData}</p>;
  return (
    <ul className="divide-y divide-line">
      {rows.slice(0, 6).map((r, i) => (
        <li key={r.product_id ?? i} className="flex items-center gap-3 py-2.5">
          <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md bg-subtle text-[11px] font-semibold text-muted tabular">{i + 1}</span>
          <Link to={`/products?product=${r.product_id}`} className="min-w-0 flex-1 hover:underline"><span className="block truncate text-sm text-ink">{r.name}</span><span className="text-xs text-faint">{r.sku} · {fmt.int(r.units_sold)} {t.common.units.toLocaleLowerCase('tr-TR')}</span></Link>
          <div className="text-right"><ProfitValue value={r.contribution_profit} margin={r.margin_pct} className="text-sm" /><div className="text-[11px] text-faint"><PctValue value={r.margin_pct} /></div></div>
        </li>
      ))}
    </ul>
  );
}

export default function Dashboard() {
  const { filters } = useGlobalFilters();
  const { me, setMe } = useAuth();
  const nav = useNavigate();
  const query = filters as Query;
  const summary = useApi<DashboardSummary>(qk.dashboard.part('summary', query), '/dashboard/summary', query, { retry: false });
  const actions = useApi<DashboardActions>(qk.dashboard.part('actions', {}), '/dashboard/actions', undefined, { retry: false });
  const onb = useApi<DashboardActions['onboarding']>(qk.onboarding, '/onboarding', undefined, { retry: false, enabled: actions.isError });
  const demo = useApiMutation(() => api.post<Me>('/demo/start'), { onSuccess: (m) => { setMe(m); nav('/'); } });
  const today = new Date();
  const payQ = { from: isoDate(today), to: isoDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() + 30)) };
  const s = summary.data;
  const noData = s && (s.kpis.orders ?? 0) === 0;
  const kpiLabel = t.dashboard.kpi;
  const onboarding = actions.data?.onboarding ?? onb.data;

  return (
    <div>
      <PageHeader title={<>{t.dashboard.title}{me?.company && <span className="ml-2 text-base font-normal text-faint">· {me.company.name}</span>}</>} subtitle={t.dashboard.subtitle} />
      <FilterBar />
      {onboarding && <OnboardingCard data={onboarding} />}

      {summary.isLoading ? <KpiSkeleton /> : summary.isError ? <Card><ErrorState error={summary.error} onRetry={() => summary.refetch()} /></Card> : s && noData ? (
        <Card className="mb-5">
          <EmptyState icon={<Database className="h-6 w-6" />} title={t.dashboard.emptyTitle} body={t.dashboard.emptyBody}
            actions={<><ButtonLink to="/marketplaces" icon={<Store className="h-4 w-4" />}>{t.dashboard.connectStore}</ButtonLink><ButtonLink to="/costs?tab=import" variant="secondary" icon={<Upload className="h-4 w-4" />}>{t.dashboard.importExcel}</ButtonLink>
              {!me?.company?.is_demo && <Button variant="ghost" icon={<FlaskConical className="h-4 w-4" />} loading={demo.isPending} onClick={() => demo.mutate(undefined)}>{t.dashboard.startDemo}</Button>}</>} />
        </Card>
      ) : s && (
        <>
          <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
            {PRIMARY.map(({ k, pct, profit }) => (
              <KpiCard key={k} label={kpiLabel[k]} help={t.dashboard.kpiHelp[k]} accent={k === 'contribution_profit'}
                value={pct ? <PctValue value={s.kpis[k] as string} /> : profit ? <ProfitValue value={s.kpis[k] as string} margin={s.kpis.margin_pct} className="!font-semibold" /> : <Money value={s.kpis[k] as string} />}
                delta={s.compare && <><DeltaBadge cur={s.kpis[k] as string} prev={s.compare[k] as string} isPct={pct} /><span className="hidden sm:inline">{t.common.previousPeriod}</span></>} />
            ))}
          </div>
          <div className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-8">
            {SECONDARY.map(({ k, pct, int, inverse }) => (
              <KpiCard key={k} size="sm" label={kpiLabel[k]}
                value={pct ? <PctValue value={s.kpis[k] as string} /> : int ? fmt.int(s.kpis[k] as number) : <Money value={s.kpis[k] as string} compact />}
                delta={s.compare && <DeltaBadge cur={s.kpis[k] as string} prev={s.compare[k] as string} isPct={pct} inverse={inverse} />} />
            ))}
          </div>
          <CoverageCard query={query} missingProducts={s.kpis.missing_cost_products ?? 0} />
        </>
      )}

      {s && !noData && <ProfitWaterfall k={s.kpis} />}

      <div className="mt-5 grid grid-cols-1 gap-4 xl:grid-cols-3">
        <ChartCard title={t.dashboard.charts.salesProfit} className="xl:col-span-2">
          <Part<unknown> part="ts" path="/dashboard/timeseries" query={{ ...query, metric: 'sales_profit', granularity: 'day' }} empty={(d) => !asList(d).length} h={260}>
            {(d) => <SalesProfitChart data={asList<TimeseriesPoint>(d)} />}
          </Part>
        </ChartCard>
        {actions.isError ? <Card><CardHeader title={t.dashboard.actions} icon={<Zap className="h-4 w-4" />} /><ErrorState error={actions.error} compact /></Card>
          : actions.isLoading ? <Card className="p-5"><Skeleton className="h-4 w-40" /><Skeleton className="mt-4 h-40" /></Card>
          : <ActionsCard actions={asList<Alert>(actions.data?.actions)} />}
        <ChartCard title={t.dashboard.charts.incomeExpense}>
          <Part<unknown> part="ts" path="/dashboard/timeseries" query={{ ...query, metric: 'sales_profit', granularity: 'week' }} empty={(d) => !asList(d).length}>
            {(d) => <IncomeExpenseChart data={asList<TimeseriesPoint>(d) as unknown as Record<string, unknown>[]} />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.marketplace}>
          <Part<unknown> part="bd-mp" path="/dashboard/breakdown" query={{ ...query, by: 'marketplace' }} empty={(d) => !asList(d).length}>
            {(d) => <ProfitBars data={asList<BreakdownRow>(d)} />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.costDist}>
          <Part<unknown> part="bd-cost" path="/dashboard/breakdown" query={{ ...query, by: 'cost_type' }} empty={(d) => !asList(d).length}>
            {(d) => <Donut data={asList<BreakdownRow>(d).map((r) => ({ label: r.label, value: (r.amount ?? r.net_sales) as string | null }))} />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.topProfit}>
          <Part<unknown> part="top-p" path="/dashboard/top-products" query={{ ...query, type: 'profit', limit: 10 }}>
            {(d) => <TopList rows={asList<TopProduct>(d)} kind="profit" />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.topLoss}>
          <Part<unknown> part="top-l" path="/dashboard/top-products" query={{ ...query, type: 'loss', limit: 10 }}>
            {(d) => <TopList rows={asList<TopProduct>(d)} kind="loss" />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.payouts} action={<Link to="/settlements" className="text-xs link">{t.nav.settlements}</Link>}>
          <Part<unknown> part="pay" path="/dashboard/payout-calendar" query={payQ} empty={(d) => !asList(d).length}>
            {(d) => <PayoutChart data={asList<PayoutDay>(d)} />}
          </Part>
        </ChartCard>
        <ChartCard title={t.dashboard.charts.monthly} className="xl:col-span-3">
          <Part<unknown> part="monthly" path="/dashboard/monthly" query={{ store_id: query.store_id, marketplace: query.marketplace }} empty={(d) => !asList(d).length}>
            {(d) => <MonthlyChart data={asList<MonthlyRow>(d)} />}
          </Part>
        </ChartCard>
      </div>
    </div>
  );
}

type Coverage = { level: 'good' | 'warning' | 'critical' | 'none'; coverage_pct: string | null;
  sales: { total: string; calculable: string; excluded: string; missing_cost: string; unmatched_product: string; missing_rule: string };
  orders: { total: number; finalized: number; reconciled: number; estimated: number; incomplete: number }; missing_cost_products: number;
  unmatched_finance: { count: number; amount: string; sale_amount: string }; actions: { key: string; label: string; url: string }[] };

/** Veri kapsama: satışın ne kadarı kâr hesabına girebiliyor, geri kalanı neden giremiyor (V0.8.2). */
function CoverageCard({ query }: { query: Query; missingProducts: number }) {
  const w = t.dashboard.coverage;
  const q = useApi<Coverage>(qk.dashboard.part('coverage', query), '/dashboard/coverage', query, { retry: false });
  const c = q.data;
  if (!c || c.level === 'none') return null;
  const tot = Number(c.sales.total) || 1;
  const seg = (v: string) => `${Math.max(0, (Number(v) / tot) * 100)}%`;
  const tone = c.level === 'good' ? 'border-gain/25 bg-gain-soft/40' : c.level === 'warning' ? 'border-warn/30 bg-warn-soft/40' : 'border-loss/35 bg-loss-soft/40';
  const head = c.level === 'good' ? 'text-gain' : c.level === 'warning' ? 'text-warn' : 'text-loss';
  const pct = Number(c.coverage_pct).toLocaleString('tr-TR', { maximumFractionDigits: 1 });
  return (
    <div className={cx('mt-3 rounded-xl border p-4', tone)} role="note">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
        {c.level === 'good' ? <CheckCircle2 className={cx('h-4 w-4', head)} /> : <AlertTriangle className={cx('h-4 w-4', head)} />}
        <span className={cx('text-[13.5px] font-semibold', head)}>{f(w.title, { p: pct })}</span>
        {c.level !== 'good' && <span className="text-[13px] text-ink/80">{c.level === 'critical' ? f(w.critical, { p: pct }) : w.warning}</span>}
      </div>
      <div className="mt-3 flex h-2.5 overflow-hidden rounded-full bg-subtle" aria-hidden>
        <span className="bg-gain" style={{ width: seg(c.sales.calculable) }} />
        <span className="bg-warn" style={{ width: seg(c.sales.missing_cost) }} />
        <span className="bg-loss/70" style={{ width: seg(c.sales.unmatched_product) }} />
        <span className="bg-info/70" style={{ width: seg(c.sales.missing_rule) }} />
      </div>
      <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-[12.5px] sm:grid-cols-3 lg:grid-cols-6">
        {([['total', w.total, c.sales.total, ''], ['calculable', w.calculable, c.sales.calculable, 'bg-gain'], ['missing_cost', f(w.missingCost, { n: fmt.int(c.missing_cost_products) }), c.sales.missing_cost, 'bg-warn'],
          ['unmatched_product', w.unmatchedProduct, c.sales.unmatched_product, 'bg-loss/70'], ['missing_rule', w.missingRule, c.sales.missing_rule, 'bg-info/70']] as const).map(([k, label, v, dot]) => (
          <div key={k}><dt className="flex items-center gap-1.5 text-muted">{dot && <span className={cx('h-2 w-2 rounded-full', dot)} />}{label}</dt><dd className="font-semibold tabular text-ink"><Money value={v} /></dd></div>
        ))}
        <div><dt className="text-muted">{w.orders}</dt><dd className="text-ink tabular"><span className="font-semibold">{fmt.int(c.orders.finalized)}</span> {w.finalized} · <span className="font-semibold">{fmt.int(c.orders.estimated)}</span> {w.estimated} · <span className="font-semibold">{fmt.int(c.orders.incomplete)}</span> {w.incomplete}</dd></div>
      </dl>
      {c.unmatched_finance.count > 0 && <p className="mt-2 text-[12.5px] text-ink/80">{f(w.unmatched, { n: fmt.int(c.unmatched_finance.count), a: fmt.money(c.unmatched_finance.amount) })}</p>}
      {c.actions.length > 0 && (
        <div className="mt-3 flex flex-wrap gap-2">
          {c.actions.map((a) => <Link key={a.key} to={a.url.replace(/^\/app/, '')} className="inline-flex items-center gap-1 rounded-lg border border-line bg-surface px-2.5 py-1 text-[12.5px] font-medium text-ink hover:bg-subtle">{a.label}<ArrowRight className="h-3 w-3" /></Link>)}
        </div>
      )}
    </div>
  );
}

/** Satıştan kâra şelale: her adım bir önceki tutardan düşer; toplam satırları tam çubuk. Tutarlar özet uçtan, hesap yapılmaz yalnız farklar alınır. */
function ProfitWaterfall({ k }: { k: Kpis }) {
  const w = t.dashboard.waterfall;
  const n = (v: unknown) => (v === null || v === undefined || v === '' ? null : Number(v));
  const sales = n(k.sales_incl_vat), net = n(k.net_sales), cnet = n(k.complete_net_sales) ?? net;
  if (sales === null || net === null || cnet === null || sales <= 0) return null;
  type Step = { label: string; value: number; kind: 'total' | 'minus'; tone?: 'profit'; base?: 'calc' };
  const steps: Step[] = [{ label: w.sales, value: sales, kind: 'total' }, { label: w.vat, value: sales - net, kind: 'minus' }, { label: w.net, value: net, kind: 'total' }];
  const partial = net - cnet > 0.004;
  if (partial) steps.push({ label: w.incomplete, value: net - cnet, kind: 'minus' }, { label: w.netComplete, value: cnet, kind: 'total' });
  (['product_cost', 'commission', 'shipping', 'service_fee', 'packaging', 'return_cost', 'ad_cost', 'other_direct'] as const).forEach((c) => {
    const v = n(k[c]); if (v) steps.push({ label: w[c], value: v, kind: 'minus', base: 'calc' });
  });
  const contrib = n(k.contribution_profit);
  if (contrib !== null) steps.push({ label: w.contribution, value: contrib, kind: 'total', tone: 'profit', base: 'calc' });
  const opex = n(k.operating_expenses), un = n(k.unallocated_ad_cost), op = n(k.operating_profit);
  if (op !== null && contrib !== null) {
    if (opex) steps.push({ label: w.opex, value: opex, kind: 'minus', base: 'calc' });
    if (un) steps.push({ label: w.unallocated, value: un, kind: 'minus', base: 'calc' });
    steps.push({ label: w.operating, value: op, kind: 'total', tone: 'profit', base: 'calc' });
  }
  // ölçek: en düşük ara seviye (zarar varsa eksi) ile satış arası — eksi kısım da görünsün
  let lv = 0, lo = 0;
  for (const st of steps) { lv = st.kind === 'total' ? st.value : lv - st.value; lo = Math.min(lo, lv); }
  const span = sales - lo;
  let level = 0;
  const pos = (v: number) => `${Math.max(0, Math.min(100, ((v - lo) / span) * 100))}%`;
  return (
    <Card className="mt-5">
      <CardHeader title={w.title} subtitle={w.subtitle} />
      <ol className="space-y-1.5 px-4 pb-5 sm:px-5">
        {steps.map((st, i) => {
          let left: number, right: number;
          if (st.kind === 'total') { left = Math.min(0, st.value); right = Math.max(0, st.value); level = st.value; }
          else { right = level; left = level - st.value; level = left; }
          const neg = st.kind === 'total' && st.value < 0;
          const bar = st.kind === 'minus' ? 'bg-loss/70' : st.tone === 'profit' ? (neg ? 'bg-loss' : 'bg-gain') : 'bg-navy-600 dark:bg-navy-400';
          return (
            <li key={i} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 text-[13px] sm:grid-cols-[16rem_1fr_9rem]">
              <span className={cx('truncate', st.kind === 'total' ? 'font-semibold text-ink' : 'text-muted')} title={st.label}>{st.label}</span>
              <span className="relative order-last col-span-2 h-3 rounded bg-subtle sm:order-none sm:col-span-1 sm:h-5" aria-hidden>
                {lo < 0 && <span className="absolute inset-y-0 w-px bg-faint/60" style={{ left: pos(0) }} />}
                <span className={cx('absolute inset-y-0 rounded', bar)} style={{ left: pos(left), width: `calc(${pos(right)} - ${pos(left)})`, minWidth: 2 }} />
              </span>
              <span className={cx('text-right tabular', st.kind === 'total' ? 'font-semibold' : 'text-muted', neg && 'text-loss')}>
                {st.kind === 'minus' && '−'}<Money value={String(Math.abs(st.value))} />
                <span className="block text-[10.5px] font-normal text-faint">{(() => { const calc = st.base === 'calc' && partial; const b = calc ? cnet : sales;
                  return f(calc ? w.ofCalc : w.ofSales, { p: (b ? (st.value / b) * 100 : 0).toLocaleString('tr-TR', { maximumFractionDigits: 1 }) }); })()}</span>
              </span>
            </li>
          );
        })}
      </ol>
    </Card>
  );
}
