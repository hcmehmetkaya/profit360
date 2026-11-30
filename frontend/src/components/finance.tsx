import type { ReactNode } from 'react';
import { ArrowDownRight, ArrowUpRight, CircleDashed, CheckCircle2, ShieldCheck, AlertTriangle, Minus } from 'lucide-react';
import type { Money as M, Pct, ProfitStatus, TraceBasis } from '@/api/types';
import { t } from '@/i18n';
import { cx, delta, fmt, num, profitability, profitClass } from '@/lib/format';
import { Badge, Tooltip } from './ui';

/** Para: null → "—" + "Eksik veri" ipucu (asla 0 gösterilmez). */
export function Money({ value, className, compact, signed }: { value: M | number | undefined; className?: string; compact?: boolean; signed?: boolean }) {
  const n = num(value as M);
  if (n === null) {
    return (
      <Tooltip content={<><b className="font-semibold">{t.common.missingData}</b><br />{t.common.missingDataHint}</>}>
        <span tabIndex={0} className={cx('text-faint cursor-help tabular', className)} aria-label={t.common.missingData}>—</span>
      </Tooltip>
    );
  }
  const s = compact ? fmt.moneyCompact(n) : fmt.money(n);
  return <span className={cx('tabular', className)}>{signed && n > 0 ? '+' : ''}{s}</span>;
}

export function PctValue({ value, className }: { value: Pct | number | undefined; className?: string }) {
  if (num(value as M) === null) return <Money value={null} className={className} />;
  return <span className={cx('tabular', className)}>{fmt.pct(value as Pct)}</span>;
}

/** Kâr değeri, kârlılık rengiyle. */
export function ProfitValue({ value, margin, threshold, className, compact }: { value: M | undefined; margin?: Pct; threshold?: number; className?: string; compact?: boolean }) {
  const c = profitability(value, margin, threshold);
  return <Money value={value} compact={compact} className={cx('font-semibold', profitClass[c], className)} />;
}

const statusTone: Record<ProfitStatus, 'blue' | 'accent' | 'green' | 'gray'> = { ESTIMATED: 'blue', FINALIZED: 'accent', RECONCILED: 'green', INCOMPLETE: 'gray' };
const statusIcon: Record<ProfitStatus, ReactNode> = {
  ESTIMATED: <CircleDashed className="h-3 w-3" aria-hidden />,
  FINALIZED: <CheckCircle2 className="h-3 w-3" aria-hidden />,
  RECONCILED: <ShieldCheck className="h-3 w-3" aria-hidden />,
  INCOMPLETE: <AlertTriangle className="h-3 w-3" aria-hidden />,
};

/** Kâr durumu rozeti + açıklaması (odakla/üzerine gelince). */
export function ProfitStatusBadge({ status, label }: { status: ProfitStatus | null | undefined; label?: string | null }) {
  if (!status) return <span className="text-faint">—</span>;
  return (
    <Tooltip content={t.status.profitHelp[status]}>
      <span tabIndex={0} className="cursor-help">
        <Badge tone={statusTone[status]} icon={statusIcon[status]} className={status === 'INCOMPLETE' ? 'border border-dashed border-faint/60 ring-0' : ''}>{label || t.status.profit[status]}</Badge>
      </span>
    </Tooltip>
  );
}

const basisTone: Record<TraceBasis, 'green' | 'blue' | 'navy' | 'orange'> = { actual: 'green', estimated: 'blue', rule: 'navy', allocated: 'orange' };
export function BasisBadge({ basis }: { basis: TraceBasis }) {
  return (
    <Tooltip content={t.status.basisHelp[basis]}>
      <span tabIndex={0} className="cursor-help"><Badge tone={basisTone[basis] ?? 'gray'}>{t.status.basis[basis] ?? basis}</Badge></span>
    </Tooltip>
  );
}

/** Önceki döneme göre değişim; `inverse` giderler için (artış kötüdür). */
export function DeltaBadge({ cur, prev, inverse, isPct }: { cur: M | number | null | undefined; prev: M | number | null | undefined; inverse?: boolean; isPct?: boolean }) {
  let d: number | null;
  if (isPct) { const a = num(cur as M), b = num(prev as M); d = a === null || b === null ? null : a - b; }
  else d = delta(cur, prev);
  if (d === null) return null;
  const up = d > 0, flat = Math.abs(d) < 0.05;
  const good = flat ? null : inverse ? !up : up;
  const Icon = flat ? Minus : up ? ArrowUpRight : ArrowDownRight;
  const label = isPct ? `${up ? '+' : ''}${new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 1 }).format(d)} puan` : `${up ? '+' : ''}${new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 1 }).format(d)}%`;
  return (
    <span className={cx('inline-flex items-center gap-0.5 rounded-md px-1.5 py-0.5 text-[11px] font-semibold tabular', good === null ? 'bg-subtle text-muted' : good ? 'bg-gain-soft text-gain' : 'bg-loss-soft text-loss')}
      title={`${t.common.previousPeriod}: ${isPct ? fmt.pct(prev as Pct) : fmt.money(prev as M)}`}>
      <Icon className="h-3 w-3" aria-hidden />{label}
    </span>
  );
}

export function ProfitabilityDot({ kind }: { kind: 'loss' | 'low' | 'healthy' | 'missing' }) {
  const c = { loss: 'bg-loss', low: 'bg-warn', healthy: 'bg-gain', missing: 'bg-faint' }[kind];
  return <span className={cx('inline-block h-2 w-2 rounded-full', c)} aria-label={t.status.profitability[kind]} title={t.status.profitability[kind]} />;
}
