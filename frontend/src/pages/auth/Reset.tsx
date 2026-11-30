import { useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { CheckCircle2 } from 'lucide-react';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import { FormError } from '@/components/states';
import { Button, ButtonLink } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout, PasswordInput } from './AuthLayout';

export default function Reset() {
  const [sp] = useSearchParams();
  const token = sp.get('token') ?? '';
  const [p1, setP1] = useState('');
  const [p2, setP2] = useState('');
  const [mismatch, setMismatch] = useState(false);
  const m = useApiMutation((b: { token: string; password: string }) => api.post('/auth/reset-password', b));
  const submit = (e: FormEvent) => { e.preventDefault(); if (p1 !== p2) { setMismatch(true); return; } setMismatch(false); m.mutate({ token, password: p1 }); };
  return (
    <AuthLayout title={t.auth.resetTitle} footer={<Link to="/login" className="link">{t.auth.backToLogin}</Link>}>
      {!token ? <p className="rounded-lg bg-loss-soft p-3 text-sm text-loss" role="alert">{t.auth.missingToken}</p>
        : m.isSuccess ? (
          <div className="space-y-4"><div className="flex gap-3 rounded-xl border border-gain/30 bg-gain-soft p-4 text-sm text-gain" role="status"><CheckCircle2 className="h-5 w-5 shrink-0" />{t.auth.resetDone}</div><ButtonLink to="/login" className="w-full">{t.auth.login}</ButtonLink></div>
        ) : (
          <form onSubmit={submit} className="space-y-4" noValidate>
            <FormError error={m.error} />
            <PasswordInput label={t.auth.newPassword} value={p1} onChange={setP1} autoComplete="new-password" error={m.error?.fields.password} help={t.auth.passwordHint} required />
            <PasswordInput label={t.auth.newPasswordRepeat} value={p2} onChange={setP2} autoComplete="new-password" error={mismatch ? t.auth.mismatch : null} required />
            <Button type="submit" size="lg" className="w-full" loading={m.isPending}>{t.auth.resetCta}</Button>
          </form>
        )}
    </AuthLayout>
  );
}
