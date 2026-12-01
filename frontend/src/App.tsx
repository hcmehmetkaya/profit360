import { Component, lazy, Suspense, useEffect, useState, type ReactNode } from 'react';
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError, onApiEvent } from '@/api/client';
import { AuthProvider, useAuth } from '@/auth/AuthContext';
import { ToastProvider } from '@/components/overlay';
import { EmptyState } from '@/components/states';
import { Button, ButtonLink, Spinner } from '@/components/ui';
import { AppShell } from '@/layout/AppShell';
import { PageSkeleton } from '@/layout/PageSkeleton';
import { MaintenancePage } from '@/pages/Maintenance';
import { ThemeProvider } from '@/lib/theme';
import { t } from '@/i18n';
import { AlertOctagon, Compass } from 'lucide-react';

// Rota bazlı kod bölme
const Login = lazy(() => import('@/pages/auth/Login'));
const Register = lazy(() => import('@/pages/auth/Register'));
const Forgot = lazy(() => import('@/pages/auth/Forgot'));
const Reset = lazy(() => import('@/pages/auth/Reset'));
const VerifyEmail = lazy(() => import('@/pages/auth/VerifyEmail'));
const AcceptInvite = lazy(() => import('@/pages/auth/AcceptInvite'));
const SelectCompany = lazy(() => import('@/pages/auth/SelectCompany'));
const Dashboard = lazy(() => import('@/pages/Dashboard'));
const Orders = lazy(() => import('@/pages/Orders'));
const Products = lazy(() => import('@/pages/Products'));
const Costs = lazy(() => import('@/pages/Costs'));
const Profitability = lazy(() => import('@/pages/Profitability'));
const Marketplaces = lazy(() => import('@/pages/Marketplaces'));
const CostReport = lazy(() => import('@/pages/CostReport'));
const Expenses = lazy(() => import('@/pages/Expenses'));
const Pricing = lazy(() => import('@/pages/Pricing'));
const Promotions = lazy(() => import('@/pages/Promotions'));
const Buybox = lazy(() => import('@/pages/Buybox'));
const Settlements = lazy(() => import('@/pages/Settlements'));
const Reports = lazy(() => import('@/pages/Reports'));
const Notifications = lazy(() => import('@/pages/Notifications'));
const Settings = lazy(() => import('@/pages/settings/Settings'));
const Billing = lazy(() => import('@/pages/Billing'));
const Onboarding = lazy(() => import('@/pages/Onboarding'));
const Admin = lazy(() => import('@/pages/admin/Admin'));

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: false,
      retry: (n, e) => { const s = e instanceof ApiError ? e.status : 0; return (s === 0 || s >= 500) && s !== 503 && n < 2; },
    },
  },
});

function FullScreenSpinner() {
  return <div className="flex h-full min-h-screen items-center justify-center"><Spinner className="h-7 w-7" /></div>;
}

function RequireAuth({ children, needCompany = true }: { children: ReactNode; needCompany?: boolean }) {
  const { me, loading, error } = useAuth();
  const loc = useLocation();
  if (loading) return <FullScreenSpinner />;
  if (error && !me) return <div className="p-6"><EmptyState icon={<AlertOctagon className="h-6 w-6" />} title={t.errors.serverTitle} body={error.message} actions={<Button onClick={() => window.location.reload()}>{t.errors.reload}</Button>} /></div>;
  if (!me) return <Navigate to={`/login?next=${encodeURIComponent(loc.pathname + loc.search)}`} replace />;
  if (needCompany && !me.company) return <Navigate to="/select-company" replace />;
  return <>{children}</>;
}

function GuestOnly({ children }: { children: ReactNode }) {
  const { me, loading } = useAuth();
  const loc = useLocation();
  if (loading) return <FullScreenSpinner />;
  if (me) {
    const next = new URLSearchParams(loc.search).get('next');
    return <Navigate to={next && next.startsWith('/') && !next.startsWith('//') ? next : '/'} replace />;
  }
  return <>{children}</>;
}

function RequireSuperadmin({ children }: { children: ReactNode }) {
  const { me } = useAuth();
  if (!me?.user.is_superadmin) return <Navigate to="/" replace />;
  return <>{children}</>;
}

/** Arayüz hatası tüm uygulamayı düşürmesin. */
class ErrorBoundary extends Component<{ children: ReactNode }, { err: Error | null }> {
  state = { err: null as Error | null };
  static getDerivedStateFromError(err: Error) { return { err }; }
  render() {
    if (this.state.err) return <div className="p-6"><EmptyState icon={<AlertOctagon className="h-6 w-6" />} title={t.errors.crashTitle} body={t.errors.crashBody} actions={<Button onClick={() => window.location.reload()}>{t.errors.reload}</Button>} /></div>;
    return this.props.children;
  }
}

function NotFound() {
  return <EmptyState icon={<Compass className="h-6 w-6" />} title={t.errors.notFoundTitle} body={t.errors.notFoundBody} actions={<ButtonLink to="/">{t.errors.goHome}</ButtonLink>} />;
}

function Root() {
  const [maintenance, setMaintenance] = useState<string | null>(null);
  useEffect(() => onApiEvent('maintenance', (e) => setMaintenance(e.message)), []);
  if (maintenance !== null) return <MaintenancePage message={maintenance} onRetry={() => { setMaintenance(null); void queryClient.invalidateQueries(); }} />;
  const S = (el: ReactNode) => <Suspense fallback={<FullScreenSpinner />}>{el}</Suspense>;
  return (
    <Routes>
      <Route path="/login" element={S(<GuestOnly><Login /></GuestOnly>)} />
      <Route path="/register" element={S(<GuestOnly><Register /></GuestOnly>)} />
      <Route path="/forgot-password" element={S(<GuestOnly><Forgot /></GuestOnly>)} />
      <Route path="/reset-password" element={S(<Reset />)} />
      <Route path="/verify-email" element={S(<VerifyEmail />)} />
      <Route path="/accept-invite" element={S(<AcceptInvite />)} />
      <Route path="/select-company" element={S(<RequireAuth needCompany={false}><SelectCompany /></RequireAuth>)} />
      <Route path="/admin/*" element={S(<RequireAuth needCompany={false}><RequireSuperadmin><Admin /></RequireSuperadmin></RequireAuth>)} />
      <Route element={<RequireAuth><AppShell /></RequireAuth>}>
        <Route index element={<Dashboard />} />
        <Route path="orders" element={<Orders />} />
        <Route path="products" element={<Products />} />
        <Route path="costs" element={<Costs />} />
        <Route path="profitability" element={<Profitability />} />
        <Route path="marketplaces" element={<Marketplaces />} />
        <Route path="commissions" element={<CostReport kind="commissions" />} />
        <Route path="shipping" element={<CostReport kind="shipping" />} />
        <Route path="returns" element={<CostReport kind="returns" />} />
        <Route path="ads" element={<CostReport kind="ads" />} />
        <Route path="expenses" element={<Expenses />} />
        <Route path="pricing" element={<Pricing />} />
        <Route path="promotions" element={<Promotions />} />
        <Route path="buybox" element={<Buybox />} />
        <Route path="settlements" element={<Settlements />} />
        <Route path="reports" element={<Reports />} />
        <Route path="reports/:key" element={<Reports />} />
        <Route path="notifications" element={<Notifications />} />
        <Route path="settings" element={<Settings />} />
        <Route path="billing" element={<Billing />} />
        <Route path="onboarding" element={<Onboarding />} />
        <Route path="*" element={<NotFound />} />
      </Route>
    </Routes>
  );
}

export function App() {
  return (
    <ErrorBoundary>
      <ThemeProvider>
        <QueryClientProvider client={queryClient}>
          <BrowserRouter basename="/app">
            <ToastProvider>
              <AuthProvider>
                <Suspense fallback={<PageSkeleton />}><Root /></Suspense>
              </AuthProvider>
            </ToastProvider>
          </BrowserRouter>
        </QueryClientProvider>
      </ThemeProvider>
    </ErrorBoundary>
  );
}
