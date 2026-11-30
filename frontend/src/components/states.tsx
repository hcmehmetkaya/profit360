import { useEffect, useState, type ReactNode } from 'react';
import { AlertOctagon, Building2, Clock, Construction, Lock, ShieldOff, WifiOff, Inbox } from 'lucide-react';
import type { UseQueryResult } from '@tanstack/react-query';
import { ApiError } from '@/api/client';
import { useRequiredPlan } from '@/api/hooks';
import { t, f } from '@/i18n';
import { cx } from '@/lib/format';
import { Button, ButtonLink, SkeletonRows } from './ui';

export function EmptyState({ icon, title, body, actions, className, compact }: { icon?: ReactNode; title: ReactNode; body?: ReactNode; actions?: ReactNode; className?: string; compact?: boolean }) {
  return (
    <div className={cx('flex flex-col items-center justify-center text-center', compact ? 'px-4 py-6' : 'px-6 py-14', className)}>
      <div className={cx('flex items-center justify-center bg-accent-soft text-accent-ink', compact ? 'mb-2 h-9 w-9 rounded-xl [&>svg]:h-[18px] [&>svg]:w-[18px]' : 'mb-3 h-12 w-12 rounded-2xl ring-8 ring-accent-soft/40')}>
        {icon ?? <Inbox className="h-6 w-6" aria-hidden />}
      </div>
      <h3 className={cx('font-semibold text-ink', compact ? 'text-sm' : 'text-[15px]')}>{title}</h3>
      {body && <p className={cx('mt-1.5 max-w-md text-muted', compact ? 'text-xs' : 'text-sm')}>{body}</p>}
      {actions && <div className="mt-5 flex flex-wrap items-center justify-center gap-2">{actions}</div>}
    </div>
  );
}

/** Paket kilidi: 402 plan_limit → gereken paket + yükseltme çağrısı. */
export function LockedFeature({ feature, message, compact }: { feature?: string; message?: string; compact?: boolean }) {
  const plan = useRequiredPlan(feature);
  return (
    <EmptyState compact={compact} icon={<Lock className="h-6 w-6" aria-hidden />} title={t.errors.lockedTitle}
      body={<>{message && <span className="block mb-1">{message}</span>}{plan ? f(t.errors.lockedBody, { plan: plan.name }) : t.errors.lockedBodyGeneric}</>}
      actions={<ButtonLink to="/billing">{t.errors.upgrade}</ButtonLink>} />
  );
}

function RetryCountdown({ seconds, onRetry }: { seconds: number; onRetry?: () => void }) {
  const [s, setS] = useState(seconds);
  useEffect(() => { if (s <= 0) return; const id = setTimeout(() => setS(s - 1), 1000); return () => clearTimeout(id); }, [s]);
  return <Button variant="secondary" disabled={s > 0} onClick={onRetry}>{s > 0 ? `${t.common.retry} (${s})` : t.common.retry}</Button>;
}

/** API hatasını kullanıcıya anlaşılır biçimde gösterir. */
export function ErrorState({ error, onRetry, compact }: { error: unknown; onRetry?: () => void; compact?: boolean }) {
  const e = error instanceof ApiError ? error : new ApiError(0, 'unknown', t.errors.generic);
  if (e.status === 402) {
    if (e.extra.reason === 'subscription_inactive') return <EmptyState compact={compact} icon={<Lock className="h-6 w-6" />} title={t.errors.readOnlyTitle} body={e.message} actions={<ButtonLink to="/billing">{t.banners.renew}</ButtonLink>} />;
    return <LockedFeature feature={e.extra.feature} message={e.message} compact={compact} />;
  }
  if (e.status === 403) return <EmptyState compact={compact} icon={<ShieldOff className="h-6 w-6" />} title={t.errors.forbiddenTitle} body={e.message && e.code !== 'forbidden' ? e.message : t.errors.forbiddenBody} />;
  if (e.isNotImplemented) return <EmptyState compact={compact} icon={<Construction className="h-6 w-6" />} title={t.errors.notImplementedTitle} body={compact ? t.errors.notImplemented : t.errors.notImplementedBody} />;
  if (e.status === 409 && e.code === 'no_company') return <EmptyState compact={compact} icon={<Building2 className="h-6 w-6" />} title={t.errors.noCompanyTitle} body={e.message} actions={<ButtonLink to="/select-company">{t.auth.selectCompanyTitle}</ButtonLink>} />;
  if (e.status === 423) return <EmptyState compact={compact} icon={<Lock className="h-6 w-6" />} title={t.errors.suspendedTitle} body={e.message} />;
  if (e.status === 429) return <EmptyState compact={compact} icon={<Clock className="h-6 w-6" />} title={t.errors.rateLimitedTitle} body={f(t.errors.rateLimited, { s: e.extra.retry_after ?? 30 })} actions={<RetryCountdown seconds={Number(e.extra.retry_after ?? 30)} onRetry={onRetry} />} />;
  return (
    <EmptyState compact={compact} icon={e.status === 0 ? <WifiOff className="h-6 w-6" /> : <AlertOctagon className="h-6 w-6" />} title={t.errors.serverTitle}
      body={<>{e.message}{e.extra.request_id && <span className="mt-1 block font-mono text-xs text-faint">{f(t.errors.requestId, { id: e.extra.request_id })}</span>}</>}
      actions={onRetry && <Button variant="secondary" onClick={onRetry}>{t.common.retry}</Button>} />
  );
}

/** Sorgu durumu sarmalayıcı: iskelet → hata → boş → içerik. */
export function QueryView<T>({ q, children, skeleton, empty, isEmpty, compact }: { q: UseQueryResult<T, ApiError>; children: (d: T) => ReactNode; skeleton?: ReactNode; empty?: ReactNode; isEmpty?: (d: T) => boolean; compact?: boolean }) {
  if (q.isLoading) return <>{skeleton ?? <SkeletonRows />}</>;
  if (q.isError) return <ErrorState error={q.error} onRetry={() => q.refetch()} compact={compact} />;
  if (q.data === undefined) return <>{skeleton ?? <SkeletonRows />}</>;
  if (empty && isEmpty?.(q.data)) return <>{empty}</>;
  return <>{children(q.data)}</>;
}

/** Form genelinde gösterilen hata (alan dışı). 422'de alan hataları ayrıca alanlarda gösterilir. */
export function FormError({ error }: { error: ApiError | null | undefined }) {
  if (!error) return null;
  const hasFields = Object.keys(error.fields).length > 0;
  const msg = error.status === 429 ? f(t.errors.rateLimited, { s: error.extra.retry_after ?? 30 }) : error.status === 422 && hasFields ? t.errors.fixFields : error.isNotImplemented ? t.errors.notImplemented : error.message;
  return (
    <div role="alert" className="rounded-lg border border-loss/30 bg-loss-soft px-3 py-2 text-sm text-loss">
      {msg}
      {error.status === 402 && <> <a href="/app/billing" className="font-semibold underline">{t.errors.upgrade}</a></>}
    </div>
  );
}
