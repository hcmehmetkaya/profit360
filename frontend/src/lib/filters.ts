import { useCallback, useMemo } from 'react';
import { useSearchParams } from 'react-router-dom';
import type { ReportFilters } from '@/api/types';
import { isoDate } from './format';

export const PRESETS = ['today', 'yesterday', 'last7', 'last30', 'thisMonth', 'lastMonth', 'last90', 'thisYear', 'custom'] as const;
export type Preset = (typeof PRESETS)[number];

/** Ortak filtre anahtarları — URL'de taşınır, ekranlar arasında paylaşılır. */
export const FILTER_KEYS = ['period', 'date_from', 'date_to', 'store_id', 'marketplace', 'category', 'brand', 'product_id'] as const;

export function presetRange(p: Preset, now = new Date()): { from: string; to: string } {
  const d = (y: number, m: number, day: number) => isoDate(new Date(y, m, day));
  const y = now.getFullYear(), m = now.getMonth(), day = now.getDate();
  switch (p) {
    case 'today': return { from: d(y, m, day), to: d(y, m, day) };
    case 'yesterday': return { from: d(y, m, day - 1), to: d(y, m, day - 1) };
    case 'last7': return { from: d(y, m, day - 6), to: d(y, m, day) };
    case 'thisMonth': return { from: d(y, m, 1), to: d(y, m, day) };
    case 'lastMonth': return { from: d(y, m - 1, 1), to: d(y, m, 0) };
    case 'last90': return { from: d(y, m, day - 89), to: d(y, m, day) };
    case 'thisYear': return { from: d(y, 0, 1), to: d(y, m, day) };
    case 'last30':
    default: return { from: d(y, m, day - 29), to: d(y, m, day) };
  }
}

export interface GlobalFilters {
  preset: Preset;
  filters: Required<Pick<ReportFilters, 'date_from' | 'date_to'>> & ReportFilters;
  set: (patch: Partial<Record<(typeof FILTER_KEYS)[number] | 'q', string | null>>) => void;
  clear: () => void;
  activeCount: number;
  /** Sayfa geçişlerinde filtreleri korumak için sorgu dizesi. */
  carry: string;
}

export function useGlobalFilters(): GlobalFilters {
  const [sp, setSp] = useSearchParams();
  const preset = (PRESETS as readonly string[]).includes(sp.get('period') ?? '') ? (sp.get('period') as Preset) : sp.get('date_from') ? 'custom' : 'last30';

  const filters = useMemo(() => {
    const r = preset === 'custom' ? { from: sp.get('date_from') ?? presetRange('last30').from, to: sp.get('date_to') ?? presetRange('last30').to } : presetRange(preset);
    const out: GlobalFilters['filters'] = { date_from: r.from, date_to: r.to };
    for (const k of ['store_id', 'marketplace', 'category', 'brand', 'product_id', 'q'] as const) { const v = sp.get(k); if (v) out[k] = v; }
    return out;
  }, [sp, preset]);

  const set = useCallback<GlobalFilters['set']>((patch) => {
    setSp((prev) => {
      const n = new URLSearchParams(prev);
      for (const [k, v] of Object.entries(patch)) { if (v === null || v === '' || v === undefined) n.delete(k); else n.set(k, v); }
      if (patch.period && patch.period !== 'custom') { n.delete('date_from'); n.delete('date_to'); }
      n.delete('page');
      return n;
    }, { replace: true });
  }, [setSp]);

  const clear = useCallback(() => {
    setSp((prev) => { const n = new URLSearchParams(prev); FILTER_KEYS.forEach((k) => n.delete(k)); n.delete('q'); n.delete('page'); return n; }, { replace: true });
  }, [setSp]);

  const activeCount = ['store_id', 'marketplace', 'category', 'brand', 'product_id'].filter((k) => sp.get(k)).length;
  const carry = useMemo(() => {
    const n = new URLSearchParams();
    FILTER_KEYS.forEach((k) => { const v = sp.get(k); if (v) n.set(k, v); });
    const s = n.toString();
    return s ? `?${s}` : '';
  }, [sp]);

  return { preset, filters, set, clear, activeCount, carry };
}

/** Ortak filtreleri koruyarak tablo durumu (sayfa, sıralama, ek filtreler) için URL parametresi. */
export function useUrlState() {
  const [sp, setSp] = useSearchParams();
  const get = useCallback((k: string, d = '') => sp.get(k) ?? d, [sp]);
  const set = useCallback((patch: Record<string, string | number | null | undefined>, resetPage = true) => {
    setSp((prev) => {
      const n = new URLSearchParams(prev);
      for (const [k, v] of Object.entries(patch)) { if (v === null || v === undefined || v === '') n.delete(k); else n.set(k, String(v)); }
      if (resetPage && !('page' in patch)) n.delete('page');
      return n;
    }, { replace: true });
  }, [setSp]);
  return { get, set, sp };
}
