import { useMemo, useState } from 'react';
import { History, Lock, Wrench } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { CostComponentKey, CostInput, CostVersion } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { Money } from './finance';
import { Modal, useToast } from './overlay';
import { ErrorState, FormError } from './states';
import { Badge, Button, Input, SkeletonRows, Textarea } from './ui';
import { t, f } from '@/i18n';
import { cx, fmt, isoDate } from '@/lib/format';

export const TRADE_COMPONENTS: CostComponentKey[] = ['purchase', 'packaging', 'freight', 'customs'];
export const PRODUCTION_COMPONENTS: CostComponentKey[] = ['raw_material', 'labor', 'energy', 'waste', 'overhead'];

/** "1.234,56" ya da "1234.56" → sayı (gösterim için; sunucu ayrıca Money::parse uygular). */
/** "Tüm geçmiş" düzeltmesi: ilk maliyetle aynı başlangıç tarihi (backend: is_correction + yeniden hesap) */
const ALL_HISTORY = '2000-01-01';

export function parseTr(v: string): number | null {
  const s = v.trim();
  if (!s) return null;
  const n = Number(s.includes(',') ? s.replace(/\./g, '').replace(',', '.') : s);
  return Number.isFinite(n) ? n : null;
}

export function CostTimeline({ productId }: { productId: number }) {
  const q = useApi<unknown>(qk.products.costs(productId), `/products/${productId}/costs`, undefined, { retry: false });
  if (q.isLoading) return <SkeletonRows rows={3} cols={3} />;
  if (q.isError) return <ErrorState error={q.error} compact onRetry={() => q.refetch()} />;
  const rows = asList<CostVersion>(q.data, 'costs');
  if (!rows.length) return <p className="py-6 text-center text-sm text-muted">{t.costs.timelineEmpty}</p>;
  return (
    <ol className="relative ml-2 border-l border-line">
      {rows.map((c, i) => (
        <li key={c.id} className="relative pb-5 pl-5 last:pb-0">
          <span className={cx('absolute -left-[5px] top-1.5 h-2.5 w-2.5 rounded-full ring-4 ring-surface', i === 0 ? 'bg-accent' : c.is_correction ? 'bg-warn' : 'bg-faint')} aria-hidden />
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm font-semibold text-ink tabular"><Money value={c.total} /></span>
            <span className="text-xs text-muted">{fmt.date(c.valid_from) === '01 Oca 2000' ? t.costs.firstCost : fmt.date(c.valid_from)}</span>
            {c.is_correction && <Badge tone="orange" icon={<History className="h-3 w-3" />}>{t.costs.correction}</Badge>}
            <Badge>{c.source}</Badge>
          </div>
          <div className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted">
            {Object.entries(c.components ?? {}).filter(([, v]) => v !== null && Number(v) !== 0).map(([k, v]) => <span key={k}>{t.costComponents[k] ?? k}: <Money value={v} /></span>)}
          </div>
          {c.reason && <p className="mt-1 text-xs italic text-muted">“{c.reason}”</p>}
          <p className="mt-0.5 text-[11px] text-faint">{c.created_by_name && f(t.costs.by, { name: c.created_by_name })} · {fmt.dateTime(c.created_at)}</p>
        </li>
      ))}
    </ol>
  );
}

export function CostModal({ product, onClose }: { product: { id: number; name: string; current_cost?: string | null; is_manufactured?: boolean }; onClose: () => void }) {
  const { can, hasFeature } = useAuth();
  const toast = useToast();
  const history = useApi<unknown>(qk.products.costs(product.id), `/products/${product.id}/costs`, undefined, { retry: false });
  const hasPrev = asList(history.data, 'costs').length > 0 || product.current_cost != null;
  const production = hasFeature('production_costs');
  const [vals, setVals] = useState<Partial<Record<CostComponentKey, string>>>({});
  const [validFrom, setValidFrom] = useState('');
  const [reason, setReason] = useState('');
  const today = isoDate(new Date());
  const retro = !!validFrom && validFrom < today && hasPrev;
  const total = useMemo(() => Object.values(vals).reduce((s, v) => s + (parseTr(v ?? '') ?? 0), 0), [vals]);
  const m = useApiMutation((b: CostInput) => api.post(`/products/${product.id}/costs`, b), {
    invalidate: [qk.products.all, qk.costs.all, qk.orders.all, qk.dashboard.all],
    onSuccess: () => { toast.success(t.costs.saved); onClose(); },
  });
  const blockedRetro = retro && !can('costs.retroactive');
  const submit = () => {
    const components = Object.fromEntries(Object.entries(vals).filter(([, v]) => v && v.trim() !== '')) as Partial<Record<CostComponentKey, string>>;
    m.mutate({ components, valid_from: validFrom || undefined, reason: reason.trim() || undefined });
  };
  const field = (k: CostComponentKey, disabled = false) => (
    <Input key={k} label={t.costComponents[k]} inputMode="decimal" placeholder="0,00" disabled={disabled} value={vals[k] ?? ''} suffix={<span className="text-xs text-faint">₺</span>}
      onChange={(e) => setVals((x) => ({ ...x, [k]: e.target.value }))} error={m.error?.fields[`components.${k}`] ?? m.error?.fields[k]} />
  );
  return (
    <Modal open onClose={onClose} size="lg" title={f(t.costs.addTitle, { name: product.name })} description={t.costComponentsHelp}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} disabled={blockedRetro || (retro && reason.trim().length < 3) || total <= 0} onClick={submit}>{t.common.save}</Button></>}>
      <div className="space-y-5">
        <FormError error={m.error} />
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">{TRADE_COMPONENTS.map((k) => field(k))}</div>
        <div>
          <div className="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted"><Wrench className="h-3.5 w-3.5" />{t.costGroups.production}</div>
          {production ? <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">{PRODUCTION_COMPONENTS.map((k) => field(k))}</div>
            : <div className="flex items-start gap-2 rounded-lg border border-dashed border-line bg-subtle px-3 py-2.5 text-xs text-muted"><Lock className="mt-0.5 h-3.5 w-3.5 shrink-0" />{t.costs.productionLocked} <a href="/app/billing" className="link">{t.errors.upgrade}</a></div>}
        </div>
        <div className="flex items-center justify-between rounded-xl bg-subtle px-4 py-3"><span className="text-sm font-medium text-muted">{t.costs.total}</span><span className="text-lg font-semibold tabular">{fmt.money(total)}</span></div>
        {hasPrev && can('costs.retroactive') && (
          <label className="mb-3 flex cursor-pointer items-start gap-2.5 rounded-lg border border-line bg-subtle/60 p-3 text-sm">
            <input type="checkbox" className="mt-0.5 h-4 w-4 accent-emerald-600" checked={validFrom === ALL_HISTORY}
              onChange={(e) => setValidFrom(e.target.checked ? ALL_HISTORY : '')} />
            <span><span className="font-medium text-ink">Önceki maliyet hatalıydı — tüm geçmiş siparişlere uygula</span>
              <span className="block text-xs text-muted">Yanlış girilmiş maliyeti düzeltir. Bu ürünün bütün siparişleri yeni maliyetle yeniden hesaplanır; eski hesaplar geçmişte saklanır.</span></span>
          </label>
        )}
        {validFrom !== ALL_HISTORY && <Input label={t.costs.validFrom} type="date" max={today} value={validFrom} onChange={(e) => setValidFrom(e.target.value)} help={t.costs.validFromHelp} error={m.error?.fields.valid_from} />}
        {retro && (
          <div className="rounded-xl border border-warn/30 bg-warn-soft p-4">
            <div className="flex items-center gap-2 text-sm font-semibold text-warn"><History className="h-4 w-4" />{t.costs.retroTitle}</div>
            <p className="mt-1 text-sm text-ink/80">{blockedRetro ? t.costs.retroNoPerm : t.costs.retroBody}</p>
            {!blockedRetro && <Textarea wrapClass="mt-3" label={t.costs.reason} required placeholder={t.costs.reasonPh} value={reason} onChange={(e) => setReason(e.target.value)} error={m.error?.fields.reason} />}
          </div>
        )}
      </div>
    </Modal>
  );
}
