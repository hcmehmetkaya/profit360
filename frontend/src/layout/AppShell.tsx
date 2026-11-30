import { Suspense, useEffect, useState, type ReactNode } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { ChevronsLeft, ChevronsRight, Lock, MailWarning, FlaskConical, Clock, AlertTriangle, X, Shield } from 'lucide-react';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { Me } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { Logo } from '@/components/Logo';
import { useToast } from '@/components/overlay';
import { ButtonLink, Progress } from '@/components/ui';
import { t, f } from '@/i18n';
import { useGlobalFilters } from '@/lib/filters';
import { cx, daysUntil, fmt } from '@/lib/format';
import { NAV } from './nav';
import { Topbar } from './Topbar';
import { PageSkeleton } from './PageSkeleton';
import { useApi, qk } from '@/api/hooks';
import type { Onboarding } from '@/api/types';

const COLLAPSE_KEY = 'p360.sidebar.collapsed';

function Sidebar({ collapsed, onToggle, mobileOpen, onClose }: { collapsed: boolean; onToggle: () => void; mobileOpen: boolean; onClose: () => void }) {
  const { can, hasFeature, me } = useAuth();
  const { carry } = useGlobalFilters();
  const onb = useApi<Onboarding>(qk.onboarding, me?.company ? '/onboarding' : null, undefined, { retry: false, staleTime: 5 * 60_000 });
  const items = NAV.filter((n) => !n.perm || can(n.perm));
  let lastGroup = '';
  const nav = (
    <nav aria-label="Ana menü" className="flex-1 overflow-y-auto px-2.5 py-3">
      <ul className="space-y-0.5">
        {items.map((n) => {
          const showGroup = n.group !== lastGroup; lastGroup = n.group;
          const locked = n.feature && !hasFeature(n.feature);
          const Icon = n.icon;
          return (
            <li key={n.to}>
              {showGroup && !collapsed && n.group !== 'overview' && <p className="px-3 pb-1 pt-4 text-[10px] font-semibold uppercase tracking-[0.12em] text-slate-500">{t.nav.groups[n.group]}</p>}
              {showGroup && collapsed && n.group !== 'overview' && <div className="mx-3 my-2 border-t border-white/5" />}
              <NavLink to={n.to + (n.carryFilters ? carry : '')} end={n.to === '/'} onClick={onClose} title={collapsed ? n.label : undefined}
                className={({ isActive }) => cx('group relative flex items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium transition-colors',
                  isActive ? 'bg-white/[0.07] text-white' : 'text-slate-400 hover:bg-white/[0.04] hover:text-slate-100', collapsed && 'justify-center px-0')}>
                {({ isActive }) => (
                  <>
                    {isActive && <span className="absolute left-0 top-1.5 bottom-1.5 w-[3px] rounded-r bg-accent" aria-hidden />}
                    <Icon className={cx('h-[18px] w-[18px] shrink-0', isActive ? 'text-accent' : 'text-slate-500 group-hover:text-slate-300')} aria-hidden />
                    {!collapsed && <span className="flex-1 truncate">{n.label}</span>}
                    {!collapsed && locked && <Lock className="h-3.5 w-3.5 text-slate-500" aria-label={t.errors.lockedTitle} />}
                    {!collapsed && n.comingSoon && <span className="rounded bg-white/10 px-1.5 text-[10px] text-slate-300">{t.common.comingSoon}</span>}
                  </>
                )}
              </NavLink>
            </li>
          );
        })}
        {me?.user.is_superadmin && (
          <li className="pt-3">
            <NavLink to="/admin" onClick={onClose} title={collapsed ? t.nav.admin : undefined} className={cx('flex items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium text-amber-300/90 hover:bg-white/[0.04]', collapsed && 'justify-center px-0')}>
              <Shield className="h-[18px] w-[18px]" aria-hidden />{!collapsed && t.nav.admin}
            </NavLink>
          </li>
        )}
      </ul>
    </nav>
  );
  const pct = onb.data?.percent;
  const footer = !collapsed && pct !== undefined && pct < 100 && (
    <NavLink to="/onboarding" onClick={onClose} className="mx-3 mb-3 block rounded-xl border border-white/10 bg-white/[0.03] p-3 hover:bg-white/[0.06]">
      <div className="flex items-center justify-between text-xs"><span className="font-medium text-slate-200">{t.nav.onboarding}</span><span className="tabular text-accent">%{Math.round(pct)}</span></div>
      <Progress value={pct} className="mt-2 bg-white/10" />
    </NavLink>
  );
  return (
    <>
      {/* masaüstü */}
      <aside className={cx('hidden lg:flex fixed inset-y-0 left-0 z-40 flex-col bg-navy-900 border-r border-white/5 transition-[width] duration-200 dark:bg-navy-950', collapsed ? 'w-[68px]' : 'w-[248px]')}>
        <div className={cx('flex h-14 items-center border-b border-white/5', collapsed ? 'justify-center' : 'px-4')}><Logo collapsed={collapsed} light /></div>
        {nav}
        {footer}
        <button type="button" onClick={onToggle} aria-label={t.common.toggleSidebar} title={t.common.toggleSidebar} className="flex h-11 items-center justify-center gap-2 border-t border-white/5 text-xs text-slate-500 hover:text-slate-200">
          {collapsed ? <ChevronsRight className="h-4 w-4" /> : <><ChevronsLeft className="h-4 w-4" /></>}
        </button>
      </aside>
      {/* mobil */}
      {mobileOpen && (
        <div className="lg:hidden fixed inset-0 z-50">
          <div className="absolute inset-0 bg-navy-950/60 animate-fade-in" onClick={onClose} aria-hidden />
          <aside className="absolute inset-y-0 left-0 flex w-[264px] max-w-[85vw] flex-col bg-navy-900 shadow-pop animate-[slide-in_.2s_ease-out] dark:bg-navy-950" aria-label="Ana menü">
            <div className="flex h-14 items-center justify-between border-b border-white/5 px-4"><Logo light />
              <button type="button" onClick={onClose} aria-label={t.common.close} className="rounded-lg p-1.5 text-slate-400 hover:text-white"><X className="h-5 w-5" /></button></div>
            {nav}
            {footer}
          </aside>
        </div>
      )}
    </>
  );
}

function Banner({ tone, icon, children, action }: { tone: 'warn' | 'info' | 'loss' | 'demo'; icon: ReactNode; children: ReactNode; action?: ReactNode }) {
  const c = { warn: 'bg-warn-soft text-warn border-warn/20', info: 'bg-info-soft text-info border-info/20', loss: 'bg-loss-soft text-loss border-loss/20', demo: 'bg-navy-800 text-amber-200 border-amber-400/20 dark:bg-navy-700' }[tone];
  return (
    <div className={cx('flex flex-col items-start gap-x-3 gap-y-2 border-b px-4 py-2.5 text-[13px] sm:flex-row sm:items-center sm:px-6', c)} role="status">
      <span className="flex min-w-0 flex-1 items-start gap-2 sm:items-center"><span className="mt-0.5 shrink-0 sm:mt-0">{icon}</span><span className="min-w-0">{children}</span></span>
      {action && <div className="shrink-0 pl-6 sm:pl-0">{action}</div>}
    </div>
  );
}

function Banners() {
  const { me, setMe } = useAuth();
  const toast = useToast();
  const nav = useNavigate();
  const resend = useApiMutation(() => api.post('/auth/resend-verification'), { onSuccess: () => toast.success(t.banners.resent) });
  const resume = useApiMutation(() => api.post('/billing/resume'), {});
  const sw = useApiMutation((id: number) => api.post<Me>('/companies/switch', { company_id: id }), { onSuccess: (m) => { setMe(m); nav('/'); } });
  const demoReset = useApiMutation(() => api.post('/demo/reset'), { onSuccess: () => { toast.success(t.common.done); window.location.reload(); } });
  if (!me) return null;
  const s = me.subscription;
  const out: ReactNode[] = [];
  const btn = 'rounded-md bg-white/70 px-2.5 py-1 text-xs font-semibold text-ink hover:bg-white dark:bg-white/10 dark:text-white dark:hover:bg-white/20';
  if (me.company?.is_demo) {
    const real = me.companies.find((c) => !c.is_demo);
    out.push(<Banner key="demo" tone="demo" icon={<FlaskConical className="h-4 w-4" />}
      action={<div className="flex gap-2"><button type="button" className="rounded-md bg-white/10 px-2.5 py-1 text-xs font-semibold text-white hover:bg-white/20" onClick={() => demoReset.mutate(undefined)}>{t.banners.demoReset}</button>{real && <button type="button" className="rounded-md bg-accent px-2.5 py-1 text-xs font-semibold text-navy-950" onClick={() => sw.mutate(real.id)}>{t.banners.demoExit}</button>}</div>}>
      <b className="font-semibold">{t.banners.demo}</b> <span className="hidden sm:inline text-slate-300">— {t.banners.demoHint}</span></Banner>);
  }
  if (me.company?.status === 'suspended') out.push(<Banner key="susp" tone="loss" icon={<Lock className="h-4 w-4" />}>{t.banners.suspended}</Banner>);
  if (s && !me.company?.is_demo) {
    if (s.status === 'expired') out.push(<Banner key="exp" tone="loss" icon={<Lock className="h-4 w-4" />} action={<ButtonLink to="/billing" size="sm">{t.banners.renew}</ButtonLink>}><b className="font-semibold">{t.banners.readOnly}:</b> {t.banners.expired}</Banner>);
    else if (s.status === 'past_due') out.push(<Banner key="pd" tone="warn" icon={<AlertTriangle className="h-4 w-4" />} action={<ButtonLink to="/billing" size="sm" variant="secondary">{t.banners.renew}</ButtonLink>}>{t.banners.pastDue}</Banner>);
    else if (s.status === 'trialing') {
      const d = daysUntil(s.trial_ends_at);
      if (d !== null) out.push(<Banner key="trial" tone="info" icon={<Clock className="h-4 w-4" />} action={<ButtonLink to="/billing" size="sm">{t.banners.choosePlan}</ButtonLink>}>{d <= 0 ? t.banners.trialToday : f(t.banners.trial, { d })}</Banner>);
    } else if (s.status === 'cancelled_active') out.push(<Banner key="can" tone="warn" icon={<Clock className="h-4 w-4" />} action={<button type="button" className={btn} onClick={() => resume.mutate(undefined, { onSuccess: () => window.location.reload(), onError: (e) => toast.error(e.message) })}>{t.banners.resume}</button>}>{f(t.banners.cancelled, { d: fmt.date(s.current_period_end) })}</Banner>);
  }
  if (!me.user.email_verified) out.push(<Banner key="ver" tone="warn" icon={<MailWarning className="h-4 w-4" />} action={<button type="button" className={btn} disabled={resend.isPending || resend.isSuccess} onClick={() => resend.mutate(undefined, { onError: (e) => toast.error(e.message) })}>{resend.isSuccess ? t.banners.resent : t.banners.resend}</button>}>{t.banners.unverified}</Banner>);
  return <>{out}</>;
}

export function AppShell() {
  const [collapsed, setCollapsed] = useState(() => { try { return localStorage.getItem(COLLAPSE_KEY) === '1'; } catch { return false; } });
  const [mobile, setMobile] = useState(false);
  const loc = useLocation();
  useEffect(() => setMobile(false), [loc.pathname]);
  const toggle = () => setCollapsed((c) => { try { localStorage.setItem(COLLAPSE_KEY, c ? '0' : '1'); } catch { /* yok say */ } return !c; });
  return (
    <div className="min-h-full">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[100] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:shadow-pop">İçeriğe geç</a>
      <Sidebar collapsed={collapsed} onToggle={toggle} mobileOpen={mobile} onClose={() => setMobile(false)} />
      <div className={cx('flex min-h-full flex-col transition-[padding] duration-200', collapsed ? 'lg:pl-[68px]' : 'lg:pl-[248px]')}>
        <Topbar onMenu={() => setMobile(true)} />
        <Banners />
        <main id="main" className="flex-1 px-4 py-5 sm:px-6 lg:px-8 lg:py-7 mx-auto w-full max-w-[1480px]">
          <Suspense fallback={<PageSkeleton />}><Outlet /></Suspense>
        </main>
      </div>
    </div>
  );
}
