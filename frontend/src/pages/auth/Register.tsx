import { useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { Me, RegisterInput } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { FormError } from '@/components/states';
import { Button, Checkbox, Input, Select } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout, PasswordInput } from './AuthLayout';

export default function Register() {
  const { setMe } = useAuth();
  const nav = useNavigate();
  const [v, setV] = useState<RegisterInput>({ name: '', email: '', password: '', company_name: '', accept_terms: false, sector: '', phone: '' });
  const [local, setLocal] = useState<Record<string, string>>({});
  const set = <K extends keyof RegisterInput>(k: K, val: RegisterInput[K]) => setV((x) => ({ ...x, [k]: val }));
  const m = useApiMutation((b: RegisterInput) => api.post<Me>('/auth/register', b), { onSuccess: (me) => { nav('/onboarding', { replace: true }); setMe(me); } });
  const submit = (e: FormEvent) => {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!v.accept_terms) errs.accept_terms = t.validation.acceptTerms;
    setLocal(errs);
    if (Object.keys(errs).length) return;
    m.mutate({ ...v, email: v.email.trim(), sector: v.sector || undefined, phone: v.phone || undefined });
  };
  const fe = { ...(m.error?.fields ?? {}), ...local };
  return (
    <AuthLayout title={t.auth.registerTitle} subtitle={t.auth.registerSubtitle}
      footer={<>{t.auth.haveAccount} <Link to="/login" className="font-medium link">{t.auth.login}</Link></>}>
      <form onSubmit={submit} className="space-y-4" noValidate>
        <FormError error={m.error} />
        <Input label={t.auth.name} autoComplete="name" value={v.name} onChange={(e) => set('name', e.target.value)} error={fe.name} required autoFocus />
        <Input label={t.auth.email} type="email" autoComplete="email" value={v.email} onChange={(e) => set('email', e.target.value)} error={fe.email} required />
        <PasswordInput label={t.auth.password} value={v.password} onChange={(x) => set('password', x)} autoComplete="new-password" error={fe.password} help={t.auth.passwordHint} required />
        <Input label={t.auth.companyName} autoComplete="organization" value={v.company_name} onChange={(e) => set('company_name', e.target.value)} error={fe.company_name} required />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Select label={t.auth.sector} value={v.sector ?? ''} onChange={(e) => set('sector', e.target.value)} placeholder={t.common.select} error={fe.sector}
            options={Object.entries(t.auth.sectors).map(([value, label]) => ({ value, label }))} />
          <Input label={<>{t.auth.phone} <span className="font-normal text-faint">({t.common.optional})</span></>} type="tel" autoComplete="tel" value={v.phone ?? ''} onChange={(e) => set('phone', e.target.value)} error={fe.phone} />
        </div>
        <Checkbox checked={v.accept_terms} onChange={(x) => set('accept_terms', x)} error={fe.accept_terms}
          label={<>{t.auth.acceptTermsA}<a href="/kvkk-aydinlatma-metni" target="_blank" rel="noopener" className="link">{t.auth.kvkkLink}</a>{t.auth.and}<a href="/kullanim-kosullari" target="_blank" rel="noopener" className="link">{t.auth.termsLink}</a>{t.auth.acceptTermsB}</>} />
        <Button type="submit" size="lg" className="w-full" loading={m.isPending}>{m.isPending ? t.auth.registering : t.auth.register}</Button>
      </form>
    </AuthLayout>
  );
}
