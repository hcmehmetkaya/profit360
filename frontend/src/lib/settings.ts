import { qk, useApi } from '@/api/hooks';
import type { AlertSettings } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { num } from './format';

/** Düşük marj eşiği (firma ayarı, varsayılan %10) — kârlılık renkleri için. */
export function useLowMarginThreshold(): number {
  const { can } = useAuth();
  const q = useApi<AlertSettings | { settings: AlertSettings }>(qk.alerts.settings, can('dashboard.view') ? '/alerts/settings' : null, undefined, { retry: false, staleTime: 10 * 60_000 });
  const raw = q.data as { settings?: AlertSettings } & Partial<AlertSettings> | undefined;
  const d: Partial<AlertSettings> | undefined = raw?.settings ?? raw;
  return num(d?.low_margin_threshold_pct ?? null) ?? 10;
}

/** localStorage'da kalıcı küçük tercih (sütun görünürlüğü vb.). */
export function readPref<T>(key: string, fallback: T): T {
  try { const v = localStorage.getItem(key); return v ? (JSON.parse(v) as T) : fallback; } catch { return fallback; }
}
export function writePref(key: string, v: unknown) { try { localStorage.setItem(key, JSON.stringify(v)); } catch { /* yok say */ } }
