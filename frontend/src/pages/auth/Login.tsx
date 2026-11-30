import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { Me } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { FormError } from '@/components/states';
import { Button, Input } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout, PasswordInput } from './AuthLayout';

export default function Login() {
  const { setMe } = useAuth();
  const nav = useNavigate();
  const [sp] = useSearchParams();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const m = useApiMutation((b: { email: string; password: string }) => api.post<Me>('/auth/login', b), {
    onSuccess: (me) => { const next = sp.get('next'); nav(next && next.startsWith('/') && !next.startsWith('//') ? next : me.company ? '/' : '/select-company', { replace: true }); setMe(me); },
  });
  const submit = (e: FormEvent) => { e.preventDefault(); m.mutate({ email: email.trim(), password }); };
  const err = m.error;
  return (
    <AuthLayout title={t.auth.loginTitle} subtitle={t.auth.loginSubtitle}
      footer={<>{t.auth.noAccount} <Link to="/register" className="font-medium link">{t.auth.registerCta}</Link></>}>
      <form onSubmit={submit} className="space-y-4" noValidate>
        {err && <FormError error={err.code === 'account_locked' ? Object.assign(err, { message: err.message || t.auth.locked }) : err} />}
        <Input label={t.auth.email} type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} error={err?.fields.email} required data-autofocus autoFocus />
        <PasswordInput label={t.auth.password} value={password} onChange={setPassword} autoComplete="current-password" error={err?.fields.password} required />
        <div className="flex justify-end"><Link to="/forgot-password" className="text-sm link">{t.auth.forgot}</Link></div>
        <Button type="submit" size="lg" className="w-full" loading={m.isPending}>{m.isPending ? t.auth.loggingIn : t.auth.login}</Button>
      </form>
    </AuthLayout>
  );
}
