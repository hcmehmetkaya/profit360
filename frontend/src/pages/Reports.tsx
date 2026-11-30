import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ArrowLeft, FileBarChart, Lock, Search } from 'lucide-react';
import { asList, type Query } from '@/api/client';
import type { FeatureKey, ReportDef } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { FilterBar } from '@/components/FilterBar';
import { ExportButtons, ReportView, useReportCatalog } from '@/components/ReportView';
import { EmptyState, ErrorState, LockedFeature } from '@/components/states';
import { Badge, Card, PageHeader, Segmented, Skeleton } from '@/components/ui';
import { t } from '@/i18n';
import { useGlobalFilters, useUrlState } from '@/lib/filters';

export default function Reports() {
  const { key } = useParams();
  return key ? <ReportDetail reportKey={key} /> : <Catalog />;
}

function Catalog() {
  const q = useReportCatalog();
  const { carry } = useGlobalFilters();
  const { hasFeature } = useAuth();
  const [s, setS] = useState('');
  const all = asList<ReportDef>(q.data, 'reports');
  const list = all.filter((r) => !s || `${r.name} ${r.description}`.toLocaleLowerCase('tr-TR').includes(s.toLocaleLowerCase('tr-TR')));
  const groups = [...new Set(list.map((r) => r.group))];
  return (
    <div>
      <PageHeader title={t.reports.title} subtitle={t.reports.subtitle}
        actions={<div className="relative"><Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-faint" /><input aria-label={t.reports.search} placeholder={t.reports.search} className="input h-9 w-64 pl-9 text-[13px]" value={s} onChange={(e) => setS(e.target.value)} /></div>} />
      {q.isLoading ? <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">{Array.from({ length: 8 }).map((_, i) => <Skeleton key={i} className="h-28" />)}</div>
        : q.isError ? <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>
        : !all.length ? <Card><EmptyState icon={<FileBarChart className="h-6 w-6" />} title={t.reports.empty} /></Card>
        : groups.map((g) => (
          <section key={g} className="mb-7">
            <h2 className="mb-3 text-xs font-semibold uppercase tracking-[0.12em] text-muted">{t.reports.groups[g] ?? g}</h2>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
              {list.filter((r) => r.group === g).map((r) => {
                const locked = r.feature && !hasFeature(r.feature as FeatureKey);
                return (
                  <Link key={r.key} to={`/reports/${r.key}${carry}`} className="card group flex flex-col p-4 transition hover:-translate-y-0.5 hover:border-accent/40 hover:shadow-pop">
                    <div className="flex items-start justify-between gap-2">
                      <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-accent-soft text-accent-ink"><FileBarChart className="h-4 w-4" /></span>
                      {locked ? <Badge icon={<Lock className="h-3 w-3" />}>{t.reports.advanced}</Badge> : r.feature === 'reports_advanced' && <Badge tone="accent">{t.reports.advanced}</Badge>}
                    </div>
                    <h3 className="mt-3 font-semibold text-ink group-hover:text-accent-strong dark:group-hover:text-accent">{r.name}</h3>
                    <p className="mt-1 line-clamp-2 text-xs text-muted">{r.description}</p>
                  </Link>
                );
              })}
            </div>
          </section>
        ))}
    </div>
  );
}

function ReportDetail({ reportKey }: { reportKey: string }) {
  const q = useReportCatalog();
  const { filters, carry } = useGlobalFilters();
  const { hasFeature } = useAuth();
  const u = useUrlState();
  const gran = u.get('granularity', 'day');
  const def = asList<ReportDef>(q.data, 'reports').find((r) => r.key === reportKey);
  const query: Query = { ...filters, granularity: gran };
  const locked = def?.feature && !hasFeature(def.feature as FeatureKey);
  return (
    <div>
      <Link to={`/reports${carry}`} className="mb-3 inline-flex items-center gap-1 text-sm text-muted hover:text-ink"><ArrowLeft className="h-4 w-4" />{t.reports.back}</Link>
      <PageHeader title={def?.name ?? reportKey} subtitle={def?.description} actions={!locked && <ExportButtons reportKey={reportKey} filters={query} />} />
      <FilterBar extra={<Segmented label={t.filters.granularity} value={gran} onChange={(v) => u.set({ granularity: v })} options={[{ value: 'day', label: t.filters.day }, { value: 'week', label: t.filters.week }, { value: 'month', label: t.filters.month }]} />} />
      {locked ? <Card><LockedFeature feature={def!.feature!} /></Card> : <ReportView reportKey={reportKey} def={def} filters={query} />}
    </div>
  );
}
