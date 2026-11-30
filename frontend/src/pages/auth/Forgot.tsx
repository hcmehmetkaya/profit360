import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { MailCheck } from 'lucide-react';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import { FormError } from '@/components/states';
import { Button, Input } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout } from './AuthLayout';

export default function Forgot() {
  const [email, setEmail] = useState('');
  const m = useApiMutation((b: { email: string }) => api.post<{ message?: string }>('/auth/forgot-password', b));
  const submit = (e: FormEvent) => { e.preventDefault(); m.mutate({ email: email.trim() }); };
  return (
    <AuthLayout title={t.auth.forgotTitle} subtitle={t.auth.forgotSubtitle} footer={<Link to="/login" className="link">{t.auth.backToLogin}</Link>}>
      {m.isSuccess ? (
        <div className="flex gap-3 rounded-xl border border-gain/30 bg-gain-soft p-4 text-sm text-gain" role="status"><MailCheck className="h-5 w-5 shrink-0" />{m.data?.message || t.auth.forgotSent}</div>
      ) : (
        <form onSubmit={submit} className="space-y-4" noValidate>
          <FormError error={m.error} />
          <Input label={t.auth.email} type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} error={m.error?.fields.email} required autoFocus />
          <Button type="submit" size="lg" className="w-full" loading={m.isPending}>{t.auth.sendLink}</Button>
        </form>
      )}
    </AuthLayout>
  );
}
