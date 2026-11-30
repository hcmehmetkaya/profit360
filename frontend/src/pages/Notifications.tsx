import { Link } from 'react-router-dom';
import { AlertTriangle, BellOff, Check, Info, X, OctagonAlert } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Alert } from '@/api/types';
import { EmptyState, ErrorState } from '@/components/states';
import { Badge, Button, Card, IconButton, PageHeader, SkeletonRows, Tabs } from '@/components/ui';
import { t } from '@/i18n';
import { useUrlState } from '@/lib/filters';
import { cx, fmt } from '@/lib/format';

export default function Notifications() {
  const u = useUrlState();
  const status = u.get('status', 'open');
  const query = status === 'open' ? { status: 'open' } : {};
  const q = useApi<unknown>(qk.alerts.list(query), '/alerts', query, { retry: false });
  const rows = asList<Alert>(q.data);
  const inv = [qk.alerts.all, qk.dashboard.all];
  const read = useApiMutation((id: number) => api.post(`/alerts/${id}/read`), { invalidate: inv });
  const dismiss = useApiMutation((id: number) => api.post(`/alerts/${id}/dismiss`), { invalidate: inv });
  const readAll = useApiMutation(() => api.post('/alerts/read-all'), { invalidate: inv });
  return (
    <div>
      <PageHeader title={t.notifications.title} subtitle={t.notifications.subtitle} actions={rows.length > 0 && <Button variant="secondary" icon={<Check className="h-4 w-4" />} loading={readAll.isPending} onClick={() => readAll.mutate(undefined)}>{t.topbar.markAllRead}</Button>} />
      <Tabs className="mb-5" value={status} onChange={(v) => u.set({ status: v })} tabs={[{ value: 'open', label: t.notifications.open }, { value: 'all', label: t.notifications.all }]} />
      <Card className="overflow-hidden">
        {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? <EmptyState icon={<BellOff className="h-6 w-6" />} title={t.notifications.empty} body={t.notifications.emptyBody} /> : (
          <ul className="divide-y divide-line">
            {rows.map((a) => {
              const Icon = a.severity === 'critical' ? OctagonAlert : a.severity === 'warning' ? AlertTriangle : Info;
              return (
                <li key={a.id} className={cx('flex gap-4 px-5 py-4', a.status === 'open' && 'bg-accent-soft/10')}>
                  <span className={cx('mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl', a.severity === 'critical' ? 'bg-loss-soft text-loss' : a.severity === 'warning' ? 'bg-warn-soft text-warn' : 'bg-info-soft text-info')}><Icon className="h-4 w-4" /></span>
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2"><span className="font-medium text-ink">{a.title}</span><Badge tone={a.severity === 'critical' ? 'red' : a.severity === 'warning' ? 'orange' : 'blue'}>{t.status.severity[a.severity] ?? a.severity}</Badge>{a.status === 'open' && <span className="h-2 w-2 rounded-full bg-accent" aria-label={t.notifications.open} />}</div>
                    {a.body && <p className="mt-1 text-sm text-muted">{a.body}</p>}
                    <div className="mt-2 flex flex-wrap items-center gap-3 text-xs">
                      <span className="text-faint">{fmt.dateTime(a.created_at)}</span>
                      {a.action_url && <Link to={a.action_url.replace(/^\/app/, '')} onClick={() => a.status === 'open' && read.mutate(a.id)} className="font-medium link">{t.notifications.goTo} →</Link>}
                      {a.status === 'open' && <button type="button" className="text-muted hover:text-ink" onClick={() => read.mutate(a.id)}>{t.notifications.markRead}</button>}
                    </div>
                  </div>
                  <IconButton label={t.notifications.dismiss} onClick={() => dismiss.mutate(a.id)}><X className="h-4 w-4" /></IconButton>
                </li>
              );
            })}
          </ul>
        )}
      </Card>
    </div>
  );
}
