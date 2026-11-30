import { useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { CheckCircle2, XCircle } from 'lucide-react';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import { useAuth } from '@/auth/AuthContext';
import { ButtonLink, Spinner } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout } from './AuthLayout';

export default function VerifyEmail() {
  const [sp] = useSearchParams();
  const token = sp.get('token') ?? '';
  const { me, refresh } = useAuth();
  const m = useApiMutation((b: { token: string }) => api.post('/auth/verify-email', b), { onSuccess: () => void refresh() });
  const fired = useRef(false);
  useEffect(() => { if (token && !fired.current) { fired.current = true; m.mutate({ token }); } }, [token, m]);
  return (
    <AuthLayout title={t.auth.verifyTitle}>
      {!token ? <p className="rounded-lg bg-loss-soft p-3 text-sm text-loss" role="alert">{t.auth.missingToken}</p>
        : m.isPending || m.isIdle ? <div className="flex items-center gap-3 text-sm text-muted" role="status"><Spinner />{t.auth.verifying}</div>
        : m.isSuccess ? <div className="space-y-5"><div className="flex gap-3 rounded-xl border border-gain/30 bg-gain-soft p-4 text-sm text-gain" role="status"><CheckCircle2 className="h-5 w-5 shrink-0" />{t.auth.verified}</div><ButtonLink to={me ? '/' : '/login'} className="w-full">{me ? t.auth.continue : t.auth.login}</ButtonLink></div>
        : <div className="space-y-5"><div className="flex gap-3 rounded-xl border border-loss/30 bg-loss-soft p-4 text-sm text-loss" role="alert"><XCircle className="h-5 w-5 shrink-0" />{m.error?.message || t.auth.verifyFailed}</div><ButtonLink to={me ? '/' : '/login'} variant="secondary" className="w-full">{me ? t.auth.continue : t.auth.login}</ButtonLink></div>}
    </AuthLayout>
  );
}
