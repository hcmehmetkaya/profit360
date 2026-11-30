import { useState, type FormEvent } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Building2, ChevronRight, FlaskConical } from 'lucide-react';
import { api } from '@/api/client';
import { useApiMutation } from '@/api/hooks';
import type { Me } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { useToast } from '@/components/overlay';
import { FormError } from '@/components/states';
import { Badge, Button, Input, Select } from '@/components/ui';
import { t } from '@/i18n';
import { AuthLayout } from './AuthLayout';

export default function SelectCompany() {
  const { me, setMe, logout } = useAuth();
  const nav = useNavigate();
  const toast = useToast();
  const [sp] = useSearchParams();
  const [creating, setCreating] = useState(sp.get('new') === '1' || !me?.companies.length);
  const [name, setName] = useState('');
  const [sector, setSector] = useState('');
  const sw = useApiMutation((id: number) => api.post<Me>('/companies/switch', { company_id: id }), { onSuccess: (m) => { setMe(m); nav('/', { replace: true }); } });
  const create = useApiMutation((b: { name: string; sector?: string }) => api.post<Me>('/companies', b), { onSuccess: (m) => { setMe(m); toast.success(t.auth.companyCreated); nav('/onboarding', { replace: true }); } });
  const demo = useApiMutation(() => api.post<Me>('/demo/start'), { onSuccess: (m) => { setMe(m); nav('/', { replace: true }); } });
  const submit = (e: FormEvent) => { e.preventDefault(); create.mutate({ name: name.trim(), sector: sector || undefined }); };
  return (
    <AuthLayout title={creating ? t.auth.createCompany : t.auth.selectCompanyTitle} subtitle={t.auth.selectCompanySubtitle}
      footer={<button type="button" className="link" onClick={() => void logout().then(() => nav('/login'))}>{t.topbar.logout}</button>}>
      {!creating && (
        <div className="space-y-2">
          <FormError error={sw.error} />
          {me?.companies.map((c) => (
            <button key={c.id} type="button" disabled={sw.isPending} onClick={() => sw.mutate(c.id)}
              className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-left shadow-card transition hover:border-accent/50 hover:bg-subtle">
              <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-subtle text-muted">{c.is_demo ? <FlaskConical className="h-4 w-4 text-warn" /> : <Building2 className="h-4 w-4" />}</span>
              <span className="min-w-0 flex-1"><span className="block truncate font-medium text-ink">{c.name}</span><span className="text-xs text-muted">{t.roles[c.role] ?? c.role}</span></span>
              {c.status === 'suspended' && <Badge tone="red">{t.banners.suspendedShort}</Badge>}
              <ChevronRight className="h-4 w-4 text-faint" />
            </button>
          ))}
          <Button variant="secondary" className="mt-3 w-full" onClick={() => setCreating(true)}>{t.auth.createCompany}</Button>
        </div>
      )}
      {creating && (
        <form onSubmit={submit} className="space-y-4" noValidate>
          <FormError error={create.error} />
          <Input label={t.auth.companyName} value={name} onChange={(e) => setName(e.target.value)} error={create.error?.fields.name} required autoFocus />
          <Select label={t.auth.sector} value={sector} onChange={(e) => setSector(e.target.value)} placeholder={t.common.select} options={Object.entries(t.auth.sectors).map(([value, label]) => ({ value, label }))} />
          <Button type="submit" size="lg" className="w-full" loading={create.isPending}>{t.common.create}</Button>
          {!!me?.companies.length && <Button variant="ghost" className="w-full" onClick={() => setCreating(false)}>{t.common.back}</Button>}
        </form>
      )}
      <div className="mt-6 border-t border-line pt-5 text-center">
        <p className="text-xs uppercase tracking-wide text-faint">{t.auth.orDemo}</p>
        <Button variant="outline" className="mt-3 w-full" icon={<FlaskConical className="h-4 w-4" />} loading={demo.isPending} onClick={() => demo.mutate(undefined)}>{t.auth.tryDemo}</Button>
        {demo.error && <div className="mt-3"><FormError error={demo.error} /></div>}
      </div>
    </AuthLayout>
  );
}
