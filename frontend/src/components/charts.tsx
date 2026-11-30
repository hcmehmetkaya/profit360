import type { ReactElement, ReactNode } from 'react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, ComposedChart, Line, LineChart, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis, ReferenceLine } from 'recharts';
import { useTheme } from '@/lib/theme';
import { fmt, num } from '@/lib/format';
import { t } from '@/i18n';

/** Kategorik palet — sabit sıra, döngü yok. scripts/validate_palette.js ile açık (#FFFFFF) ve koyu (#0F172A) yüzeyde doğrulandı. */
const CAT_LIGHT = ['#059669', '#2563EB', '#D97706', '#9333EA', '#DB2777', '#0891B2'];
const CAT_DARK = ['#10B981', '#3B82F6', '#D97706', '#8B5CF6', '#EC4899', '#0891B2'];
export const OTHER_COLOR = '#8C95A5';

export function usePalette() {
  const { dark } = useTheme();
  return {
    cat: dark ? CAT_DARK : CAT_LIGHT,
    profit: dark ? '#10B981' : '#059669',
    sales: dark ? '#3B82F6' : '#2563EB',
    cost: dark ? '#64748B' : '#94A3B8',
    loss: dark ? '#F87171' : '#DC2626',
    warn: dark ? '#FBB040' : '#D97706',
    grid: dark ? '#212D44' : '#E4E7EC',
    axis: dark ? '#9AA6BA' : '#545E70',
    surface: dark ? '#0F172A' : '#FFFFFF',
  };
}

interface TipPayload { name?: string; value?: number | string; color?: string; dataKey?: string | number; payload?: Record<string, unknown> }
function ChartTip({ active, payload, label, labelFmt, valueFmt }: { active?: boolean; payload?: TipPayload[]; label?: string | number; labelFmt?: (l: string) => string; valueFmt?: (v: number | null) => string }) {
  if (!active || !payload?.length) return null;
  return (
    <div className="rounded-lg border border-line bg-surface px-3 py-2 text-xs shadow-pop">
      {label !== undefined && <div className="mb-1 font-semibold text-ink">{labelFmt ? labelFmt(String(label)) : label}</div>}
      {payload.map((p, i) => (
        <div key={i} className="flex items-center justify-between gap-4 py-0.5">
          <span className="flex items-center gap-1.5 text-muted"><span className="h-2 w-2 rounded-full" style={{ background: p.color }} />{p.name}</span>
          <span className="font-medium text-ink tabular">{valueFmt ? valueFmt(num(p.value as string)) : fmt.money(p.value as string)}</span>
        </div>
      ))}
    </div>
  );
}

export function Legend({ items }: { items: { label: string; color: string; dashed?: boolean }[] }) {
  return (
    <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted" aria-label="Açıklama">
      {items.map((i) => (
        <li key={i.label} className="flex items-center gap-1.5">
          <span className={i.dashed ? 'h-0 w-3 border-t-2 border-dashed' : 'h-2.5 w-2.5 rounded-sm'} style={i.dashed ? { borderColor: i.color } : { background: i.color }} />{i.label}
        </li>
      ))}
    </ul>
  );
}

function toNum<T extends Record<string, unknown>>(rows: T[], keys: string[]): Record<string, unknown>[] {
  return rows.map((r) => { const o: Record<string, unknown> = { ...r }; keys.forEach((k) => { o[k] = num(r[k] as string); }); return o; });
}

const axisProps = (c: ReturnType<typeof usePalette>) => ({ tick: { fill: c.axis, fontSize: 11 }, tickLine: false, axisLine: false });

/** Günlük satış (alan) + katkı kârı (çizgi): aynı birim (TL), tek eksen. */
export function SalesProfitChart({ data, height = 260 }: { data: { date: string; net_sales: string | null; contribution_profit: string | null; costs?: string | null }[]; height?: number }) {
  const c = usePalette();
  const d = toNum(data, ['net_sales', 'contribution_profit', 'costs']);
  return (
    <div>
      <Legend items={[{ label: t.dashboard.charts.sales, color: c.sales }, { label: t.dashboard.charts.profit, color: c.profit }]} />
      <div style={{ height }} className="mt-2">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={d} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <defs>
              <linearGradient id="gSales" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor={c.sales} stopOpacity={0.22} /><stop offset="100%" stopColor={c.sales} stopOpacity={0} /></linearGradient>
            </defs>
            <CartesianGrid vertical={false} strokeDasharray="0" />
            <XAxis dataKey="date" {...axisProps(c)} tickFormatter={(v: string) => fmt.dateShort(v)} minTickGap={24} />
            <YAxis {...axisProps(c)} tickFormatter={fmt.axisMoney} width={52} />
            <ReferenceLine y={0} stroke={c.axis} strokeOpacity={0.4} />
            <Tooltip content={<ChartTip labelFmt={fmt.date} />} />
            <Area type="monotone" dataKey="net_sales" name={t.dashboard.charts.sales} stroke={c.sales} strokeWidth={2} fill="url(#gSales)" dot={false} activeDot={{ r: 4, strokeWidth: 2, stroke: c.surface }} />
            <Line type="monotone" dataKey="contribution_profit" name={t.dashboard.charts.profit} stroke={c.profit} strokeWidth={2} dot={false} activeDot={{ r: 4, strokeWidth: 2, stroke: c.surface }} />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

/** Gelir / gider sütunları. */
export function IncomeExpenseChart({ data, xKey = 'date', height = 240, xFmt = fmt.dateShort }: { data: Record<string, unknown>[]; xKey?: string; height?: number; xFmt?: (v: string) => string }) {
  const c = usePalette();
  const d = toNum(data, ['net_sales', 'costs']);
  return (
    <div>
      <Legend items={[{ label: t.dashboard.charts.income, color: c.sales }, { label: t.dashboard.charts.expense, color: c.cost }]} />
      <div style={{ height }} className="mt-2">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={d} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barGap={2}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey={xKey} {...axisProps(c)} tickFormatter={xFmt} minTickGap={16} />
            <YAxis {...axisProps(c)} tickFormatter={fmt.axisMoney} width={52} />
            <Tooltip content={<ChartTip labelFmt={xFmt} />} cursor={{ fill: c.grid, opacity: 0.4 }} />
            <Bar dataKey="net_sales" name={t.dashboard.charts.income} fill={c.sales} radius={[4, 4, 0, 0]} maxBarSize={18} />
            <Bar dataKey="costs" name={t.dashboard.charts.expense} fill={c.cost} radius={[4, 4, 0, 0]} maxBarSize={18} />
          </BarChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

/** Yatay çubuk: kategori başına kâr; renk = kârlılık durumu (ikon/etiket tabloda da var). */
export function ProfitBars({ data, height, threshold = 10 }: { data: { label: string; contribution_profit: string | null; margin_pct?: string | null; net_sales?: string | null }[]; height?: number; threshold?: number }) {
  const c = usePalette();
  const d = toNum(data, ['contribution_profit', 'net_sales', 'margin_pct']);
  const h = height ?? Math.max(160, d.length * 38 + 30);
  return (
    <div style={{ height: h }}>
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={d} layout="vertical" margin={{ top: 4, right: 16, bottom: 0, left: 0 }}>
          <CartesianGrid horizontal={false} />
          <XAxis type="number" {...axisProps(c)} tickFormatter={fmt.axisMoney} />
          <YAxis type="category" dataKey="label" {...axisProps(c)} width={110} tickFormatter={(v: string) => (v.length > 16 ? v.slice(0, 15) + '…' : v)} />
          <ReferenceLine x={0} stroke={c.axis} strokeOpacity={0.5} />
          <Tooltip content={<ChartTip />} cursor={{ fill: c.grid, opacity: 0.4 }} />
          <Bar dataKey="contribution_profit" name={t.dashboard.charts.profit} radius={4} maxBarSize={22}>
            {d.map((r, i) => {
              const p = r.contribution_profit as number | null, m = r.margin_pct as number | null;
              return <Cell key={i} fill={p === null ? c.cost : p < 0 ? c.loss : m !== null && m < threshold ? c.warn : c.profit} />;
            })}
          </Bar>
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

/** Gider dağılımı: halka + yanında değerli açıklama (renk tek başına kimlik taşımaz). */
export function Donut({ data, height = 180 }: { data: { label: string; value: string | null }[]; height?: number }) {
  const c = usePalette();
  const rows = data.map((r) => ({ label: r.label, value: Math.abs(num(r.value) ?? 0) })).filter((r) => r.value > 0).sort((a, b) => b.value - a.value);
  const top = rows.slice(0, 5);
  const rest = rows.slice(5).reduce((s, r) => s + r.value, 0);
  const d = rest > 0 ? [...top, { label: 'Diğer', value: rest }] : top;
  const total = d.reduce((s, r) => s + r.value, 0);
  const color = (i: number, l: string) => (l === 'Diğer' ? OTHER_COLOR : c.cat[i % c.cat.length]);
  return (
    <div className="flex flex-col items-center gap-4">
      <div style={{ height, width: height }} className="shrink-0">
        <ResponsiveContainer width="100%" height="100%">
          <PieChart>
            <Pie data={d} dataKey="value" nameKey="label" innerRadius="62%" outerRadius="100%" paddingAngle={1.5} stroke={c.surface} strokeWidth={2}>
              {d.map((r, i) => <Cell key={r.label} fill={color(i, r.label)} />)}
            </Pie>
            <Tooltip content={<ChartTip />} />
          </PieChart>
        </ResponsiveContainer>
      </div>
      <ul className="grid w-full grid-cols-1 gap-x-6 gap-y-1.5 text-[13px] sm:grid-cols-2">
        {d.map((r, i) => (
          <li key={r.label} className="flex items-center justify-between gap-3">
            <span className="flex min-w-0 items-center gap-2 text-muted"><span className="h-2.5 w-2.5 shrink-0 rounded-sm" style={{ background: color(i, r.label) }} /><span className="truncate">{r.label}</span></span>
            <span className="shrink-0 tabular text-ink">{fmt.moneyCompact(r.value)} <span className="text-faint text-xs">{total ? `%${Math.round((r.value / total) * 100)}` : ''}</span></span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Aylık performans: net satış sütunu + kâr çizgisi (aynı TL ekseni). */
export function MonthlyChart({ data, height = 240 }: { data: { month: string; net_sales: string | null; contribution_profit: string | null }[]; height?: number }) {
  const c = usePalette();
  const d = toNum(data, ['net_sales', 'contribution_profit']);
  return (
    <div>
      <Legend items={[{ label: t.dashboard.charts.sales, color: c.sales }, { label: t.dashboard.charts.profit, color: c.profit }]} />
      <div style={{ height }} className="mt-2">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={d} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="month" {...axisProps(c)} tickFormatter={fmt.month} />
            <YAxis {...axisProps(c)} tickFormatter={fmt.axisMoney} width={52} />
            <Tooltip content={<ChartTip labelFmt={fmt.month} />} cursor={{ fill: c.grid, opacity: 0.4 }} />
            <Bar dataKey="net_sales" name={t.dashboard.charts.sales} fill={c.sales} fillOpacity={0.85} radius={[4, 4, 0, 0]} maxBarSize={28} />
            <Line type="monotone" dataKey="contribution_profit" name={t.dashboard.charts.profit} stroke={c.profit} strokeWidth={2} dot={{ r: 3, fill: c.profit, stroke: c.surface, strokeWidth: 2 }} />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

/** Hakediş takvimi: gün başına beklenen / alınan. */
export function PayoutChart({ data, height = 220 }: { data: { date: string; expected: string | null; received: string | null }[]; height?: number }) {
  const c = usePalette();
  const d = toNum(data, ['expected', 'received']);
  return (
    <div>
      <Legend items={[{ label: t.dashboard.charts.expected, color: c.cost }, { label: t.dashboard.charts.received, color: c.profit }]} />
      <div style={{ height }} className="mt-2">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={d} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barGap={2}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="date" {...axisProps(c)} tickFormatter={fmt.dateShort} minTickGap={16} />
            <YAxis {...axisProps(c)} tickFormatter={fmt.axisMoney} width={52} />
            <Tooltip content={<ChartTip labelFmt={fmt.date} />} cursor={{ fill: c.grid, opacity: 0.4 }} />
            <Bar dataKey="expected" name={t.dashboard.charts.expected} fill={c.cost} radius={[4, 4, 0, 0]} maxBarSize={16} />
            <Bar dataKey="received" name={t.dashboard.charts.received} fill={c.profit} radius={[4, 4, 0, 0]} maxBarSize={16} />
          </BarChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

/** Rapor Merkezi için genel grafik: rapor tanımındaki chart {type,x,y}. */
export function GenericChart({ type, data, x, y, labels, height = 280, xIsDate }: { type: string; data: Record<string, unknown>[]; x: string; y: string[]; labels: Record<string, string>; height?: number; xIsDate?: boolean }) {
  const c = usePalette();
  const d = toNum(data, y);
  const xf = (v: string) => (xIsDate ? (v.length === 7 ? fmt.month(v) : fmt.dateShort(v)) : String(v).length > 14 ? String(v).slice(0, 13) + '…' : String(v));
  const series = y.slice(0, 6);
  if (type === 'pie' || type === 'donut') return <Donut data={data.map((r) => ({ label: String(r[x]), value: r[y[0]] as string }))} height={height - 40} />;
  const common = (
    <>
      <CartesianGrid vertical={false} />
      <XAxis dataKey={x} {...axisProps(c)} tickFormatter={xf} minTickGap={12} />
      <YAxis {...axisProps(c)} tickFormatter={fmt.axisMoney} width={52} />
      <Tooltip content={<ChartTip labelFmt={xIsDate ? fmt.date : undefined} />} cursor={{ fill: c.grid, opacity: 0.4 }} />
    </>
  );
  let chart: ReactNode;
  if (type === 'line') chart = <LineChart data={d}>{common}{series.map((k, i) => <Line key={k} dataKey={k} name={labels[k] ?? k} stroke={c.cat[i]} strokeWidth={2} dot={false} />)}</LineChart>;
  else if (type === 'area') chart = <AreaChart data={d}>{common}{series.map((k, i) => <Area key={k} dataKey={k} name={labels[k] ?? k} stroke={c.cat[i]} fill={c.cat[i]} fillOpacity={0.12} strokeWidth={2} />)}</AreaChart>;
  else chart = <BarChart data={d} barGap={2}>{common}{series.map((k, i) => <Bar key={k} dataKey={k} name={labels[k] ?? k} fill={c.cat[i]} radius={[4, 4, 0, 0]} maxBarSize={24} />)}</BarChart>;
  return (
    <div>
      {series.length > 1 && <Legend items={series.map((k, i) => ({ label: labels[k] ?? k, color: c.cat[i] }))} />}
      <div style={{ height }} className="mt-2"><ResponsiveContainer width="100%" height="100%">{chart as ReactElement}</ResponsiveContainer></div>
    </div>
  );
}
