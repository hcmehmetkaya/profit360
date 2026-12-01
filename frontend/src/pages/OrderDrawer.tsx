import { useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, RefreshCw, Undo2 } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { OrderDetail, OrderLine, TraceItem } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { BasisBadge, Money, PctValue, ProfitStatusBadge, ProfitValue } from '@/components/finance';
import { Drawer, Modal, useToast } from '@/components/overlay';
import { ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, Input, SkeletonRows } from '@/components/ui';
import { t, f } from '@/i18n';
import { cx, fmt, num } from '@/lib/format';

const DEDUCTIONS = ['product_cost', 'commission', 'shipping', 'service_fee', 'packaging', 'return_cost', 'ad_cost', 'other_direct'] as const;

function Section({ title, subtitle, children, actions }: { title: string; subtitle?: string; children: ReactNode; actions?: ReactNode }) {
  return <Card className="mb-4 overflow-hidden"><CardHeader title={title} subtitle={subtitle} actions={actions} />{children}</Card>;
}

export function OrderDrawer({ id, onClose, threshold }: { id: number; onClose: () => void; threshold: number }) {
  const { can, writable } = useAuth();
  const toast = useToast();
  const q = useApi<OrderDetail>(qk.orders.one(id), `/orders/${id}`, undefined, { retry: false });
  const recalc = useApiMutation(() => api.post(`/orders/${id}/recalculate`), { invalidate: [qk.orders.one(id), qk.orders.all], onSuccess: () => toast.success(t.orders.detail.recalcQueued) });
  const [fixLine, setFixLine] = useState<OrderLine | null>(null);
  const raw = q.data;
  // API: para alanları profit.totals ve lines[].profit altında gelir → ekranda düz okunur
  const d = raw && { ...raw, lines: asList<OrderLine & { profit?: Record<string, unknown> | null }>(raw.lines).map((l) => ({ ...l, ...(l.profit ?? {}) }) as OrderLine) };
  const o = d?.order;
  const p = raw?.profit ? ({ ...raw.profit, ...((raw.profit as { totals?: Record<string, unknown> }).totals ?? {}) } as NonNullable<OrderDetail['profit']>) : null;
  return (
    <Drawer open onClose={onClose} width="max-w-4xl"
      title={o ? f(t.orders.detail.title, { n: o.order_number }) : t.common.loading}
      subtitle={o && <span className="flex flex-wrap items-center gap-2">{fmt.dateTime(o.order_date)} · {o.store_name ?? o.marketplace}{o.status_label && <Badge>{o.status_label}</Badge>}{p && <ProfitStatusBadge status={p.status} label={p.status_label} />}</span>}
      actions={can('costs.manage') && d && <Button variant="secondary" size="sm" icon={<RefreshCw className="h-3.5 w-3.5" />} disabled={!writable} loading={recalc.isPending} onClick={() => recalc.mutate(undefined, { onError: (e) => toast.error(e.message) })}><span className="hidden sm:inline">{t.orders.detail.recalc}</span></Button>}>
      {q.isLoading ? <SkeletonRows rows={10} /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : d && (
        <>
          {/* Satıştan kâra */}
          <Section title={t.orders.detail.waterfall} subtitle={p ? `${t.orders.detail.engine}: ${p.engine_version ?? '—'}` : undefined}>
            {!p ? <p className="px-5 pb-5 text-sm text-muted">{t.common.missingDataHint}</p> : (
              <div className="grid gap-0 sm:grid-cols-[1fr_auto]">
                <dl className="px-5 pb-4 text-sm">
                  <Row k={t.components.sales_incl_vat} v={<Money value={p.sales_incl_vat} />} muted />
                  <Row k={t.components.output_vat} v={<Money value={num(p.output_vat) !== null ? String(-Number(p.output_vat)) : null} />} muted />
                  <Row k={t.components.net_sales} v={<Money value={p.net_sales} />} strong />
                  <div className="my-2 text-[11px] font-semibold uppercase tracking-wide text-faint">{t.orders.detail.deductions}</div>
                  {DEDUCTIONS.map((k) => p[k] !== undefined && (num(p[k]) !== 0 || p[k] === null) && <Row key={k} k={t.components[k]} v={<Money value={p[k] === null ? null : String(-Math.abs(Number(p[k])))} />} />)}
                  <div className="mt-2 flex items-center justify-between border-t border-line pt-3">
                    <dt className="font-semibold text-ink">{t.components.contribution_profit}</dt>
                    <dd className="text-right"><ProfitValue value={p.contribution_profit} margin={p.margin_pct} threshold={threshold} className="text-lg" /><div className="text-xs text-muted"><PctValue value={p.margin_pct} /></div></dd>
                  </div>
                  {num(p.withholding) ? <Row k={t.components.withholding} v={<Money value={p.withholding} />} muted /> : null}
                  {p.expected_payout !== undefined && <Row k={t.components.expected_payout} v={<Money value={p.expected_payout} />} muted />}
                  {p.marketplace_view && (
                    <div className="mt-4 rounded-xl border border-line p-3">
                      <div className="text-[11px] font-semibold uppercase tracking-wide text-faint">{t.orders.detail.mpView}</div>
                      <p className="mb-2 mt-1 text-xs text-muted">{t.orders.detail.mpViewHint}</p>
                      <Row k={t.orders.detail.mpSales} v={<Money value={p.marketplace_view.sales_incl_vat} />} muted />
                      <Row k={p.marketplace_view.commission_basis === 'actual' ? t.orders.detail.mpCommission : t.orders.detail.mpCommissionEst} v={<Money value={String(-Number(p.marketplace_view.commission_incl_vat))} />} muted />
                      <Row k={t.orders.detail.mpAfterCommission} v={<Money value={p.marketplace_view.after_commission} />} strong />
                      <Row k={t.orders.detail.mpOther} v={<Money value={String(-Number(p.marketplace_view.other_deductions_incl_vat))} />} muted />
                      <Row k={t.orders.detail.mpPayout} v={<Money value={p.marketplace_view.expected_payout} />} strong />
                    </div>
                  )}
                </dl>
                {(p.missing.length > 0) && (
                  <div className="mx-5 mb-4 self-start rounded-xl border border-warn/30 bg-warn-soft p-4 text-sm sm:mx-0 sm:mr-5 sm:w-64">
                    <div className="flex items-center gap-2 font-semibold text-warn"><AlertTriangle className="h-4 w-4" />{t.orders.detail.missing}</div>
                    <ul className="mt-2 space-y-1 text-ink/80">
                      {p.missing.map((m) => { const [kind, sku] = m.split(':'); return <li key={m}>{kind === 'cost' ? f(t.orders.detail.missingCost, { sku }) : kind === 'product' ? f(t.orders.detail.missingProduct, { sku }) : m}</li>; })}
                    </ul>
                    {can('costs.manage') && <Link to="/costs" className="mt-3 inline-block font-medium link">{t.orders.detail.addCost} →</Link>}
                  </div>
                )}
              </div>
            )}
          </Section>

          {/* Kalemler */}
          <Section title={t.orders.detail.lines}>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-subtle"><tr>
                  <th className="th">{t.orders.detail.line}</th><th className="th text-right">{t.orders.detail.qty}</th><th className="th text-right">{t.orders.detail.unitPrice}</th>
                  <th className="th text-right">{t.orders.detail.returnedQty}</th><th className="th text-right">{t.orders.detail.unitCost}</th><th className="th text-right">{t.components.net_sales}</th><th className="th text-right">{t.orders.cols.contribution_profit}</th>{can('costs.manage') && <th className="th" />}
                </tr></thead>
                <tbody>
                  {asList<OrderLine>(d.lines).map((l) => (
                    <tr key={l.id} className="border-t border-line">
                      <td className="td"><div className="max-w-[240px] truncate text-ink">{l.name}</div><div className="text-[11px] text-faint">{[l.sku, l.barcode].filter(Boolean).join(' · ')}{!l.product_id && <Badge tone="orange" className="ml-1">{t.orders.flagsLabel.missing_product}</Badge>}</div></td>
                      <td className="td text-right tabular">{l.qty}</td>
                      <td className="td text-right"><Money value={l.unit_price} /></td>
                      <td className="td text-right tabular">{l.returned_qty ? <span className="text-warn">{l.returned_qty}{l.return_resellable === false && ' ✕'}</span> : '—'}</td>
                      <td className="td text-right"><Money value={l.unit_cost} /></td>
                      <td className="td text-right"><Money value={l.net_sales} /></td>
                      <td className="td text-right"><ProfitValue value={l.contribution_profit} margin={l.margin_pct} threshold={threshold} /></td>
                      {can('costs.manage') && <td className="td text-right"><Button size="sm" variant="ghost" disabled={!writable} icon={<Undo2 className="h-3.5 w-3.5" />} onClick={() => setFixLine(l)} aria-label={t.orders.detail.returnFix}><span className="hidden md:inline">{t.orders.detail.returnFix}</span></Button></td>}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Section>

          {/* Finansal hareketler */}
          <Section title={t.orders.detail.movements}>
            {!asList(d.transactions).length ? <p className="px-5 pb-5 text-sm text-muted">{t.orders.detail.noTransactions}</p> : (
              <ul className="divide-y divide-line border-t border-line">
                {d.transactions.map((x) => (
                  <li key={x.id} className="flex flex-wrap items-start gap-3 px-5 py-3">
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2 text-sm font-medium text-ink">{x.type_label}{x.raw_type && <span className="font-mono text-[11px] text-faint">{x.raw_type}</span>}
                        {x.needs_review && <Badge tone="orange">{t.settlements.reviewTitle}</Badge>}</div>
                      {x.description && <p className="mt-0.5 text-xs text-muted">{x.description}</p>}
                      <p className="mt-0.5 text-[11px] text-faint">{fmt.date(x.tx_date)}{x.due_date && ` · ${f(t.orders.detail.due, { d: fmt.date(x.due_date) })}`}</p>
                    </div>
                    <div className="text-right">
                      <Money value={x.amount} signed className={cx('font-semibold', num(x.amount) !== null && Number(x.amount) < 0 ? 'text-loss' : 'text-gain')} />
                      <div className="mt-0.5"><Badge tone={x.is_paid ? 'green' : 'gray'}>{x.is_paid ? t.orders.detail.paid : t.orders.detail.unpaid}</Badge></div>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </Section>

          {/* Hesap izi */}
          {p && (
            <Section title={t.orders.detail.trace} subtitle={t.orders.detail.traceHelp}>
              <ul className="divide-y divide-line border-t border-line">
                {asList<TraceItem>(p.trace).map((tr, i) => (
                  <li key={i} className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 px-5 py-2.5 sm:grid-cols-[180px_1fr_auto_auto] sm:items-center">
                    <span className="text-sm font-medium text-ink">{tr.component_label || t.components[tr.component] || tr.component}</span>
                    <span className="order-3 col-span-2 text-xs text-muted sm:order-none sm:col-span-1">{tr.note}{tr.refs?.length ? <span className="ml-1 font-mono text-faint">#{tr.refs.join(', #')}</span> : null}</span>
                    <span className="sm:order-none"><BasisBadge basis={tr.basis} /></span>
                    <Money value={tr.amount} className="text-right text-sm sm:w-28" />
                  </li>
                ))}
              </ul>
            </Section>
          )}

          {/* Hesap geçmişi */}
          {p && asList(p.history).length > 0 && (
            <Section title={t.orders.detail.history}>
              <div className="overflow-x-auto"><table className="w-full text-sm">
                <thead className="bg-subtle"><tr><th className="th">{t.orders.detail.version}</th><th className="th">{t.common.status}</th><th className="th text-right">{t.orders.cols.contribution_profit}</th><th className="th">{t.orders.detail.reasonCol}</th><th className="th">{t.orders.detail.engine}</th><th className="th">{t.orders.detail.computedAt}</th></tr></thead>
                <tbody>{p.history.map((h) => (
                  <tr key={h.calc_version} className="border-t border-line"><td className="td tabular">v{h.calc_version}</td><td className="td"><ProfitStatusBadge status={h.status} /></td><td className="td text-right"><Money value={h.contribution_profit} /></td><td className="td text-muted">{h.reason ?? '—'}</td><td className="td font-mono text-xs text-faint">{h.engine_version}</td><td className="td text-muted">{fmt.dateTime(h.computed_at)}</td></tr>
                ))}</tbody>
              </table></div>
            </Section>
          )}
        </>
      )}
      {fixLine && <ReturnFixModal orderId={id} line={fixLine} onClose={() => setFixLine(null)} />}
    </Drawer>
  );
}

function Row({ k, v, strong, muted }: { k: string; v: ReactNode; strong?: boolean; muted?: boolean }) {
  return <div className="flex items-center justify-between py-1"><dt className={cx(strong ? 'font-semibold text-ink' : muted ? 'text-faint' : 'text-muted')}>{k}</dt><dd className={cx('tabular', strong && 'font-semibold')}>{v}</dd></div>;
}

function ReturnFixModal({ orderId, line, onClose }: { orderId: number; line: OrderLine; onClose: () => void }) {
  const toast = useToast();
  const [qty, setQty] = useState(String(line.returned_qty ?? 0));
  const [res, setRes] = useState(line.return_resellable ?? true);
  const m = useApiMutation((b: { returned_qty: number; return_resellable: boolean }) => api.put(`/orders/${orderId}/lines/${line.id}`, b), {
    invalidate: [qk.orders.one(orderId), qk.orders.all], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); },
  });
  return (
    <Modal open onClose={onClose} title={t.orders.detail.returnFix} description={line.name} size="sm"
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ returned_qty: Number(qty), return_resellable: res })}>{t.common.save}</Button></>}>
      <p className="mb-4 text-sm text-muted">{t.orders.detail.returnFixHelp}</p>
      <div className="space-y-4">
        <FormError error={m.error} />
        <Input label={t.orders.detail.returnedQty} type="number" min={0} max={line.qty} value={qty} onChange={(e) => setQty(e.target.value)} error={m.error?.fields.returned_qty} />
        <Checkbox label={t.orders.detail.resellable} checked={res} onChange={setRes} />
      </div>
    </Modal>
  );
}
