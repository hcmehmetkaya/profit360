import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { Bell, Building2, Check, ChevronDown, LogOut, Menu, Moon, Plus, Search, Sun, SunMoon, User, Shield, Package, ShoppingCart, FlaskConical } from 'lucide-react';
import { api, asList, ApiError } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Alert, Me, OrderRow, Product } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { Popover, useToast } from '@/components/overlay';
import { IconButton, Spinner } from '@/components/ui';
import { Money } from '@/components/finance';
import { t, f } from '@/i18n';
import { cx, fmt } from '@/lib/format';
import { useTheme } from '@/lib/theme';

export function Topbar({ onMenu }: { onMenu: () => void }) {
  return (
    <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-line bg-surface/85 px-3 backdrop-blur-md sm:px-5">
      <IconButton label={t.common.menu} onClick={onMenu} className="lg:hidden"><Menu className="h-5 w-5" /></IconButton>
      <GlobalSearch />
      <div className="ml-auto flex items-center gap-1">
        <ThemeToggle />
        <NotificationBell />
        <CompanySwitcher />
        <UserMenu />
      </div>
    </header>
  );
}

export function ThemeToggle() {
  const { pref, dark, cycle } = useTheme();
  const Icon = pref === 'system' ? SunMoon : dark ? Moon : Sun;
  return <IconButton label={`${t.theme.toggle} (${pref === 'system' ? t.theme.system : dark ? t.theme.dark : t.theme.light})`} onClick={cycle}><Icon className="h-[18px] w-[18px]" /></IconButton>;
}

// ------------------------------------------------------------------ Genel arama
function useDebounced<T>(v: T, ms = 250): T {
  const [d, setD] = useState(v);
  useEffect(() => { const id = setTimeout(() => setD(v), ms); return () => clearTimeout(id); }, [v, ms]);
  return d;
}

function GlobalSearch() {
  const { can } = useAuth();
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const [open, setOpen] = useState(false);
  const [idx, setIdx] = useState(0);
  const inputRef = useRef<HTMLInputElement>(null);
  const wrap = useRef<HTMLDivElement>(null);
  const dq = useDebounced(q.trim());
  const enabled = dq.length >= 2;
  const orders = useQuery({ queryKey: [...qk.search(dq), 'orders'], enabled: enabled && can('orders.view'), retry: false, queryFn: ({ signal }) => api.get<unknown>('/orders', { q: dq, per_page: 5 }, { signal, silent: true }) });
  const products = useQuery({ queryKey: [...qk.search(dq), 'products'], enabled: enabled && can('products.view'), retry: false, queryFn: ({ signal }) => api.get<unknown>('/products', { q: dq, per_page: 5 }, { signal, silent: true }) });
  const o = asList<OrderRow>(orders.data), p = asList<Product>(products.data);
  const items: { key: string; to: string; kind: 'order' | 'product'; title: string; sub: string; right?: ReactNode }[] = [
    ...o.map((x) => ({ key: `o${x.id}`, kind: 'order' as const, to: `/orders?order=${x.id}`, title: x.order_number, sub: `${x.store_name ?? x.marketplace} · ${fmt.date(x.order_date)}`, right: <Money value={x.contribution_profit} /> })),
    ...p.map((x) => ({ key: `p${x.id}`, kind: 'product' as const, to: `/products?product=${x.id}`, title: x.name, sub: [x.sku, x.barcode].filter(Boolean).join(' · ') })),
  ];
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); inputRef.current?.focus(); setOpen(true); } };
    const onDoc = (e: MouseEvent) => { if (!wrap.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('keydown', onKey); document.addEventListener('mousedown', onDoc);
    return () => { document.removeEventListener('keydown', onKey); document.removeEventListener('mousedown', onDoc); };
  }, []);
  useEffect(() => setIdx(0), [dq]);
  const go = (to: string) => { setOpen(false); setQ(''); nav(to); };
  const loading = enabled && (orders.isFetching || products.isFetching);
  const failed = orders.error instanceof ApiError && products.error instanceof ApiError;
  return (
    <div ref={wrap} className="relative w-full max-w-md">
      <label htmlFor="global-search" className="sr-only">{t.topbar.searchShortcut}</label>
      <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-faint" aria-hidden />
      <input id="global-search" ref={inputRef} value={q} autoComplete="off" role="combobox" aria-expanded={open && q.length > 0} aria-controls="global-search-list" aria-autocomplete="list"
        aria-activedescendant={items[idx] ? `gs-${items[idx].key}` : undefined}
        onChange={(e) => { setQ(e.target.value); setOpen(true); }} onFocus={() => setOpen(true)}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown') { e.preventDefault(); setIdx((i) => Math.min(items.length - 1, i + 1)); }
          else if (e.key === 'ArrowUp') { e.preventDefault(); setIdx((i) => Math.max(0, i - 1)); }
          else if (e.key === 'Enter' && items[idx]) go(items[idx].to);
          else if (e.key === 'Escape') { setOpen(false); inputRef.current?.blur(); }
        }}
        placeholder={t.topbar.searchPlaceholder} className="input h-9 rounded-lg bg-subtle pl-9 pr-14 text-[13px] border-transparent focus:bg-surface" />
      <kbd className="pointer-events-none absolute right-2.5 top-1/2 hidden -translate-y-1/2 rounded border border-line bg-surface px-1.5 text-[10px] font-medium text-faint sm:block">Ctrl K</kbd>
      {open && q.length > 0 && (
        <div id="global-search-list" role="listbox" className="absolute left-0 right-0 top-full z-50 mt-2 max-h-[70vh] overflow-y-auto rounded-xl border border-line bg-surface p-1.5 shadow-pop animate-pop-in sm:min-w-[26rem]">
          {!enabled ? <p className="px-3 py-3 text-sm text-muted">{t.topbar.searchHint}</p>
            : loading && !items.length ? <div className="flex justify-center py-4"><Spinner /></div>
            : !items.length ? <p className="px-3 py-3 text-sm text-muted">{failed ? t.errors.notImplemented : f(t.topbar.searchEmpty, { q: dq })}</p>
            : (['order', 'product'] as const).map((k) => {
              const list = items.filter((i) => i.kind === k);
              if (!list.length) return null;
              return (
                <div key={k} className="py-1">
                  <p className="px-3 pb-1 pt-1 text-[11px] font-semibold uppercase tracking-wide text-faint">{k === 'order' ? t.topbar.searchOrders : t.topbar.searchProducts}</p>
                  {list.map((i) => {
                    const active = items[idx]?.key === i.key;
                    return (
                      <div key={i.key} id={`gs-${i.key}`} role="option" aria-selected={active} onMouseEnter={() => setIdx(items.indexOf(i))} onMouseDown={(e) => { e.preventDefault(); go(i.to); }}
                        className={cx('flex cursor-pointer items-center gap-3 rounded-lg px-3 py-2', active && 'bg-subtle')}>
                        <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-subtle text-muted">{k === 'order' ? <ShoppingCart className="h-4 w-4" /> : <Package className="h-4 w-4" />}</span>
                        <div className="min-w-0 flex-1"><div className="truncate text-sm font-medium text-ink">{i.title}</div><div className="truncate text-xs text-muted">{i.sub}</div></div>
                        {i.right && <div className="text-sm">{i.right}</div>}
                      </div>
                    );
                  })}
                </div>
              );
            })}
        </div>
      )}
    </div>
  );
}

// ------------------------------------------------------------------ Bildirim merkezi
export function useAlerts() {
  const { can } = useAuth();
  return useApi<{ data?: Alert[]; meta?: { unread?: number } } | Alert[]>(qk.alerts.list({ status: 'open' }), can('dashboard.view') ? '/alerts' : null, { status: 'open' }, { refetchInterval: 120_000, retry: false });
}

function NotificationBell() {
  const q = useAlerts();
  const list = asList<Alert>(q.data);
  const meta = Array.isArray(q.data) ? undefined : q.data?.meta;
  const unread: number = meta?.unread ?? list.filter((a) => a.status === 'open').length;
  const readAll = useApiMutation(() => api.post('/alerts/read-all'), { invalidate: [qk.alerts.all] });
  const markRead = useApiMutation((id: number) => api.post(`/alerts/${id}/read`), { invalidate: [qk.alerts.all] });
  const nav = useNavigate();
  return (
    <Popover className="w-[22rem] max-w-[calc(100vw-1.5rem)]" trigger={({ toggle, open, id }) => (
      <button type="button" onClick={toggle} aria-expanded={open} aria-controls={id} aria-label={`${t.topbar.notifications}${unread ? ` (${f(t.topbar.unread, { n: unread })})` : ''}`}
        className="relative inline-flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-subtle hover:text-ink">
        <Bell className="h-[18px] w-[18px]" />
        {unread > 0 && <span className="absolute right-1 top-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-loss px-1 text-[10px] font-bold text-white dark:text-navy-950">{unread > 99 ? '99+' : unread}</span>}
      </button>
    )}>
      {(close) => (
        <div>
          <div className="flex items-center justify-between border-b border-line px-4 py-3">
            <div className="text-sm font-semibold">{t.topbar.notifications}{unread > 0 && <span className="ml-2 text-xs font-normal text-muted">{f(t.topbar.unread, { n: unread })}</span>}</div>
            {list.length > 0 && <button type="button" className="text-xs font-medium link" onClick={() => readAll.mutate(undefined)}>{t.topbar.markAllRead}</button>}
          </div>
          <div className="max-h-[60vh] overflow-y-auto">
            {q.isLoading ? <div className="flex justify-center p-6"><Spinner /></div>
              : !list.length ? <p className="px-4 py-6 text-center text-sm text-muted">{t.topbar.noNotifications}</p>
              : list.slice(0, 8).map((a) => (
                <button key={a.id} type="button" className="flex w-full gap-3 border-b border-line px-4 py-3 text-left last:border-0 hover:bg-subtle"
                  onClick={() => { markRead.mutate(a.id); close(); if (a.action_url) nav(a.action_url.replace(/^\/app/, '')); }}>
                  <span className={cx('mt-1.5 h-2 w-2 shrink-0 rounded-full', a.severity === 'critical' ? 'bg-loss' : a.severity === 'warning' ? 'bg-warn' : 'bg-info')} aria-label={t.status.severity[a.severity] ?? a.severity} />
                  <span className="min-w-0">
                    <span className="block text-sm font-medium text-ink">{a.title}</span>
                    {a.body && <span className="mt-0.5 line-clamp-2 block text-xs text-muted">{a.body}</span>}
                    <span className="mt-1 block text-[11px] text-faint">{fmt.dateTime(a.created_at)}</span>
                  </span>
                </button>
              ))}
          </div>
          <Link to="/notifications" onClick={close} className="block border-t border-line px-4 py-2.5 text-center text-sm font-medium link">{t.topbar.seeAll}</Link>
        </div>
      )}
    </Popover>
  );
}

// ------------------------------------------------------------------ Firma değiştirici
function CompanySwitcher() {
  const { me, setMe } = useAuth();
  const toast = useToast();
  const nav = useNavigate();
  const sw = useApiMutation((id: number) => api.post<Me>('/companies/switch', { company_id: id }), { onSuccess: (m) => { setMe(m); nav('/'); } });
  if (!me) return null;
  return (
    <Popover className="w-72" trigger={({ toggle, open, id }) => (
      <button type="button" onClick={toggle} aria-expanded={open} aria-controls={id} aria-label={t.topbar.switchCompany}
        className="ml-1 hidden h-9 max-w-[14rem] items-center gap-2 rounded-lg border border-line px-2.5 text-sm hover:bg-subtle md:flex">
        <Building2 className="h-4 w-4 shrink-0 text-muted" />
        <span className="truncate font-medium">{me.company?.name ?? t.topbar.company}</span>
        {me.company?.is_demo && <span className="chip bg-warn-soft text-warn">{t.topbar.demo}</span>}
        <ChevronDown className="h-3.5 w-3.5 shrink-0 text-faint" />
      </button>
    )}>
      {(close) => (
        <div className="p-1.5">
          <p className="px-2.5 pb-1 pt-1.5 text-[11px] font-semibold uppercase tracking-wide text-faint">{t.topbar.switchCompany}</p>
          {me.companies.map((c) => (
            <button key={c.id} type="button" disabled={sw.isPending} onClick={() => { close(); if (c.id !== me.company?.id) sw.mutate(c.id, { onError: (e) => toast.error(e.message) }); }}
              className="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm hover:bg-subtle">
              {c.is_demo ? <FlaskConical className="h-4 w-4 text-warn" /> : <Building2 className="h-4 w-4 text-muted" />}
              <span className="min-w-0 flex-1 truncate">{c.name}</span>
              {c.id === me.company?.id && <Check className="h-4 w-4 text-accent" />}
            </button>
          ))}
          <Link to="/select-company?new=1" onClick={close} className="mt-1 flex items-center gap-2 rounded-lg border-t border-line px-2.5 py-2 text-sm text-muted hover:bg-subtle hover:text-ink"><Plus className="h-4 w-4" />{t.topbar.newCompany}</Link>
        </div>
      )}
    </Popover>
  );
}

function UserMenu() {
  const { me, logout } = useAuth();
  const nav = useNavigate();
  if (!me) return null;
  const initials = me.user.name.split(/\s+/).map((s) => s[0]).slice(0, 2).join('').toLocaleUpperCase('tr-TR');
  return (
    <Popover className="w-64" trigger={({ toggle, open, id }) => (
      <button type="button" onClick={toggle} aria-expanded={open} aria-controls={id} aria-label={t.topbar.profile}
        className="ml-1 flex h-9 w-9 items-center justify-center rounded-full bg-navy-800 text-xs font-semibold text-white ring-2 ring-accent/30 dark:bg-navy-600">{initials}</button>
    )}>
      {(close) => (
        <div className="p-1.5">
          <div className="border-b border-line px-3 pb-2.5 pt-1.5">
            <div className="truncate text-sm font-semibold">{me.user.name}</div>
            <div className="truncate text-xs text-muted">{me.user.email}</div>
            {me.role && <div className="mt-1 text-xs text-faint">{f(t.topbar.role, { r: t.roles[me.role] ?? me.role })}</div>}
          </div>
          <div className="md:hidden border-b border-line py-1">
            {me.companies.length > 0 && <Link to="/select-company" onClick={close} className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-subtle"><Building2 className="h-4 w-4 text-muted" />{t.topbar.switchCompany}</Link>}
          </div>
          <Link to="/settings?tab=security" onClick={close} className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-subtle"><User className="h-4 w-4 text-muted" />{t.topbar.profile}</Link>
          {me.user.is_superadmin && <Link to="/admin" onClick={close} className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-subtle"><Shield className="h-4 w-4 text-muted" />{t.nav.admin}</Link>}
          <button type="button" onClick={async () => { close(); await logout(); nav('/login'); }} className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-loss hover:bg-loss-soft"><LogOut className="h-4 w-4" />{t.topbar.logout}</button>
        </div>
      )}
    </Popover>
  );
}
