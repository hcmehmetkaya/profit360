import { Skeleton } from '@/components/ui';

export function PageSkeleton() {
  return (
    <div role="status" aria-label="Yükleniyor">
      <Skeleton className="h-7 w-56" />
      <Skeleton className="mt-2 h-4 w-96 max-w-full" />
      <div className="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {Array.from({ length: 4 }).map((_, i) => <div key={i} className="card p-4"><Skeleton className="h-3 w-24" /><Skeleton className="mt-3 h-7 w-32" /><Skeleton className="mt-3 h-3 w-16" /></div>)}
      </div>
      <div className="mt-4 card p-5"><Skeleton className="h-4 w-40" /><Skeleton className="mt-4 h-56 w-full" /></div>
    </div>
  );
}

export function KpiSkeleton({ n = 4 }: { n?: number }) {
  return (
    <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
      {Array.from({ length: n }).map((_, i) => <div key={i} className="card p-4"><Skeleton className="h-3 w-24" /><Skeleton className="mt-3 h-7 w-28" /><Skeleton className="mt-3 h-3 w-16" /></div>)}
    </div>
  );
}

export function ChartSkeleton({ h = 240 }: { h?: number }) {
  return <div className="px-5 pb-5"><Skeleton className="w-full" /><div className="skeleton w-full" style={{ height: h }} /></div>;
}
