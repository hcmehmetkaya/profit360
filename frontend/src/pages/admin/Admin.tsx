import { useEffect, useState, type ReactNode } from 'react';
import { NavLink, Route, Routes, Link } from 'react-router-dom';
import { Activity, ArrowLeft, BarChart3, Building2, CreditCard, FileClock, Flag, LifeBuoy, ListChecks, Package, PackageCheck, PlugZap, Ticket, Users, Wrench, Menu, X } from 'lucide-react';
import SystemUpdate from './SystemUpdate';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { AdminCompany, AdminJob, AdminMetrics, AdminUser, AuditEntry, Coupon, FeatureFlag, IntegrationError, Payment, Plan, Ticket as TicketT } from '@/api/types';
import { Donut } from '@/components/charts';
import { DataTable, type Column } from '@/components/DataTable';
import { DebouncedInput } from '@/components/FilterBar';
import { Logo } from '@/components/Logo';
import { Money } from '@/components/finance';
import { Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, Input, KeyValue, PageHeader, Select, SkeletonRows, Switch, Textarea } from '@/components/ui';
import { ThemeToggle } from '@/layout/Topbar';
import { KpiSkeleton } from '@/layout/PageSkeleton';
import { t } from '@/i18n';
import { useUrlState } from '@/lib/filters';
import { cx, fmt } from '@/lib/format';

const A = t.admin;
const NAV: { to: string; label: string; icon: typeof Activity }[] = [
  { to: '', label: A.nav.metrics, icon: BarChart3 }, { to: 'companies', label: A.nav.companies, icon: Building2 }, { to: 'plans', label: A.nav.plans, icon: Package },
  { to: 'coupons', label: A.nav.coupons, icon: Ticket }, { to: 'payments', label: A.nav.payments, icon: CreditCard }, { to: 'users', label: A.nav.users, icon: Users },
  { to: 'tickets', label: A.nav.tickets, icon: LifeBuoy }, { to: 'integration-errors', label: A.nav.integrationErrors, icon: PlugZap }, { to: 'jobs', label: A.nav.jobs, icon: ListChecks },
  { to: 'health', label: A.nav.health, icon: Activity }, { to: 'maintenance', label: A.nav.maintenance, icon: Wrench }, { to: 'update', label: A.nav.update, icon: PackageCheck }, { to: 'feature-flags', label: A.nav.flags, icon: Flag }, { to: 'audit', label: A.nav.audit, icon: FileClock },
];

export default function Admin() {
  const [open, setOpen] = useState(false);
  const nav = (
    <nav className="flex-1 space-y-0.5 overflow-y-auto p-2.5" aria-label={A.title}>
      {NAV.map((n) => (
        <NavLink key={n.to} to={`/admin${n.to ? `/${n.to}` : ''}`} end={!n.to} onClick={() => setOpen(false)}
          className={({ isActive }) => cx('flex items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium', isActive ? 'bg-white/[0.08] text-white' : 'text-slate-400 hover:bg-white/[0.04] hover:text-slate-100')}>
          <n.icon className="h-[18px] w-[18px]" />{n.label}
        </NavLink>
      ))}
    </nav>
  );
  const side = (
    <>
      <div className="flex h-14 items-center gap-2 border-b border-white/5 px-4"><Logo light /><span className="ml-1 rounded bg-amber-400/15 px-1.5 py-0.5 text-[10px] font-semibold text-amber-300">{A.badge}</span></div>
      {nav}
      <Link to="/" className="flex items-center gap-2 border-t border-white/5 px-5 py-3 text-sm text-slate-400 hover:text-white"><ArrowLeft className="h-4 w-4" />{A.exit}</Link>
    </>
  );
  return (
    <div className="min-h-screen">
      <aside className="fixed inset-y-0 left-0 z-40 hidden w-60 flex-col bg-navy-950 lg:flex">{side}</aside>
      {open && <div className="fixed inset-0 z-50 lg:hidden"><div className="absolute inset-0 bg-navy-950/60" onClick={() => setOpen(false)} /><aside className="absolute inset-y-0 left-0 flex w-64 flex-col bg-navy-950">{side}</aside></div>}
      <div className="lg:pl-60">
        <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-line bg-surface/85 px-4 backdrop-blur">
          <button type="button" className="rounded-lg p-2 text-muted lg:hidden" aria-label={t.common.menu} onClick={() => setOpen(true)}>{open ? <X className="h-5 w-5" /> : <Menu className="h-5 w-5" />}</button>
          <span className="text-sm font-semibold">{A.title}</span>
          <div className="ml-auto"><ThemeToggle /></div>
        </header>
        <main className="mx-auto max-w-[1400px] px-4 py-6 sm:px-6 lg:px-8">
          <p className="mb-5 rounded-lg border border-line bg-subtle px-3 py-2 text-xs text-muted">{A.privacy}</p>
          <Routes>
            <Route index element={<Metrics />} />
            <Route path="companies" element={<Companies />} />
            <Route path="plans" element={<Plans />} />
            <Route path="coupons" element={<Coupons />} />
            <Route path="payments" element={<Payments />} />
            <Route path="users" element={<UsersPage />} />
            <Route path="tickets" element={<SimpleList<TicketT> title={A.nav.tickets} path="/admin/tickets" cols={[
              { key: 'subject', header: t.settings.support.subject, render: (r) => <span className="text-ink">{r.subject}</span> }, { key: 'company', header: t.topbar.company, render: (r) => r.company_name ?? '—' },
              { key: 'status', header: t.common.status, render: (r) => <Badge>{r.status}</Badge> }, { key: 'created_at', header: t.common.date, render: (r) => fmt.dateTime(r.created_at) }]} />} />
            <Route path="integration-errors" element={<SimpleList<IntegrationError> title={A.nav.integrationErrors} path="/admin/integration-errors" cols={[
              { key: 'created_at', header: t.common.date, render: (r) => fmt.dateTime(r.created_at) }, { key: 'company', header: t.topbar.company, render: (r) => r.company_name ?? r.company_id ?? '—' },
              { key: 'src', header: t.common.marketplace, render: (r) => r.marketplace ?? r.source ?? '—' }, { key: 'message', header: t.imports.message, render: (r) => <span className="block max-w-[420px] whitespace-normal text-loss">{r.message}</span> }]} />} />
            <Route path="jobs" element={<Jobs />} />
            <Route path="health" element={<Health />} />
            <Route path="maintenance" element={<Maintenance />} />
            <Route path="update" element={<SystemUpdate />} />
            <Route path="feature-flags" element={<Flags />} />
            <Route path="audit" element={<SimpleList<AuditEntry> title={A.nav.audit} path="/admin/audit" search cols={[
              { key: 'created_at', header: t.common.date, render: (r) => fmt.dateTime(r.created_at) }, { key: 'actor', header: A.actor, render: (r) => r.user_email ?? r.actor ?? '—' },
              { key: 'action', header: A.action, render: (r) => <span className="font-mono text-xs">{r.action}</span> }, { key: 'target', header: A.target, render: (r) => <span className="font-mono text-xs text-muted">{r.target ?? '—'}</span> }, { key: 'ip', header: A.ip, render: (r) => <span className="text-xs text-faint">{r.ip ?? '—'}</span> }]} />} />
          </Routes>
        </main>
      </div>
    </div>
  );
}

function SimpleList<T>({ title, path, cols, search, actions, rowActions }: { title: string; path: string; cols: Column<T>[]; search?: boolean; actions?: ReactNode; rowActions?: (r: T) => ReactNode }) {
  const u = useUrlState();
  const query: Query = { q: u.get('q') || undefined, page: Number(u.get('page', '1')), per_page: 50 };
  const q = useApi<unknown>(qk.admin(path, query), path, query, { retry: false, placeholderData: (p: unknown) => p });
  const rows = asList<T>(q.data);
  const meta = (q.data as { meta?: { page: number; per_page: number; total: number } } | undefined)?.meta;
  const columns = rowActions ? [...cols, { key: '_a', header: '', align: 'right' as const, render: rowActions }] : cols;
  return (
    <div>
      <PageHeader title={title} actions={actions} />
      <Card className="overflow-hidden">
        <DataTable<T> rows={rows} rowKey={(r) => String((r as { id?: number; key?: string }).id ?? (r as { key?: string }).key ?? JSON.stringify(r))} columns={columns} meta={meta} onPage={(p) => u.set({ page: p }, false)}
          toolbar={search ? <DebouncedInput label={t.common.search} value={u.get('q')} onCommit={(v) => u.set({ q: v })} className="w-64" /> : undefined} />
        {q.isLoading && <SkeletonRows />}
        {q.isError && <ErrorState error={q.error} onRetry={() => q.refetch()} />}
        {q.isSuccess && !rows.length && <EmptyState compact title={t.common.none} />}
      </Card>
    </div>
  );
}

function Metrics() {
  const q = useApi<AdminMetrics>(qk.admin('metrics'), '/admin/metrics', undefined, { retry: false });
  if (q.isLoading) return <KpiSkeleton n={8} />;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const m = q.data!;
  const tiles: [string, ReactNode][] = [[A.metrics.mrr, <Money value={m.mrr} />], [A.metrics.arr, <Money value={m.arr} />], [A.metrics.churn, fmt.pct(m.churn_pct)], [A.metrics.active, fmt.int(m.active_subscriptions)],
    [A.metrics.trialing, fmt.int(m.trialing)], [A.metrics.cancelled, fmt.int(m.cancelled)], [A.metrics.companies, fmt.int(m.companies)], [A.metrics.users, fmt.int(m.users)]];
  return (
    <div>
      <PageHeader title={A.nav.metrics} />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">{tiles.map(([k, v]) => <div key={k} className="card p-4"><div className="text-xs text-muted">{k}</div><div className="mt-1 text-2xl font-semibold tabular">{v}</div></div>)}</div>
      <Card className="mt-4 max-w-xl"><CardHeader title={A.metrics.planDist} /><div className="px-5 pb-5"><Donut data={asList<AdminMetrics['plan_distribution'][number]>(m.plan_distribution).map((p) => ({ label: p.plan_name ?? p.plan, value: String(p.count) }))} /></div></Card>
    </div>
  );
}

function Companies() {
  const toast = useToast();
  const [sel, setSel] = useState<AdminCompany | null>(null);
  const act = useApiMutation((b: { id: number; a: 'suspend' | 'activate' }) => api.post(`/admin/companies/${b.id}/${b.a}`), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.changesSaved) });
  return (
    <>
      <SimpleList<AdminCompany> title={A.nav.companies} path="/admin/companies" search cols={[
        { key: 'name', header: t.common.name, render: (r) => <button type="button" className="text-left" onClick={() => setSel(r)}><span className="block font-medium text-ink hover:underline">{r.name}</span><span className="text-[11px] text-faint">{r.owner_email ?? r.slug}</span></button> },
        { key: 'plan', header: A.plan, render: (r) => <span>{r.plan_code?.toUpperCase() ?? '—'} {r.subscription_status && <Badge>{t.status.subscription[r.subscription_status] ?? r.subscription_status}</Badge>}</span> },
        { key: 'status', header: t.common.status, render: (r) => <span className="flex gap-1"><Badge tone={r.status === 'active' ? 'green' : 'red'}>{r.status}</Badge>{!!r.is_demo && <Badge tone="orange">{t.topbar.demo}</Badge>}</span> },
        { key: 'created_at', header: t.common.date, render: (r) => fmt.date(r.created_at) },
      ]} rowActions={(r) => <Button size="sm" variant={r.status === 'active' ? 'ghost' : 'secondary'} onClick={() => act.mutate({ id: r.id, a: r.status === 'active' ? 'suspend' : 'activate' }, { onError: (e) => toast.error(e.message) })}>{r.status === 'active' ? A.suspend : A.activate}</Button>} />
      {sel && <CompanyModal c={sel} onClose={() => setSel(null)} />}
    </>
  );
}

function CompanyModal({ c, onClose }: { c: AdminCompany; onClose: () => void }) {
  const toast = useToast();
  const q = useApi<Record<string, unknown>>(qk.admin(`company-${c.id}`), `/admin/companies/${c.id}`, undefined, { retry: false });
  const [plan, setPlan] = useState(c.plan_code ?? 'start');
  const [status, setStatus] = useState<string>((c as { subscription_status?: string }).subscription_status ?? 'trialing');
  const [trialEnd, setTrialEnd] = useState('');
  const [end, setEnd] = useState('');
  const [reason, setReason] = useState('');
  const [limits, setLimits] = useState('');
  const [jsonErr, setJsonErr] = useState<string | null>(null);
  const m = useApiMutation((b: unknown) => api.put(`/admin/companies/${c.id}/subscription`, b), { invalidate: [['admin']], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); } });
  const d = q.data as Record<string, unknown> | undefined;
  const support = d?.support_summary ?? d?.support_access ?? null;
  const save = () => {
    let cl: unknown = undefined;
    if (limits.trim()) { try { cl = JSON.parse(limits); } catch { setJsonErr(A.invalidJson); return; } }
    setJsonErr(null);
    m.mutate({ plan_code: plan, status, trial_ends_at: status === 'trialing' && trialEnd ? trialEnd + ' 23:59:59' : undefined,
      current_period_end: status !== 'trialing' && end ? end + ' 23:59:59' : undefined, custom_limits: cl, reason: reason.trim() });
  };
  return (
    <Modal open onClose={onClose} size="lg" title={c.name} description={c.slug}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.close}</Button><Button loading={m.isPending} disabled={reason.trim().length < 3} onClick={save}>{A.saveSub}</Button></>}>
      {q.isLoading ? <SkeletonRows rows={3} /> : q.isError ? <ErrorState error={q.error} compact /> : d && (
        <KeyValue className="mb-5" items={Object.entries(d).filter(([, v]) => v === null || ['string', 'number', 'boolean'].includes(typeof v)).slice(0, 12).map(([k, v]) => ({ k, v: String(v ?? '—') }))} />
      )}
      <div className="mb-5 rounded-lg border border-line bg-subtle px-3 py-2 text-sm">{support ? <><b>{A.supportAccess}:</b> <pre className="mt-1 whitespace-pre-wrap text-xs">{JSON.stringify(support, null, 2)}</pre></> : <span className="text-muted">{A.noSupportAccess}</span>}</div>
      <h3 className="mb-3 text-sm font-semibold">{A.subscription}</h3>
      <FormError error={m.error} />
      <div className="grid gap-4 sm:grid-cols-2">
        <Select label={A.plan} value={plan} onChange={(e) => setPlan(e.target.value)} error={m.error?.fields.plan_code}
          options={['start', 'pro', 'business', 'enterprise'].map((x) => ({ value: x, label: x.toUpperCase() }))} />
        <Select label="Durum" value={status} onChange={(e) => setStatus(e.target.value)} error={m.error?.fields.status}
          options={[['trialing', 'Deneme'], ['active', 'Aktif (ödemeli)'], ['past_due', 'Ödeme gecikmiş'], ['cancelled', 'İptal (dönem sonunda)'], ['expired', 'Süresi dolmuş']].map(([value, label]) => ({ value, label }))} />
        {status === 'trialing'
          ? <Input type="date" label="Deneme bitişi (boş: değişmez)" value={trialEnd} onChange={(e) => setTrialEnd(e.target.value)} error={m.error?.fields.trial_ends_at} />
          : <Input type="date" label={A.periodEnd + ' (boş: değişmez)'} value={end} onChange={(e) => setEnd(e.target.value)} error={m.error?.fields.current_period_end} />}
        <div className="hidden sm:block" />
        <Textarea wrapClass="sm:col-span-2" className="font-mono text-xs" label={A.customLimits} placeholder='{"stores":5}' value={limits} onChange={(e) => setLimits(e.target.value)} error={jsonErr ?? m.error?.fields.custom_limits} />
        <Textarea wrapClass="sm:col-span-2" label="Gerekçe (zorunlu — denetim kaydına yazılır)" placeholder="Ör. HİKWO pilotu: üretim maliyetleri için BUSINESS denemesi" value={reason} onChange={(e) => setReason(e.target.value)} error={m.error?.fields.reason} />
        <p className="sm:col-span-2 -mt-2 text-xs text-muted">"Aktif" durumu yalnız doğrulanmış ödeme ya da onaylı havale sonrası seçilmelidir. Pilot ve ücretsiz kullanım için "Deneme" kullanın.</p>
      </div>
    </Modal>
  );
}

function Plans() {
  const [edit, setEdit] = useState<Partial<Plan> | null>(null);
  return (
    <>
      <SimpleList<Plan> title={A.nav.plans} path="/admin/plans" actions={<Button onClick={() => setEdit({})}>{A.newPlan}</Button>} cols={[
        { key: 'code', header: A.code, render: (r) => <span className="font-mono text-xs">{r.code}</span> }, { key: 'name', header: t.common.name, render: (r) => <span className="font-medium text-ink">{r.name}</span> },
        { key: 'pm', header: A.priceMonthly, align: 'right', render: (r) => <Money value={r.price_monthly} /> }, { key: 'py', header: A.priceYearly, align: 'right', render: (r) => <Money value={r.price_yearly} /> },
        { key: 'f', header: A.featuresLabel, render: (r) => <span className="text-xs text-muted">{asList<string>(r.features).length}</span> },
      ]} rowActions={(r) => <Button size="sm" variant="ghost" onClick={() => setEdit(r)}>{t.common.edit}</Button>} />
      {edit && <PlanModal plan={edit} onClose={() => setEdit(null)} />}
    </>
  );
}

function PlanModal({ plan, onClose }: { plan: Partial<Plan>; onClose: () => void }) {
  const toast = useToast();
  const isNew = !plan.code;
  const [v, setV] = useState({ code: plan.code ?? '', name: plan.name ?? '', description: plan.description ?? '', price_monthly: plan.price_monthly ?? '', price_yearly: plan.price_yearly ?? '', limits: JSON.stringify(plan.limits ?? { stores: 1, orders_per_month: 1000, users: 2, companies: 1 }), features: new Set<string>(plan.features ?? []), is_public: true, active: true });
  const [jsonErr, setJsonErr] = useState<string | null>(null);
  const m = useApiMutation((b: unknown) => (isNew ? api.post('/admin/plans', b) : api.put(`/admin/plans/${plan.code}`, b)), { invalidate: [['admin'], qk.plans], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); } });
  const save = () => { let limits; try { limits = JSON.parse(v.limits); } catch { setJsonErr(A.invalidJson); return; } setJsonErr(null); m.mutate({ ...v, limits, features: [...v.features], price_yearly: v.price_yearly || null }); };
  return (
    <Modal open onClose={onClose} size="lg" title={isNew ? A.newPlan : plan.name}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={save}>{t.common.save}</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input label={A.code} value={v.code} disabled={!isNew} onChange={(e) => setV({ ...v, code: e.target.value })} error={m.error?.fields.code} />
        <Input label={t.common.name} value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={m.error?.fields.name} />
        <Input wrapClass="sm:col-span-2" label={t.common.description} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} />
        <Input label={A.priceMonthly} inputMode="decimal" value={v.price_monthly} onChange={(e) => setV({ ...v, price_monthly: e.target.value })} error={m.error?.fields.price_monthly} />
        <Input label={A.priceYearly} inputMode="decimal" value={v.price_yearly} onChange={(e) => setV({ ...v, price_yearly: e.target.value })} />
        <Textarea wrapClass="sm:col-span-2" className="font-mono text-xs" label={A.limitsJson} value={v.limits} onChange={(e) => setV({ ...v, limits: e.target.value })} error={jsonErr ?? m.error?.fields.limits} />
        <div className="sm:col-span-2"><span className="label">{A.featuresLabel}</span>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">{Object.entries(t.billing.features).map(([k, l]) => <Checkbox key={k} label={l} checked={v.features.has(k)} onChange={(x) => { const s = new Set(v.features); if (x) s.add(k); else s.delete(k); setV({ ...v, features: s }); }} />)}</div>
        </div>
        <Switch label={A.publicPlan} checked={v.is_public} onChange={(x) => setV({ ...v, is_public: x })} />
        <Switch label={A.activePlan} checked={v.active} onChange={(x) => setV({ ...v, active: x })} />
      </div>
    </Modal>
  );
}

function Coupons() {
  const [open, setOpen] = useState(false);
  return (
    <>
      <SimpleList<Coupon> title={A.nav.coupons} path="/admin/coupons" actions={<Button onClick={() => setOpen(true)}>{A.newCoupon}</Button>} cols={[
        { key: 'code', header: A.code, render: (r) => <span className="font-mono text-sm font-medium">{r.code}</span> },
        { key: 'v', header: t.common.amount, render: (r) => r.percent_off ? fmt.pct(r.percent_off) : r.amount_off ? fmt.money(r.amount_off) : r.value ?? '—' },
        { key: 'used', header: A.used, align: 'right', render: (r) => `${fmt.int(r.used ?? 0)}${r.max_uses ? ` / ${fmt.int(r.max_uses)}` : ''}` },
        { key: 'until', header: A.validUntil, render: (r) => fmt.date(r.valid_until) },
        { key: 'active', header: t.common.status, render: (r) => <Badge tone={r.active ? 'green' : 'gray'}>{r.active ? A.activePlan : '—'}</Badge> },
      ]} />
      {open && <CouponModal onClose={() => setOpen(false)} />}
    </>
  );
}

function CouponModal({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const [v, setV] = useState({ code: '', percent_off: '', amount_off: '', max_uses: '', valid_until: '' });
  const m = useApiMutation((b: unknown) => api.post('/admin/coupons', b), { invalidate: [['admin']], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); } });
  return (
    <Modal open onClose={onClose} title={A.newCoupon} footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ ...v, max_uses: v.max_uses ? Number(v.max_uses) : null, percent_off: v.percent_off || null, amount_off: v.amount_off || null, valid_until: v.valid_until || null, active: true })}>{t.common.save}</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input label={A.code} value={v.code} onChange={(e) => setV({ ...v, code: e.target.value.toUpperCase() })} error={m.error?.fields.code} />
        <Input label={A.maxUses} inputMode="numeric" value={v.max_uses} onChange={(e) => setV({ ...v, max_uses: e.target.value })} />
        <Input label={A.percentOff} inputMode="decimal" value={v.percent_off} onChange={(e) => setV({ ...v, percent_off: e.target.value })} />
        <Input label={A.amountOff} inputMode="decimal" value={v.amount_off} onChange={(e) => setV({ ...v, amount_off: e.target.value })} />
        <Input type="date" label={A.validUntil} value={v.valid_until} onChange={(e) => setV({ ...v, valid_until: e.target.value })} />
      </div>
    </Modal>
  );
}

function Payments() {
  const toast = useToast();
  const act = useApiMutation((b: { id: number; a: 'approve' | 'reject' }) => api.post(`/admin/payments/${b.id}/${b.a}`), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.changesSaved) });
  return <SimpleList<Payment> title={A.nav.payments} path="/admin/payments" cols={[
    { key: 'created_at', header: t.common.date, render: (r) => fmt.dateTime(r.created_at) }, { key: 'company', header: t.topbar.company, render: (r) => r.company_name ?? '—' },
    { key: 'plan', header: A.plan, render: (r) => r.plan_code?.toUpperCase() ?? '—' }, { key: 'ref', header: t.billing.reference, render: (r) => <span className="font-mono text-xs">{r.reference ?? '—'}</span> },
    { key: 'amount', header: t.common.amount, align: 'right', render: (r) => <Money value={r.amount} /> },
    { key: 'status', header: t.common.status, render: (r) => <Badge tone={r.status === 'pending' ? 'blue' : r.status === 'paid' || r.status === 'approved' ? 'green' : 'red'}>{t.status.payment[r.status] ?? r.status}</Badge> },
  ]} rowActions={(r) => r.status === 'pending' && <span className="flex justify-end gap-1"><Button size="sm" onClick={() => act.mutate({ id: r.id, a: 'approve' }, { onError: (e) => toast.error(e.message) })}>{A.approve}</Button><Button size="sm" variant="ghost" onClick={() => act.mutate({ id: r.id, a: 'reject' }, { onError: (e) => toast.error(e.message) })}>{A.reject}</Button></span>} />;
}

function UsersPage() {
  const toast = useToast();
  const act = useApiMutation((b: { id: number; a: 'disable' | 'enable' }) => api.post(`/admin/users/${b.id}/${b.a}`), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.changesSaved) });
  return <SimpleList<AdminUser> title={A.nav.users} path="/admin/users" search cols={[
    { key: 'name', header: t.common.name, render: (r) => <span><span className="block font-medium text-ink">{r.name}{!!r.is_superadmin && <Badge tone="orange" className="ml-1">{A.superadmin}</Badge>}</span><span className="text-[11px] text-faint">{r.email}</span></span> },
    { key: 'status', header: t.common.status, render: (r) => <Badge tone={r.status === 'active' ? 'green' : 'red'}>{r.status}</Badge> },
    { key: 'last', header: t.settings.users.lastLogin, render: (r) => fmt.dateTime(r.last_login_at) }, { key: 'created', header: t.common.date, render: (r) => fmt.date(r.created_at) },
  ]} rowActions={(r) => <Button size="sm" variant="ghost" onClick={() => act.mutate({ id: r.id, a: r.status === 'active' ? 'disable' : 'enable' }, { onError: (e) => toast.error(e.message) })}>{r.status === 'active' ? A.disable : A.enable}</Button>} />;
}

function Jobs() {
  const toast = useToast();
  const retry = useApiMutation((id: number) => api.post(`/admin/jobs/${id}/retry`), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.done) });
  return <SimpleList<AdminJob> title={A.nav.jobs} path="/admin/jobs" cols={[
    { key: 'id', header: '#', render: (r) => <span className="tabular text-muted">{r.id}</span> }, { key: 'type', header: t.common.type, render: (r) => <span className="font-mono text-xs">{r.type}</span> },
    { key: 'status', header: t.common.status, render: (r) => <Badge tone={r.status === 'done' ? 'green' : r.status === 'failed' || r.status === 'dead' ? 'red' : 'blue'}>{t.status.job[r.status] ?? r.status}</Badge> },
    { key: 'attempts', header: A.attempts, align: 'right', render: (r) => r.attempts }, { key: 'err', header: A.lastError, render: (r) => <span className="block max-w-[360px] truncate text-xs text-loss" title={r.last_error ?? ''}>{r.last_error ?? '—'}</span> },
    { key: 'created', header: t.common.date, render: (r) => fmt.dateTime(r.created_at) },
  ]} rowActions={(r) => (r.status === 'failed' || r.status === 'dead') && <Button size="sm" variant="secondary" onClick={() => retry.mutate(r.id)}>{A.retry}</Button>} />;
}

function Health() {
  const q = useApi<Record<string, unknown>>(qk.admin('health'), '/admin/health', undefined, { retry: false, refetchInterval: 30_000 });
  return (
    <div>
      <PageHeader title={A.nav.health} />
      {q.isLoading ? <KpiSkeleton /> : q.isError ? <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card> : (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {Object.entries(q.data ?? {}).map(([k, v]) => {
            const ok = typeof v === 'object' && v !== null && 'ok' in v ? !!(v as { ok: unknown }).ok : v === true || v === 'ok';
            return (
              <div key={k} className="card p-4">
                <div className="flex items-center justify-between"><span className="font-medium text-ink">{k}</span>{(typeof v === 'boolean' || (typeof v === 'object' && v && 'ok' in v)) && <Badge tone={ok ? 'green' : 'red'}>{ok ? A.healthOk : A.healthBad}</Badge>}</div>
                <pre className="mt-2 max-h-40 overflow-auto whitespace-pre-wrap text-xs text-muted">{typeof v === 'object' ? JSON.stringify(v, null, 2) : String(v)}</pre>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

function Maintenance() {
  const toast = useToast();
  const q = useApi<{ enabled?: boolean; maintenance?: boolean; message?: string }>(qk.admin('maintenance'), '/admin/maintenance', undefined, { retry: false });
  const [msg, setMsg] = useState('');
  const on = !!(q.data?.enabled ?? q.data?.maintenance);
  useEffect(() => { if (q.data?.message) setMsg(q.data.message); }, [q.data]);
  const m = useApiMutation((b: unknown) => api.put('/admin/maintenance', b), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.changesSaved) });
  return (
    <div className="max-w-2xl">
      <PageHeader title={A.nav.maintenance} />
      <Card className="p-5">
        {q.isLoading ? <SkeletonRows rows={2} /> : q.isError ? <ErrorState error={q.error} compact /> : (
          <div className="space-y-4">
            <div className={cx('rounded-lg px-3 py-2 text-sm', on ? 'bg-warn-soft text-warn' : 'bg-gain-soft text-gain')}>{on ? A.maintenanceOn : A.maintenanceOff}</div>
            <Textarea label={A.maintenanceMsg} value={msg} onChange={(e) => setMsg(e.target.value)} placeholder={t.maintenance.body} />
            <FormError error={m.error} />
            <Button variant={on ? 'primary' : 'danger'} loading={m.isPending} onClick={() => m.mutate({ enabled: !on, message: msg || undefined })}>{A.toggleMaintenance}</Button>
          </div>
        )}
      </Card>
    </div>
  );
}

function Flags() {
  const toast = useToast();
  const q = useApi<unknown>(qk.admin('flags'), '/admin/feature-flags', undefined, { retry: false });
  const raw = q.data as Record<string, unknown> | FeatureFlag[] | undefined;
  const list: FeatureFlag[] = Array.isArray(raw) ? raw : asList<FeatureFlag>(raw, 'flags').length ? asList<FeatureFlag>(raw, 'flags')
    : raw && typeof raw === 'object' ? Object.entries(raw).filter(([, v]) => typeof v === 'boolean').map(([key, v]) => ({ key, enabled: v as boolean })) : [];
  const m = useApiMutation((b: { key: string; enabled: boolean }) => api.put('/admin/feature-flags', b), { invalidate: [['admin']], onSuccess: () => toast.success(t.common.changesSaved) });
  return (
    <div className="max-w-2xl">
      <PageHeader title={A.nav.flags} />
      <Card className="overflow-hidden">
        {q.isLoading ? <SkeletonRows rows={4} /> : q.isError ? <ErrorState error={q.error} /> : !list.length ? <EmptyState compact title={t.common.none} /> : (
          <ul className="divide-y divide-line">{list.map((fl) => <li key={fl.key} className="flex items-center justify-between gap-3 px-5 py-3"><span><span className="font-mono text-sm text-ink">{fl.key}</span>{fl.description && <span className="block text-xs text-muted">{fl.description}</span>}</span><Switch label={<span className="sr-only">{fl.key}</span>} checked={fl.enabled} onChange={(x) => m.mutate({ key: fl.key, enabled: x })} /></li>)}</ul>
        )}
      </Card>
    </div>
  );
}
