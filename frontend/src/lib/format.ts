import type { Money, Pct, Profitability } from '@/api/types';

const tryFmt = new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', minimumFractionDigits: 2, maximumFractionDigits: 2 });
const tryCompact = new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', notation: 'compact', maximumFractionDigits: 1 });
const numFmt = new Intl.NumberFormat('tr-TR');
const pctFmt = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
const dateFmt = new Intl.DateTimeFormat('tr-TR', { day: '2-digit', month: 'short', year: 'numeric' });
const dateShort = new Intl.DateTimeFormat('tr-TR', { day: '2-digit', month: 'short' });
const dateTimeFmt = new Intl.DateTimeFormat('tr-TR', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const monthFmt = new Intl.DateTimeFormat('tr-TR', { month: 'short', year: '2-digit' });

/** API para stringi → sayı (null korunur). */
export function num(v: Money | number | undefined): number | null {
  if (v === null || v === undefined || v === '') return null;
  const n = typeof v === 'number' ? v : Number(v);
  return Number.isFinite(n) ? n : null;
}

export const fmt = {
  money(v: Money | number | undefined): string { const n = num(v); return n === null ? '—' : tryFmt.format(n); },
  moneyCompact(v: Money | number | undefined): string { const n = num(v); return n === null ? '—' : Math.abs(n) < 10000 ? tryFmt.format(n) : tryCompact.format(n); },
  int(v: number | string | null | undefined): string { const n = num(v as Money); return n === null ? '—' : numFmt.format(n); },
  pct(v: Pct | number | undefined): string { const n = num(v as Money); return n === null ? '—' : `%${pctFmt.format(n)}`; },
  date(v: string | null | undefined): string { if (!v) return '—'; const d = parseDate(v); return d ? dateFmt.format(d) : v; },
  dateShort(v: string | null | undefined): string { if (!v) return '—'; const d = parseDate(v); return d ? dateShort.format(d) : v; },
  dateTime(v: string | null | undefined): string { if (!v) return '—'; const d = parseDate(v); return d ? dateTimeFmt.format(d) : v; },
  month(v: string | null | undefined): string { if (!v) return '—'; const d = parseDate(v.length === 7 ? `${v}-01` : v); return d ? monthFmt.format(d) : v; },
  axisMoney(n: number): string { return Math.abs(n) >= 1000 ? new Intl.NumberFormat('tr-TR', { notation: 'compact', maximumFractionDigits: 1 }).format(n) : numFmt.format(n); },
};

/** "YYYY-MM-DD" ya da "YYYY-MM-DD HH:MM:SS" (İstanbul yerel saati) → Date. */
export function parseDate(v: string): Date | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/.exec(v);
  if (!m) return null;
  return new Date(+m[1], +m[2] - 1, +m[3], +(m[4] ?? 0), +(m[5] ?? 0), +(m[6] ?? 0));
}

export function isoDate(d: Date): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

export function daysUntil(v: string | null | undefined): number | null {
  if (!v) return null;
  const d = parseDate(v);
  if (!d) return null;
  return Math.ceil((d.getTime() - Date.now()) / 86_400_000);
}

/** Kârlılık sınıfı: API.md eşiği — profit<0 kırmızı; marj < eşik turuncu; aksi yeşil; null gri. */
export function profitability(profit: Money | undefined, margin: Pct | undefined, lowThreshold = 10): Profitability {
  const p = num(profit);
  if (p === null) return 'missing';
  if (p < 0) return 'loss';
  const m = num(margin);
  if (m !== null && m < lowThreshold) return 'low';
  return 'healthy';
}

export const profitClass: Record<Profitability, string> = {
  loss: 'text-loss',
  low: 'text-warn',
  healthy: 'text-gain',
  missing: 'text-faint',
};
export const profitRowClass: Record<Profitability, string> = {
  loss: 'bg-loss-soft/50 hover:bg-loss-soft',
  low: 'bg-warn-soft/40 hover:bg-warn-soft/80',
  healthy: 'hover:bg-subtle',
  missing: 'bg-subtle/60 hover:bg-subtle',
};

/** Değişim yüzdesi (önceki dönem karşılaştırması). */
export function delta(cur: Money | number | undefined | null, prev: Money | number | undefined | null): number | null {
  const a = num(cur as Money), b = num(prev as Money);
  if (a === null || b === null || b === 0) return null;
  return ((a - b) / Math.abs(b)) * 100;
}

export function cx(...c: (string | false | null | undefined)[]): string { return c.filter(Boolean).join(' '); }
