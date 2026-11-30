import { useState } from 'react';
import { Check, Copy, CreditCard, Landmark, ShieldCheck, Sparkles } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation, usePlans } from '@/api/hooks';
import type { BillingOverview, CheckoutResult, CouponResult, Payment, Plan } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { Money } from '@/components/finance';
import { ConfirmDialog, Modal, useToast } from '@/components/overlay';
import { ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Input, KeyValue, PageHeader, Progress, Segmented, Skeleton, SkeletonRows } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx, daysUntil, fmt, num } from '@/lib/format';

type Period = 'monthly' | 'yearly';

export default function Billing() {
  const { me, can, refresh } = useAuth();
  const toast = useToast();
  const plans = usePlans();
  const ov = useApi<BillingOverview>(qk.billing.all, can('billing.manage') ? '/billing/overview' : null, undefined, { retry: false });
  const sub = ov.data?.subscription ?? me?.subscription ?? null;
  const [period, setPeriod] = useState<Period>('monthly');
  const [checkout, setCheckout] = useState<Plan | null>(null);
  const [cancel, setCancel] = useState(false);
  const inv = [qk.billing.all, qk.me];
  const cancelM = useApiMutation(() => api.post('/billing/cancel'), { invalidate: inv, onSuccess: () => { toast.success(t.billing.cancelled); setCancel(false); } });
  const resumeM = useApiMutation(() => api.post('/billing/resume'), { invalidate: inv, onSuccess: () => toast.success(t.billing.resumed) });
  const changeM = useApiMutation((code: string) => api.post<CheckoutResult | { pending_plan?: string }>('/billing/change-plan', { plan_code: code }), { invalidate: inv, onSuccess: () => { toast.success(t.common.changesSaved); void refresh(); } });
  const manage = can('billing.manage');
  const daysLeft = sub?.status === 'trialing' ? daysUntil(sub.trial_ends_at) : daysUntil(sub?.current_period_end);
  const list = plans.data?.plans ?? [];
  const yearlyAvail = list.some((p) => p.price_yearly !== null);
  const currentIdx = list.findIndex((p) => p.code === sub?.plan);

  return (
    <div>
      <PageHeader title={t.billing.title} subtitle={t.billing.subtitle} />
      {!manage && <div className="mb-4 rounded-xl border border-info/25 bg-info-soft/60 px-4 py-3 text-sm text-info">{t.billing.noPerm}</div>}
      {/* Mevcut durum */}
      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader title={t.billing.current} />
          {!sub ? <div className="px-5 pb-5"><Skeleton className="h-20" /></div> : (
            <div className="grid gap-6 px-5 pb-5 sm:grid-cols-2">
              <div>
                <div className="flex items-center gap-2"><span className="text-2xl font-semibold tracking-tight">{sub.plan_name ?? '—'}</span>
                  <Badge tone={sub.status === 'active' ? 'green' : sub.status === 'trialing' ? 'blue' : sub.status === 'expired' ? 'red' : 'orange'}>{t.status.subscription[sub.status] ?? sub.status}</Badge></div>
                <KeyValue className="mt-3" items={[
                  sub.status === 'trialing' ? { k: t.billing.trialEnds, v: <>{fmt.date(sub.trial_ends_at)}{daysLeft !== null && daysLeft >= 0 && <span className="ml-1 text-xs text-muted">({f(t.billing.daysLeft, { d: daysLeft })})</span>}</> } : { k: t.billing.periodEnd, v: fmt.date(sub.current_period_end) },
                  ...(sub.pending_plan ? [{ k: t.billing.change, v: f(t.billing.pendingPlan, { p: sub.pending_plan }) }] : []),
                ]} />
                {manage && (
                  <div className="mt-4 flex flex-wrap gap-2">
                    {sub.cancel_at_period_end || sub.status === 'cancelled_active'
                      ? <Button size="sm" variant="secondary" loading={resumeM.isPending} onClick={() => resumeM.mutate(undefined, { onError: (e) => toast.error(e.message) })}>{t.billing.resume}</Button>
                      : sub.status === 'active' && <Button size="sm" variant="ghost" onClick={() => setCancel(true)}>{t.billing.cancel}</Button>}
                  </div>
                )}
              </div>
              <div className="space-y-4">
                <p className="text-xs font-semibold uppercase tracking-wide text-muted">{t.billing.usage}</p>
                <Usage label={t.billing.ordersThisMonth} used={sub.usage?.orders ?? 0} max={sub.limits?.orders_per_month} />
                <KeyValue items={[{ k: t.billing.stores, v: fmt.int(sub.limits?.stores) }, { k: t.billing.users, v: fmt.int(sub.limits?.users) }]} />
              </div>
            </div>
          )}
        </Card>
        <Card>
          <CardHeader title={t.billing.history} />
          {ov.isLoading ? <SkeletonRows rows={3} cols={2} /> : ov.isError ? <ErrorState error={ov.error} compact /> : !asList(ov.data?.payments).length ? <p className="px-5 pb-5 text-sm text-muted">{t.billing.historyEmpty}</p> : (
            <ul className="divide-y divide-line border-t border-line">{asList<Payment>(ov.data?.payments).slice(0, 8).map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                <span><span className="block text-ink">{p.plan_code?.toUpperCase() ?? `#${p.id}`} · {t.billing.providers[p.provider] ?? p.provider}</span><span className="text-xs text-faint">{fmt.date(p.created_at)}{p.reference && ` · ${p.reference}`}</span></span>
                <span className="text-right"><Money value={p.amount} className="block font-medium" /><Badge tone={p.status === 'paid' || p.status === 'approved' ? 'green' : p.status === 'pending' ? 'blue' : 'red'}>{t.status.payment[p.status] ?? p.status}</Badge></span>
              </li>
            ))}</ul>
          )}
        </Card>
      </div>

      {/* Paketler */}
      <div className="mb-4 mt-8 flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-lg font-semibold">{t.billing.plans}</h2>
        {yearlyAvail && <Segmented label={t.billing.period} value={period} onChange={setPeriod} options={[{ value: 'monthly', label: t.billing.monthly }, { value: 'yearly', label: <>{t.billing.yearly} <span className="text-accent">↓</span></> }]} />}
      </div>
      {plans.isLoading ? <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">{Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-80" />)}</div>
        : plans.isError ? <Card><ErrorState error={plans.error} /></Card> : (
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            {list.map((p, i) => {
              const current = p.code === sub?.plan && sub.status !== 'trialing' && sub.status !== 'expired';
              const popular = p.code === 'pro';
              const price = period === 'yearly' ? p.price_yearly : p.price_monthly;
              return (
                <div key={p.code} className={cx('card relative flex flex-col p-5', popular && 'ring-2 ring-accent')}>
                  {popular && <span className="absolute -top-3 left-5 rounded-full bg-accent px-2.5 py-0.5 text-[11px] font-semibold text-white dark:text-navy-950">{t.billing.popular}</span>}
                  <div className="text-sm font-semibold tracking-wide text-muted">{p.name}</div>
                  <div className="mt-2 flex items-baseline gap-1">
                    {p.is_custom_quote || price === null ? <span className="text-2xl font-semibold">{t.billing.custom}</span> : <><span className="text-3xl font-semibold tracking-tight tabular">{fmt.money(price).replace(/,00(?=\s*₺|$)/, '')}</span><span className="text-sm text-muted">{period === 'yearly' ? t.common.perYear : t.common.perMonth}</span></>}
                  </div>
                  {p.description && <p className="mt-2 text-sm text-muted">{p.description}</p>}
                  <ul className="mt-4 flex-1 space-y-2 text-sm">
                    {(p.highlights.length ? p.highlights : [f(t.billing.limitStores, { n: p.limits.stores }), f(t.billing.limitOrders, { n: fmt.int(p.limits.orders_per_month) })]).map((h) => <li key={h} className="flex gap-2"><Check className="mt-0.5 h-4 w-4 shrink-0 text-accent" />{h}</li>)}
                  </ul>
                  <div className="mt-5">
                    {current ? <Button variant="secondary" className="w-full" disabled>{t.billing.currentPlan}</Button>
                      : p.is_custom_quote ? <a href="/iletisim" className="inline-flex h-10 w-full items-center justify-center rounded-lg border border-line text-sm font-medium hover:bg-subtle">{t.billing.contact}</a>
                      : sub?.status === 'active' && currentIdx >= 0 ? <Button className="w-full" variant={i > currentIdx ? 'primary' : 'secondary'} disabled={!manage} loading={changeM.isPending && changeM.variables === p.code} onClick={() => changeM.mutate(p.code, { onError: (e) => toast.error(e.message) })}>{t.billing.change}</Button>
                      : <Button className="w-full" variant={popular ? 'primary' : 'secondary'} disabled={!manage || price === null} onClick={() => setCheckout(p)}>{t.billing.choose}</Button>}
                    {sub?.status === 'active' && currentIdx >= 0 && i < currentIdx && <p className="mt-2 text-center text-[11px] text-faint">{t.billing.downgradeNote}</p>}
                  </div>
                </div>
              );
            })}
          </div>
        )}
      <p className="mt-3 text-xs text-faint">{t.billing.vatNote}</p>
      {checkout && <CheckoutModal plan={checkout} period={period} providers={ov.data?.providers ?? ['manual']} onClose={() => setCheckout(null)} />}
      <ConfirmDialog open={cancel} onClose={() => setCancel(false)} danger title={t.billing.cancel} body={t.billing.cancelConfirm} loading={cancelM.isPending} onConfirm={() => cancelM.mutate(undefined, { onError: (e) => toast.error(e.message) })} />
    </div>
  );
}

function Usage({ label, used, max }: { label: string; used: number; max?: number }) {
  const pct = max ? (used / max) * 100 : 0;
  return (
    <div>
      <div className="flex justify-between text-sm"><span className="text-muted">{label}</span><span className="tabular text-ink">{fmt.int(used)}{max ? ` / ${fmt.int(max)}` : ''}</span></div>
      {!!max && <Progress value={pct} className="mt-1.5" tone={pct > 90 ? 'loss' : pct > 75 ? 'warn' : 'accent'} />}
    </div>
  );
}

function CheckoutModal({ plan, period, providers, onClose }: { plan: Plan; period: Period; providers: ('manual' | 'paytr')[]; onClose: () => void }) {
  const toast = useToast();
  const [provider, setProvider] = useState<'manual' | 'paytr'>(providers.includes('paytr') ? 'paytr' : 'manual');
  const [coupon, setCoupon] = useState('');
  const [couponRes, setCouponRes] = useState<CouponResult | null>(null);
  const validate = useApiMutation((b: unknown) => api.post<CouponResult>('/billing/coupon/validate', b), { onSuccess: (r) => { setCouponRes(r); toast.success(r.message || t.billing.couponOk); } });
  const pay = useApiMutation((b: unknown) => api.post<CheckoutResult>('/billing/checkout', b), { invalidate: [qk.billing.all], onSuccess: () => toast.success(t.billing.paymentCreated) });
  const base = period === 'yearly' ? plan.price_yearly : plan.price_monthly;
  const amount = couponRes?.final_amount ?? couponRes?.amount ?? base;
  const r = pay.data;
  return (
    <Modal open onClose={onClose} size={r?.iframe_token ? 'xl' : 'md'} title={f(t.billing.checkoutTitle, { plan: plan.name })}
      footer={!r && <><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={pay.isPending} onClick={() => pay.mutate({ plan_code: plan.code, billing_period: period, coupon_code: couponRes ? coupon.trim() : undefined, provider })}>{t.billing.pay}</Button></>}>
      {!r ? (
        <div className="space-y-5">
          <FormError error={pay.error} />
          <div>
            <span className="label">{t.billing.provider}</span>
            <div className="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label={t.billing.provider}>
              {(['paytr', 'manual'] as const).filter((p) => providers.includes(p)).map((p) => (
                <button key={p} type="button" role="radio" aria-checked={provider === p} onClick={() => setProvider(p)}
                  className={cx('flex items-center gap-3 rounded-xl border p-3 text-left text-sm', provider === p ? 'border-accent bg-accent-soft/40 ring-2 ring-accent/30' : 'border-line hover:bg-subtle')}>
                  {p === 'paytr' ? <CreditCard className="h-5 w-5 text-accent" /> : <Landmark className="h-5 w-5 text-accent" />}{t.billing.providers[p]}
                </button>
              ))}
            </div>
          </div>
          <div className="flex items-end gap-2">
            <Input wrapClass="flex-1" label={t.billing.coupon} value={coupon} onChange={(e) => { setCoupon(e.target.value); setCouponRes(null); }} error={validate.error?.fields.code ?? (validate.error && !Object.keys(validate.error.fields).length ? validate.error.message : null)} />
            <Button variant="secondary" disabled={!coupon.trim()} loading={validate.isPending} onClick={() => validate.mutate({ code: coupon.trim(), plan_code: plan.code })}>{t.billing.applyCoupon}</Button>
          </div>
          <div className="flex items-center justify-between rounded-xl bg-subtle px-4 py-3">
            <span className="text-sm text-muted">{t.billing.amount}</span>
            <span className="text-right">{couponRes && num(base) !== num(amount) && <span className="mr-2 text-sm text-faint line-through">{fmt.money(base)}</span>}<span className="text-xl font-semibold tabular">{fmt.money(amount)}</span></span>
          </div>
          {provider === 'paytr' && <p className="flex gap-2 text-xs text-muted"><ShieldCheck className="h-4 w-4 shrink-0 text-accent" />{t.billing.cardSecure}</p>}
        </div>
      ) : r.iframe_token ? (
        <div>
          <p className="mb-3 flex gap-2 text-xs text-muted"><ShieldCheck className="h-4 w-4 shrink-0 text-accent" />{t.billing.cardSecure}</p>
          <iframe title="PayTR" src={`https://www.paytr.com/odeme/guvenli/${encodeURIComponent(r.iframe_token)}`} className="h-[600px] w-full rounded-xl border border-line bg-white" />
        </div>
      ) : (
        <BankInfo r={r} />
      )}
    </Modal>
  );
}

function BankInfo({ r }: { r: CheckoutResult }) {
  const toast = useToast();
  const copy = (s: string) => { void navigator.clipboard?.writeText(s).then(() => toast.success(t.common.copied)); };
  const b = r.bank_info ?? {};
  const Row = ({ k, v, mono }: { k: string; v?: string | null; mono?: boolean }) => v ? (
    <div className="flex items-center justify-between gap-3 py-2"><span className="text-sm text-muted">{k}</span><span className="flex items-center gap-1"><span className={cx('text-sm font-medium text-ink', mono && 'font-mono')}>{v}</span><button type="button" aria-label={t.common.copy} className="rounded p-1 text-faint hover:text-ink" onClick={() => copy(v)}><Copy className="h-3.5 w-3.5" /></button></span></div>
  ) : null;
  return (
    <div>
      <div className="mb-4 flex items-center gap-2 text-gain"><Sparkles className="h-5 w-5" /><span className="font-semibold">{t.billing.bankTitle}</span></div>
      <div className="divide-y divide-line rounded-xl border border-line px-4">
        <Row k={t.billing.bank} v={b.bank_name} />
        <Row k={t.billing.accountName} v={b.account_name} />
        <Row k={t.billing.iban} v={b.iban} mono />
        <Row k={t.billing.reference} v={r.reference} mono />
        {r.amount && <Row k={t.billing.amount} v={fmt.money(r.amount)} />}
      </div>
      <p className="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn">{t.billing.bankHelp}</p>
      {b.note && <p className="mt-2 text-xs text-muted">{b.note}</p>}
    </div>
  );
}
