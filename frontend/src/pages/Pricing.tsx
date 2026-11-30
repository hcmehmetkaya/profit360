import { useState, type FormEvent } from 'react';
import { Calculator, Sparkles } from 'lucide-react';
import { api, asList } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { PriceEval, PricingDefaults, PricingQuote, PricingQuoteInput, SimulationResult, SimulationRow } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { useGlobalFilters, useUrlState } from '@/lib/filters';
import { Money, PctValue, ProfitValue } from '@/components/finance';
import { EmptyState, ErrorState, FormError, LockedFeature } from '@/components/states';
import { Button, Card, CardHeader, Input, KeyValue, PageHeader, Segmented, Select, Tabs } from '@/components/ui';
import { DataTable } from '@/components/DataTable';
import { t } from '@/i18n';
import { cx } from '@/lib/format';

type Tab = 'calc' | 'sim';

export default function Pricing() {
  const { hasFeature } = useAuth();
  const u = useUrlState();
  const tab = u.get('tab', 'calc') as Tab;
  if (!hasFeature('pricing')) return <div><PageHeader title={t.pricing.title} subtitle={t.pricing.subtitle} /><Card><LockedFeature feature="pricing" /></Card></div>;
  return (
    <div>
      <PageHeader title={t.pricing.title} subtitle={t.pricing.subtitle} />
      <Tabs<Tab> className="mb-5" value={tab} onChange={(v) => u.set({ tab: v })} tabs={[{ value: 'calc', label: t.pricing.tabs.calc }, { value: 'sim', label: t.pricing.tabs.sim }]} />
      {tab === 'calc' ? <Calc /> : <Simulation />}
    </div>
  );
}

const EMPTY: PricingQuoteInput = { unit_cost: '', commission_pct: '', shipping: '', service_fee: '', packaging: '', ad_cost: '', vat_pct: '20', target_margin_pct: '20', min_margin_pct: '10', current_price: '', campaign_discount_pct: '', rounding: '90' };

function Calc() {
  const [v, setV] = useState<PricingQuoteInput>(EMPTY);
  const [pid, setPid] = useState('');
  const quote = useApiMutation((b: PricingQuoteInput) => api.post<PricingQuote>('/pricing/quote', b));
  const defaults = useApiMutation((id: number) => api.get<PricingDefaults>(`/pricing/defaults/${id}`), {
    onSuccess: (d) => setV((x) => ({ ...x, unit_cost: d.unit_cost ?? '', commission_pct: d.commission_pct ?? '', shipping: d.shipping ?? '', current_price: d.current_price ?? '', vat_pct: d.vat_pct ?? x.vat_pct, service_fee: d.service_fee ?? x.service_fee, packaging: d.packaging ?? x.packaging })),
  });
  const set = (k: keyof PricingQuoteInput) => (e: { target: { value: string } }) => setV((x) => ({ ...x, [k]: e.target.value }));
  const fe = quote.error?.fields ?? {};
  const submit = (e: FormEvent) => {
    e.preventDefault();
    const body = Object.fromEntries(Object.entries(v).filter(([, x]) => x !== '' && x !== undefined)) as PricingQuoteInput;
    quote.mutate({ ...body, product_id: pid ? Number(pid) : undefined });
  };
  const r = quote.data;
  return (
    <div className="grid gap-4 xl:grid-cols-5">
      <Card className="xl:col-span-2">
        <form onSubmit={submit} className="p-5" noValidate>
          <div className="mb-5 flex items-end gap-2">
            <Input wrapClass="flex-1" label={t.pricing.product} placeholder={t.pricing.productPh} inputMode="numeric" value={pid} onChange={(e) => setPid(e.target.value)} />
            <Button variant="secondary" disabled={!pid} loading={defaults.isPending} onClick={() => defaults.mutate(Number(pid))}>{t.pricing.prefill}</Button>
          </div>
          {defaults.error && <div className="mb-4"><FormError error={defaults.error} /></div>}
          <FormError error={quote.error} />
          <div className="grid grid-cols-2 gap-3">
            <Input label={t.pricing.unitCost} inputMode="decimal" value={v.unit_cost} onChange={set('unit_cost')} error={fe.unit_cost} required />
            <Input label={t.pricing.commission} inputMode="decimal" value={v.commission_pct} onChange={set('commission_pct')} error={fe.commission_pct} required />
            <Input label={t.pricing.shipping} inputMode="decimal" value={v.shipping} onChange={set('shipping')} error={fe.shipping} required />
            <Input label={t.pricing.serviceFee} inputMode="decimal" value={v.service_fee} onChange={set('service_fee')} error={fe.service_fee} />
            <Input label={t.pricing.packaging} inputMode="decimal" value={v.packaging} onChange={set('packaging')} error={fe.packaging} />
            <Input label={t.pricing.adCost} inputMode="decimal" value={v.ad_cost} onChange={set('ad_cost')} error={fe.ad_cost} />
            <Input label={t.pricing.vat} inputMode="decimal" value={v.vat_pct} onChange={set('vat_pct')} error={fe.vat_pct} />
            <Input label={t.pricing.currentPrice} inputMode="decimal" value={v.current_price} onChange={set('current_price')} error={fe.current_price} />
            <Input label={t.pricing.targetMargin} inputMode="decimal" value={v.target_margin_pct} onChange={set('target_margin_pct')} error={fe.target_margin_pct} required />
            <Input label={t.pricing.minMargin} inputMode="decimal" value={v.min_margin_pct} onChange={set('min_margin_pct')} error={fe.min_margin_pct} />
            <Input label={t.pricing.campaign} inputMode="decimal" value={v.campaign_discount_pct} onChange={set('campaign_discount_pct')} error={fe.campaign_discount_pct} />
            <Select label={t.pricing.rounding} value={v.rounding} onChange={set('rounding')} options={Object.entries(t.pricing.roundings).map(([value, label]) => ({ value, label }))} />
          </div>
          <Button type="submit" className="mt-5 w-full" icon={<Calculator className="h-4 w-4" />} loading={quote.isPending}>{t.pricing.calculate}</Button>
        </form>
      </Card>
      <div className="space-y-4 xl:col-span-3">
        {!r ? <Card><EmptyState icon={<Sparkles className="h-6 w-6" />} title={t.pricing.resultEmpty} /></Card> : (
          <>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
              {([['break_even_price', t.pricing.breakEven], ['min_price', t.pricing.minPrice], ['target_price', t.pricing.targetPrice], ['recommended_price', t.pricing.recommended]] as const).map(([k, label]) => (
                <div key={k} className={cx('card p-4', k === 'recommended_price' && 'ring-2 ring-accent/40')}>
                  <div className="text-xs text-muted">{label}</div>
                  <div className={cx('mt-1 text-xl font-semibold tabular', k === 'recommended_price' && 'text-accent-strong dark:text-accent')}><Money value={r[k]} /></div>
                </div>
              ))}
            </div>
            {r.recommended && <EvalCard title={t.pricing.breakdown} e={r.recommended} />}
            <div className="grid gap-4 lg:grid-cols-2">
              {r.current && <EvalCard title={t.pricing.currentPrice} e={r.current} compact />}
              {r.campaign && <EvalCard title={t.pricing.campaign} e={r.campaign} compact />}
              {r.without_ads && <EvalCard title={t.pricing.withoutAds} e={r.without_ads} compact />}
              {r.comparison && (
                <Card><CardHeader title={t.pricing.vsCurrent} /><div className="px-5 pb-4"><KeyValue items={[{ k: t.pricing.priceDelta, v: <Money value={r.comparison.price_delta} signed /> }, { k: t.pricing.profitDelta, v: <ProfitValue value={r.comparison.profit_per_unit_delta} /> }]} /></div></Card>
              )}
            </div>
            {asList<string>(r.warnings).length > 0 && <div className="rounded-xl border border-warn/30 bg-warn-soft p-4 text-sm text-warn">{r.warnings!.map((w) => <p key={w}>{w}</p>)}</div>}
          </>
        )}
      </div>
    </div>
  );
}

function EvalCard({ title, e, compact }: { title: string; e: PriceEval; compact?: boolean }) {
  const items = [
    { k: t.pricing.price, v: <Money value={e.price} /> },
    { k: t.components.net_sales, v: <Money value={e.net_sales} /> },
    ...(compact ? [] : [
      { k: t.components.product_cost, v: <Money value={e.unit_cost} /> }, { k: t.components.commission, v: <Money value={e.commission} /> }, { k: t.components.shipping, v: <Money value={e.shipping} /> },
      { k: t.components.service_fee, v: <Money value={e.service_fee} /> }, { k: t.components.packaging, v: <Money value={e.packaging} /> }, { k: t.components.ad_cost, v: <Money value={e.ad_cost} /> },
    ]),
    { k: t.pricing.profit, v: <ProfitValue value={e.profit} margin={e.margin_pct} /> },
    { k: t.pricing.margin, v: <PctValue value={e.margin_pct} /> },
    { k: t.pricing.markup, v: <PctValue value={e.markup_pct} /> },
  ];
  return <Card><CardHeader title={title} /><div className="px-5 pb-4"><KeyValue items={items} /></div></Card>;
}

function Simulation() {
  const { filters } = useGlobalFilters();
  const [mode, setMode] = useState<'change' | 'target_margin'>('change');
  const [val, setVal] = useState('5');
  const [ids, setIds] = useState('');
  const [rounding, setRounding] = useState('90');
  const m = useApiMutation((b: unknown) => api.post<SimulationResult>('/pricing/simulate', b));
  const run = () => {
    const pids = ids.split(/[\s,;]+/).map((x) => Number(x)).filter(Boolean);
    m.mutate({ ...(pids.length ? { product_ids: pids } : { filters }), mode, ...(mode === 'change' ? { change_pct: val.replace(',', '.') } : { margin_pct: val.replace(',', '.') }), rounding });
  };
  const r = m.data;
  return (
    <div className="space-y-4">
      <Card className="p-5">
        <div className="flex flex-wrap items-end gap-3">
          <div><span className="label">{t.pricing.simMode}</span><Segmented label={t.pricing.simMode} value={mode} onChange={setMode} options={[{ value: 'change', label: t.pricing.simChange }, { value: 'target_margin', label: t.pricing.simTarget }]} /></div>
          <Input wrapClass="w-36" label={mode === 'change' ? t.pricing.changePct : t.pricing.targetMargin} inputMode="decimal" value={val} onChange={(e) => setVal(e.target.value)} error={m.error?.fields.change_pct ?? m.error?.fields.margin_pct} />
          <Select wrapClass="w-32" label={t.pricing.rounding} value={rounding} onChange={(e) => setRounding(e.target.value)} options={Object.entries(t.pricing.roundings).map(([value, label]) => ({ value, label }))} />
          <Input wrapClass="min-w-[240px] flex-1" label={t.pricing.simIds} value={ids} onChange={(e) => setIds(e.target.value)} placeholder="12, 15, 22" />
          <Button loading={m.isPending} onClick={run}>{t.pricing.simRun}</Button>
        </div>
        {m.error && <div className="mt-4"><FormError error={m.error} /></div>}
      </Card>
      {m.isError && m.error.isNotImplemented && <Card><ErrorState error={m.error} /></Card>}
      {r && (
        <>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div className="card p-4"><div className="text-xs text-muted">{t.pricing.currentProfit}</div><div className="mt-1 text-xl font-semibold"><Money value={r.totals.current_profit} /></div></div>
            <div className="card p-4"><div className="text-xs text-muted">{t.pricing.newProfit}</div><div className="mt-1 text-xl font-semibold"><ProfitValue value={r.totals.new_profit} /></div></div>
            <div className="card p-4"><div className="text-xs text-muted">{t.pricing.impact}</div><div className="mt-1 text-xl font-semibold"><ProfitValue value={r.totals.new_profit !== null && r.totals.current_profit !== null ? String(Number(r.totals.new_profit) - Number(r.totals.current_profit)) : null} /></div></div>
          </div>
          {r.note && <p className="text-xs text-muted">{r.note}</p>}
          <Card className="overflow-hidden">
            <DataTable<SimulationRow> rows={asList<SimulationRow>(r.rows)} rowKey={(x) => String(x.product_id ?? x.sku)} columns={[
              { key: 'sku', header: t.products.cols.name, render: (x) => <span><span className="block text-ink">{x.name ?? x.sku}</span><span className="text-[11px] text-faint">{x.sku}</span></span> },
              { key: 'cp', header: t.pricing.price, align: 'right', render: (x) => <Money value={x.current.price} /> },
              { key: 'np', header: t.pricing.newPrice, align: 'right', render: (x) => <Money value={x.new.price} className="font-medium" /> },
              { key: 'cpr', header: t.pricing.currentProfit, align: 'right', render: (x) => <ProfitValue value={x.current.profit} margin={x.current.margin_pct} /> },
              { key: 'npr', header: t.pricing.newProfit, align: 'right', render: (x) => <ProfitValue value={x.new.profit} margin={x.new.margin_pct} /> },
              { key: 'nm', header: t.pricing.margin, align: 'right', render: (x) => <PctValue value={x.new.margin_pct} /> },
            ]} />
          </Card>
        </>
      )}
    </div>
  );
}
