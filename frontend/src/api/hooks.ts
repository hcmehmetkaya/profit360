import { useMutation, useQuery, useQueryClient, type UseQueryOptions } from '@tanstack/react-query';
import { api, ApiError, type Query } from './client';
import type { Plan, FeatureKey } from './types';

/**
 * React Query anahtarları — kaynak başına bir kök. Geçersiz kılma kök anahtarla yapılır
 * (ör. maliyet değişince `qk.products.all` + `qk.orders.all` + `qk.dashboard.all`).
 */
export const qk = {
  me: ['me'] as const,
  plans: ['plans'] as const,
  company: { all: ['company'] as const, rules: ['company', 'rules'] as const },
  users: { all: ['users'] as const },
  stores: { all: ['stores'] as const, runs: (id: number) => ['stores', id, 'runs'] as const, marketplaces: ['marketplaces'] as const, status: ['stores', 'status'] as const },
  imports: { all: ['imports'] as const, one: (id: number) => ['imports', id] as const },
  products: { all: ['products'] as const, list: (q: Query) => ['products', 'list', q] as const, one: (id: number) => ['products', id] as const, costs: (id: number) => ['products', id, 'costs'] as const },
  costs: { all: ['costs'] as const, missing: (q: Query) => ['costs', 'missing', q] as const, changes: (q: Query) => ['costs', 'changes', q] as const },
  orders: { all: ['orders'] as const, list: (q: Query) => ['orders', 'list', q] as const, one: (id: number) => ['orders', id] as const },
  dashboard: { all: ['dashboard'] as const, part: (part: string, q: Query) => ['dashboard', part, q] as const },
  reports: { all: ['reports'] as const, catalog: ['reports', 'catalog'] as const, one: (key: string, q: Query) => ['reports', key, q] as const },
  expenses: { all: ['expenses'] as const, categories: ['expenses', 'categories'] as const },
  ads: { all: ['ad-spends'] as const },
  pricing: { defaults: (id: number) => ['pricing', 'defaults', id] as const },
  settlements: { all: ['settlements'] as const, part: (part: string, q: Query) => ['settlements', part, q] as const },
  alerts: { all: ['alerts'] as const, list: (q: Query) => ['alerts', 'list', q] as const, settings: ['alerts', 'settings'] as const },
  onboarding: ['onboarding'] as const,
  billing: { all: ['billing'] as const },
  support: { all: ['support'] as const },
  search: (q: string) => ['search', q] as const,
  admin: (part: string, q?: Query) => ['admin', part, q ?? {}] as const,
};

/** GET ucu için ortak sorgu: 404/402/403 tekrar denenmez (eksik uç ya da yetki — tekrar denemek anlamsız). */
export function useApi<T>(key: readonly unknown[], path: string | null, query?: Query, opts: Partial<UseQueryOptions<T, ApiError>> = {}) {
  return useQuery<T, ApiError>({
    queryKey: key,
    queryFn: ({ signal }) => api.get<T>(path!, query, { signal }),
    enabled: path !== null && (opts.enabled ?? true),
    ...opts,
  });
}

export function useInvalidate() {
  const qc = useQueryClient();
  return (...keys: (readonly unknown[])[]) => Promise.all(keys.map((k) => qc.invalidateQueries({ queryKey: k })));
}

/** Yazma işlemi: hata `ApiError` olarak döner; 422 alan hataları formlarda `error.fields` ile gösterilir. */
export function useApiMutation<TIn, TOut = unknown>(fn: (input: TIn) => Promise<TOut>, opts: { invalidate?: (readonly unknown[])[]; onSuccess?: (out: TOut, input: TIn) => void } = {}) {
  const inv = useInvalidate();
  return useMutation<TOut, ApiError, TIn>({
    mutationFn: fn,
    onSuccess: async (out, input) => { if (opts.invalidate) await inv(...opts.invalidate); opts.onSuccess?.(out, input); },
  });
}

export function usePlans() {
  return useApi<{ plans: Plan[] }>(qk.plans, '/billing/plans', undefined, { staleTime: 10 * 60_000 });
}

/** Bir özelliği içeren en düşük paket (kilitli ekranlarda "X ve üzeri paketlerde" demek için). */
export function useRequiredPlan(feature: FeatureKey | string | undefined): Plan | null {
  const { data } = usePlans();
  if (!feature || !data) return null;
  return data.plans.find((p) => (p.features as string[]).includes(feature)) ?? null;
}
