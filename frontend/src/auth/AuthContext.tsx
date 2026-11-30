import { createContext, useCallback, useContext, useEffect, useMemo, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, ApiError, onApiEvent, setCsrf } from '@/api/client';
import { qk } from '@/api/hooks';
import type { FeatureKey, Me, Permission } from '@/api/types';

interface AuthCtx {
  me: Me | null;
  loading: boolean;
  error: ApiError | null;
  can: (p: Permission) => boolean;
  hasFeature: (f: FeatureKey) => boolean;
  /** Abonelik yazmaya izin veriyor mu (salt okunur modda yazma düğmeleri devre dışı). */
  writable: boolean;
  setMe: (me: Me | null) => void;
  refresh: () => Promise<unknown>;
  logout: () => Promise<void>;
}
const Ctx = createContext<AuthCtx | null>(null);

async function fetchMe(): Promise<Me | null> {
  try { return await api.get<Me>('/auth/me', undefined, { silent: true }); }
  catch (e) { if (e instanceof ApiError && e.status === 401) return null; throw e; }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient();
  const q = useQuery<Me | null, ApiError>({ queryKey: qk.me, queryFn: fetchMe, staleTime: 60_000, retry: (n, e) => e.status === 0 && n < 2 });
  const me = q.data ?? null;

  const setMe = useCallback((m: Me | null) => {
    if (m?.csrf) setCsrf(m.csrf);
    const prevCompany = (qc.getQueryData(qk.me) as Me | null | undefined)?.company?.id;
    qc.setQueryData(qk.me, m);
    // firma değiştiyse firmaya ait tüm önbellek temizlenir (veri sızıntısını önler)
    if (!m || prevCompany !== m.company?.id) qc.removeQueries({ predicate: (x) => x.queryKey[0] !== 'me' && x.queryKey[0] !== 'plans' });
  }, [qc]);

  useEffect(() => onApiEvent('unauthenticated', () => setMe(null)), [setMe]);
  useEffect(() => onApiEvent('no_company', () => { void qc.invalidateQueries({ queryKey: qk.me }); }), [qc]);

  const value = useMemo<AuthCtx>(() => {
    const perms = new Set(me?.permissions ?? []);
    const feats = new Set<string>(me?.subscription?.features ?? []);
    return {
      me, loading: q.isLoading, error: q.error ?? null,
      can: (p) => perms.has(p),
      hasFeature: (f) => feats.has('*') || feats.has(f),
      writable: me?.subscription ? me.subscription.can_write && me.company?.status !== 'suspended' : true,
      setMe,
      refresh: () => qc.invalidateQueries({ queryKey: qk.me }),
      logout: async () => { try { await api.post('/auth/logout'); } finally { setMe(null); qc.clear(); } },
    };
  }, [me, q.isLoading, q.error, setMe, qc]);

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useAuth(): AuthCtx {
  const c = useContext(Ctx);
  if (!c) throw new Error('AuthProvider eksik');
  return c;
}
