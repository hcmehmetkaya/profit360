import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { CheckCircle2, FlaskConical, PartyPopper } from 'lucide-react';
import { api } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Company, Me, Onboarding as OnboardingT, OnboardingStep } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { ImportWizard } from '@/components/ImportWizard';
import { useToast } from '@/components/overlay';
import { FormError } from '@/components/states';
import { Button, ButtonLink, Card, Input, PageHeader, Progress, Select } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx } from '@/lib/format';

const KEYS: OnboardingStep['key'][] = ['company', 'store', 'import', 'costs', 'report'];

export default function Onboarding() {
  const { me, setMe } = useAuth();
  const nav = useNavigate();
  const q = useApi<OnboardingT>(qk.onboarding, '/onboarding', undefined, { retry: false });
  // Uç yoksa (404) adımlar yine gösterilir; tamamlanma durumu bilinmez.
  const steps: OnboardingStep[] = q.data?.steps?.length ? q.data.steps : KEYS.map((k) => ({ key: k, label: t.onboarding.steps[k].label, done: false, url: null }));
  const percent = q.data?.percent ?? 0;
  const firstOpen = steps.findIndex((s) => !s.done);
  const [active, setActive] = useState(Math.max(0, firstOpen));
  useEffect(() => { if (q.data) setActive(Math.max(0, q.data.steps.findIndex((s) => !s.done))); }, [q.data]);
  const demo = useApiMutation(() => api.post<Me>('/demo/start'), { onSuccess: (m) => { setMe(m); nav('/'); } });
  const allDone = q.data && percent >= 100;

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title={t.onboarding.title} subtitle={t.onboarding.subtitle} />
      <Card className="mb-5 p-5">
        <div className="flex items-center justify-between text-sm"><span className="font-medium">{me?.company?.name}</span><span className="font-semibold tabular text-accent-strong dark:text-accent">{f(t.onboarding.progress, { p: Math.round(percent) })}</span></div>
        <Progress value={percent} className="mt-2" />
      </Card>
      {allDone && (
        <Card className="mb-5 p-6 text-center">
          <PartyPopper className="mx-auto h-10 w-10 text-accent" />
          <h2 className="mt-3 text-lg font-semibold">{t.onboarding.finishTitle}</h2>
          <p className="mt-1 text-sm text-muted">{t.onboarding.finishBody}</p>
          <ButtonLink to="/" className="mt-4">{t.onboarding.toDashboard}</ButtonLink>
        </Card>
      )}
      <ol className="space-y-3">
        {steps.map((s, i) => {
          const open = i === active;
          const meta = t.onboarding.steps[s.key] ?? { label: s.label, body: '' };
          return (
            <li key={s.key} className={cx('card overflow-hidden transition', open && 'ring-2 ring-accent/30')}>
              <button type="button" onClick={() => setActive(i)} aria-expanded={open} className="flex w-full items-center gap-4 px-5 py-4 text-left">
                <span className={cx('flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-semibold', s.done ? 'bg-accent text-white dark:text-navy-950' : open ? 'bg-navy-800 text-white dark:bg-navy-600' : 'bg-subtle text-muted')}>
                  {s.done ? <CheckCircle2 className="h-4 w-4" /> : i + 1}
                </span>
                <span className="min-w-0 flex-1"><span className="block font-semibold text-ink">{s.label || meta.label}</span><span className="block text-sm text-muted">{meta.body}</span></span>
                {s.done && <span className="text-xs font-medium text-gain">{t.onboarding.done}</span>}
              </button>
              {open && (
                <div className="border-t border-line bg-subtle/40 px-5 py-5">
                  {s.key === 'company' && <CompanyStep onDone={() => setActive(1)} />}
                  {s.key === 'store' && <ButtonLink to="/marketplaces">{t.marketplaces.connect}</ButtonLink>}
                  {s.key === 'import' && <div className="rounded-xl bg-surface p-4"><ImportWizard defaultKind="products" /></div>}
                  {s.key === 'costs' && <ButtonLink to="/costs">{t.onboarding.go}</ButtonLink>}
                  {s.key === 'report' && <ButtonLink to="/">{t.onboarding.toDashboard}</ButtonLink>}
                </div>
              )}
            </li>
          );
        })}
      </ol>
      {!me?.company?.is_demo && (
        <Card className="mt-6 flex flex-col items-start gap-4 bg-navy-900 p-6 text-white sm:flex-row sm:items-center dark:bg-navy-850">
          <FlaskConical className="h-8 w-8 shrink-0 text-amber-300" />
          <div className="flex-1"><h2 className="font-semibold">{t.onboarding.demoTitle}</h2><p className="mt-1 text-sm text-slate-300">{t.onboarding.demoBody}</p></div>
          <Button loading={demo.isPending} onClick={() => demo.mutate(undefined)}>{t.onboarding.demoCta}</Button>
        </Card>
      )}
      {demo.error && <div className="mt-3"><FormError error={demo.error} /></div>}
    </div>
  );
}

function CompanyStep({ onDone }: { onDone: () => void }) {
  const toast = useToast();
  const { refresh } = useAuth();
  const q = useApi<{ company: Company }>(qk.company.all, '/company', undefined, { retry: false });
  const [v, setV] = useState<Partial<Company>>({});
  useEffect(() => { if (q.data?.company) setV(q.data.company); }, [q.data]);
  const m = useApiMutation((b: Partial<Company>) => api.put('/company', b), { invalidate: [qk.company.all, qk.onboarding], onSuccess: () => { toast.success(t.common.changesSaved); void refresh(); onDone(); } });
  const fe = m.error?.fields ?? {};
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <div className="sm:col-span-2"><FormError error={m.error} /></div>
      <Input label={t.settings.company.name} value={v.name ?? ''} onChange={(e) => setV({ ...v, name: e.target.value })} error={fe.name} />
      <Select label={t.settings.company.sector} value={v.sector ?? ''} onChange={(e) => setV({ ...v, sector: e.target.value as Company['sector'] })} placeholder={t.common.select} options={Object.entries(t.auth.sectors).map(([value, label]) => ({ value, label }))} />
      <Input label={t.settings.company.legal} value={v.legal_name ?? ''} onChange={(e) => setV({ ...v, legal_name: e.target.value })} error={fe.legal_name} />
      <Input label={t.settings.company.taxNo} inputMode="numeric" value={v.tax_no ?? ''} onChange={(e) => setV({ ...v, tax_no: e.target.value })} error={fe.tax_no} />
      <div className="sm:col-span-2"><Button loading={m.isPending} onClick={() => m.mutate({ name: v.name, sector: v.sector, legal_name: v.legal_name, tax_no: v.tax_no })}>{t.common.save}</Button></div>
    </div>
  );
}
