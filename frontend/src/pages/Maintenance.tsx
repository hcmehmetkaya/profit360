import { Wrench } from 'lucide-react';
import { Logo } from '@/components/Logo';
import { Button } from '@/components/ui';
import { t } from '@/i18n';

export function MaintenancePage({ message, onRetry }: { message?: string; onRetry: () => void }) {
  return (
    <div className="flex min-h-screen flex-col items-center justify-center bg-navy-900 px-6 text-center text-white">
      <Logo light className="mb-10" />
      <div className="mb-5 flex h-14 w-14 items-center justify-center rounded-2xl bg-accent/15 text-accent ring-8 ring-accent/5"><Wrench className="h-7 w-7" /></div>
      <h1 className="text-2xl font-semibold tracking-tight">{t.maintenance.title}</h1>
      <p className="mt-3 max-w-md text-slate-300">{message || t.maintenance.body}</p>
      <Button className="mt-8" onClick={onRetry}>{t.maintenance.retry}</Button>
    </div>
  );
}
