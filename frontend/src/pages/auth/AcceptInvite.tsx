import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { Me } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { FormError } from '@/components/states';
import { Button, ButtonLink, Input } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout, PasswordInput } from './AuthLayout';

export default function AcceptInvite() {
  const [sp] = useSearchParams();
  const token = sp.get('token') ?? '';
  const { me, setMe } = useAuth();
  const nav = useNavigate();
  const [name, setName] = useState('');
  const [password, setPassword] = useState('');
  const m = useApiMutation((b: { token: string; name?: string; password?: string }) => api.post<Me>('/invitations/accept', b), { onSuccess: (x) => { setMe(x); nav('/', { replace: true }); } });
  const submit = (e: FormEvent) => { e.preventDefault(); m.mutate(me ? { token } : { token, name, password }); };
  const loginRequired = m.error?.code === 'login_required';
  return (
    <AuthLayout title={t.auth.inviteTitle} subtitle={me ? t.auth.inviteLoggedIn : t.auth.inviteSubtitle}
      footer={!me && <>{t.auth.haveAccount} <Link to={`/login?next=${encodeURIComponent(`/accept-invite?token=${token}`)}`} className="font-medium link">{t.auth.login}</Link></>}>
      {!token ? <p className="rounded-lg bg-loss-soft p-3 text-sm text-loss" role="alert">{t.auth.missingToken}</p> : loginRequired ? (
        <div className="space-y-4"><p className="rounded-lg bg-info-soft p-3 text-sm text-info" role="alert">{t.auth.inviteLoginRequired}</p>
          <ButtonLink to={`/login?next=${encodeURIComponent(`/accept-invite?token=${token}`)}`} className="w-full">{t.auth.login}</ButtonLink></div>
      ) : (
        <form onSubmit={submit} className="space-y-4" noValidate>
          <FormError error={m.error} />
          {!me && <>
            <Input label={t.auth.name} autoComplete="name" value={name} onChange={(e) => setName(e.target.value)} error={m.error?.fields.name} required autoFocus />
            <PasswordInput label={t.auth.password} value={password} onChange={setPassword} autoComplete="new-password" error={m.error?.fields.password} help={t.auth.passwordHint} required />
          </>}
          {me && <p className="text-sm text-muted">{me.user.email}</p>}
          <Button type="submit" size="lg" className="w-full" loading={m.isPending}>{t.auth.acceptInvite}</Button>
        </form>
      )}
    </AuthLayout>
  );
}
