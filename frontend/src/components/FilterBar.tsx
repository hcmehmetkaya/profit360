import { useState, type ReactNode } from 'react';
import { CalendarDays, SlidersHorizontal, X } from 'lucide-react';
import { asList } from '@/api/client';
import { qk, useApi } from '@/api/hooks';
import type { Marketplace, Store } from '@/api/types';
import { t, f } from '@/i18n';
import { PRESETS, useGlobalFilters, type Preset } from '@/lib/filters';
import { cx } from '@/lib/format';
import { useAuth } from '@/auth/AuthContext';

export function useStoresLite() {
  const { can } = useAuth();
  const q = useApi<unknown>(qk.stores.all, can('dashboard.view') ? '/stores' : null, undefined, { staleTime: 60_000, retry: false });
  return asList<Store>(q.data);
}
export function useMarketplaces() {
  const q = useApi<unknown>(qk.stores.marketplaces, '/marketplaces', undefined, { staleTime: 10 * 60_000, retry: false });
  return asList<Marketplace>(q.data, 'marketplaces');
}

/** Ortak filtre çubuğu (tarih ön ayarları, mağaza, pazaryeri, kategori, marka, ürün) — durum URL'de. */
export function FilterBar({ extra, hide = [] }: { extra?: ReactNode; hide?: ('store' | 'marketplace' | 'category' | 'brand' | 'product')[] }) {
  const g = useGlobalFilters();
  const stores = useStoresLite();
  const mps = useMarketplaces();
  const [more, setMore] = useState(g.activeCount > 0);
  const sel = 'input h-9 w-auto min-w-[9rem] py-0 text-[13px]';
  return (
    <div className="mb-5 rounded-xl border border-line bg-surface p-2.5 shadow-card no-print" role="search" aria-label={t.filters.more}>
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex items-center gap-1.5">
          <CalendarDays className="h-4 w-4 text-muted" aria-hidden />
          <label className="sr-only" htmlFor="flt-period">{t.filters.period}</label>
          <select id="flt-period" className={sel} value={g.preset} onChange={(e) => g.set({ period: e.target.value as Preset })}>
            {PRESETS.map((p) => <option key={p} value={p}>{t.filters.presets[p]}</option>)}
          </select>
        </div>
        {g.preset === 'custom' && (
          <div className="flex items-center gap-1.5">
            <label className="sr-only" htmlFor="flt-from">{t.common.from}</label>
            <input id="flt-from" type="date" className="input h-9 w-[9.5rem] py-0 text-[13px]" value={g.filters.date_from} max={g.filters.date_to} onChange={(e) => g.set({ period: 'custom', date_from: e.target.value, date_to: g.filters.date_to })} />
            <span className="text-faint">–</span>
            <label className="sr-only" htmlFor="flt-to">{t.common.to}</label>
            <input id="flt-to" type="date" className="input h-9 w-[9.5rem] py-0 text-[13px]" value={g.filters.date_to} min={g.filters.date_from} onChange={(e) => g.set({ period: 'custom', date_to: e.target.value, date_from: g.filters.date_from })} />
          </div>
        )}
        {!hide.includes('store') && (
          <select aria-label={t.common.store} className={cx(sel, 'hidden sm:block')} value={g.filters.store_id ?? ''} onChange={(e) => g.set({ store_id: e.target.value })}>
            <option value="">{t.filters.allStores}</option>
            {stores.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        )}
        {!hide.includes('marketplace') && (
          <select aria-label={t.common.marketplace} className={cx(sel, 'hidden md:block')} value={g.filters.marketplace ?? ''} onChange={(e) => g.set({ marketplace: e.target.value })}>
            <option value="">{t.filters.allMarketplaces}</option>
            {mps.map((m) => <option key={m.code} value={m.code}>{m.name}</option>)}
          </select>
        )}
        <button type="button" onClick={() => setMore(!more)} aria-expanded={more}
          className={cx('inline-flex h-9 items-center gap-1.5 rounded-lg border px-3 text-[13px] font-medium transition-colors', more || g.activeCount ? 'border-accent/50 text-accent-strong dark:text-accent bg-accent-soft/40' : 'border-line text-muted hover:text-ink')}>
          <SlidersHorizontal className="h-3.5 w-3.5" aria-hidden />
          {g.activeCount ? f(t.filters.active, { n: g.activeCount }) : t.filters.more}
        </button>
        {g.activeCount > 0 && (
          <button type="button" onClick={g.clear} className="inline-flex h-9 items-center gap-1 rounded-lg px-2 text-[13px] text-muted hover:text-ink"><X className="h-3.5 w-3.5" />{t.filters.clear}</button>
        )}
        {extra && <div className="ml-auto flex items-center gap-2">{extra}</div>}
      </div>
      {more && (
        <div className="mt-2.5 grid grid-cols-1 gap-2 border-t border-line pt-2.5 sm:grid-cols-2 lg:grid-cols-5">
          {!hide.includes('store') && (
            <select aria-label={t.common.store} className="input h-9 py-0 text-[13px] sm:hidden" value={g.filters.store_id ?? ''} onChange={(e) => g.set({ store_id: e.target.value })}>
              <option value="">{t.filters.allStores}</option>
              {stores.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          )}
          {!hide.includes('marketplace') && (
            <select aria-label={t.common.marketplace} className="input h-9 py-0 text-[13px] md:hidden" value={g.filters.marketplace ?? ''} onChange={(e) => g.set({ marketplace: e.target.value })}>
              <option value="">{t.filters.allMarketplaces}</option>
              {mps.map((m) => <option key={m.code} value={m.code}>{m.name}</option>)}
            </select>
          )}
          {!hide.includes('category') && <DebouncedInput label={t.filters.category} value={g.filters.category ?? ''} onCommit={(v) => g.set({ category: v })} />}
          {!hide.includes('brand') && <DebouncedInput label={t.filters.brand} value={g.filters.brand ?? ''} onCommit={(v) => g.set({ brand: v })} />}
          {!hide.includes('product') && <DebouncedInput label={t.filters.product} placeholder={t.filters.productPlaceholder} value={g.filters.product_id ?? ''} onCommit={(v) => g.set({ product_id: v })} inputMode="numeric" />}
        </div>
      )}
    </div>
  );
}

export function DebouncedInput({ label, value, onCommit, placeholder, inputMode, className }: { label: string; value: string; onCommit: (v: string) => void; placeholder?: string; inputMode?: 'numeric' | 'text'; className?: string }) {
  const [v, setV] = useState(value);
  const [last, setLast] = useState(value);
  if (value !== last) { setLast(value); setV(value); }
  return (
    <input aria-label={label} placeholder={placeholder ?? label} inputMode={inputMode} className={cx('input h-9 text-[13px]', className)} value={v}
      onChange={(e) => setV(e.target.value)} onBlur={() => v !== value && onCommit(v.trim())} onKeyDown={(e) => { if (e.key === 'Enter') onCommit(v.trim()); }} />
  );
}
