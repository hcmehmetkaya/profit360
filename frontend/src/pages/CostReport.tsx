import { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, Plus, Trash2 } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { AdSpend, ReportDef } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { FilterBar, useStoresLite } from '@/components/FilterBar';
import { Money } from '@/components/finance';
import { ConfirmDialog, Modal, useToast } from '@/components/overlay';
import { ExportButtons, ReportView, useReportCatalog } from '@/components/ReportView';
import { ErrorState, FormError } from '@/components/states';
import { Button, Card, CardHeader, IconButton, Input, PageHeader, Select, SkeletonRows } from '@/components/ui';
import { t } from '@/i18n';
import { useGlobalFilters } from '@/lib/filters';
import { fmt, isoDate } from '@/lib/format';

type Kind = 'commissions' | 'shipping' | 'returns' | 'ads';
const REPORT: Record<Kind, string> = { commissions: 'commissions', shipping: 'shipping_costs', returns: 'returns', ads: 'ad_spend' };

/** Komisyonlar / Kargo / İadeler / Reklam: Rapor Merkezi'ndeki raporun odaklı görünümü (+ reklam gideri girişi). */
export default function CostReport({ kind }: { kind: Kind }) {
  const { filters, carry } = useGlobalFilters();
  const key = REPORT[kind];
  const cat = useReportCatalog();
  const def = asList<ReportDef>(cat.data, 'reports').find((r) => r.key === key);
  const meta = t.reportViews[kind];
  return (
    <div>
      <PageHeader title={meta.title} subtitle={meta.subtitle}
        actions={<><ExportButtons reportKey={key} filters={filters as Query} /><Link to={`/reports/${key}${carry}`} className="inline-flex items-center gap-1 text-sm link">{t.reportViews.openInReports}<ArrowUpRight className="h-3.5 w-3.5" /></Link></>} />
      <FilterBar />
      {kind === 'ads' && <AdSpends />}
      <ReportView key={key} reportKey={key} def={def} filters={filters as Query} />
    </div>
  );
}

function AdSpends() {
  const { can, writable } = useAuth();
  const { filters } = useGlobalFilters();
  const toast = useToast();
  const q = useApi<unknown>([...qk.ads.all, filters], '/ad-spends', filters as Query, { retry: false });
  const rows = asList<AdSpend>(q.data);
  const [open, setOpen] = useState(false);
  const [del, setDel] = useState<AdSpend | null>(null);
  const rm = useApiMutation((id: number) => api.del(`/ad-spends/${id}`), { invalidate: [qk.ads.all, qk.reports.all, qk.dashboard.all], onSuccess: () => { toast.success(t.common.deleted); setDel(null); } });
  const editable = can('expenses.manage') && writable;
  return (
    <Card className="mb-5 overflow-hidden">
      <CardHeader title={t.ads.list} subtitle={t.ads.help} actions={can('expenses.manage') && <Button size="sm" icon={<Plus className="h-3.5 w-3.5" />} disabled={!writable} onClick={() => setOpen(true)}>{t.ads.add}</Button>} />
      {q.isLoading ? <SkeletonRows rows={3} /> : q.isError ? <ErrorState error={q.error} compact /> : !rows.length ? <p className="px-5 pb-5 text-sm text-muted">{t.ads.empty}</p> : (
        <ul className="divide-y divide-line border-t border-line">
          {rows.slice(0, 12).map((r) => (
            <li key={r.id} className="flex items-center gap-3 px-5 py-2.5 text-sm">
              <span className="w-24 text-muted">{fmt.date(r.spend_date)}</span>
              <span className="min-w-0 flex-1 truncate"><span className="text-ink">{t.ads.channels[r.channel] ?? r.channel}</span>{r.product_name && <span className="text-faint"> · {r.product_name}</span>}{r.note && <span className="text-faint"> · {r.note}</span>}</span>
              <Money value={r.amount} className="font-medium" />
              {editable && <IconButton label={t.common.delete} onClick={() => setDel(r)}><Trash2 className="h-4 w-4" /></IconButton>}
            </li>
          ))}
        </ul>
      )}
      {open && <AdSpendModal onClose={() => setOpen(false)} />}
      <ConfirmDialog open={!!del} onClose={() => setDel(null)} danger title={t.common.delete} loading={rm.isPending} onConfirm={() => del && rm.mutate(del.id)} />
    </Card>
  );
}

function AdSpendModal({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const stores = useStoresLite();
  const [v, setV] = useState({ spend_date: isoDate(new Date()), amount: '', channel: 'marketplace', store_id: '', product_id: '', note: '' });
  const m = useApiMutation((b: unknown) => api.post('/ad-spends', b), { invalidate: [qk.ads.all, qk.reports.all, qk.dashboard.all, qk.orders.all], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); } });
  const fe = m.error?.fields ?? {};
  return (
    <Modal open onClose={onClose} title={t.ads.addTitle} description={t.ads.help}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ ...v, store_id: v.store_id ? Number(v.store_id) : undefined, product_id: v.product_id ? Number(v.product_id) : undefined, note: v.note || undefined })}>{t.common.save}</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input type="date" label={t.ads.spendDate} value={v.spend_date} onChange={(e) => setV({ ...v, spend_date: e.target.value })} error={fe.spend_date} required />
        <Input label={t.common.amount} inputMode="decimal" placeholder="0,00" value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value })} error={fe.amount} required />
        <Select label={t.ads.channel} value={v.channel} onChange={(e) => setV({ ...v, channel: e.target.value })} options={Object.entries(t.ads.channels).map(([value, label]) => ({ value, label }))} error={fe.channel} />
        <Select label={t.ads.storeOpt} value={v.store_id} onChange={(e) => setV({ ...v, store_id: e.target.value })} placeholder="—" options={stores.map((s) => ({ value: String(s.id), label: s.name }))} />
        <Input label={t.ads.productOpt} inputMode="numeric" placeholder={t.filters.productPlaceholder} value={v.product_id} onChange={(e) => setV({ ...v, product_id: e.target.value })} error={fe.product_id} />
        <Input label={t.common.note} value={v.note} onChange={(e) => setV({ ...v, note: e.target.value })} />
      </div>
    </Modal>
  );
}
