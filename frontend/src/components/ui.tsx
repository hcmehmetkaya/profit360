import { forwardRef, useId, useState, type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react';
import { Link } from 'react-router-dom';
import { Loader2, Info } from 'lucide-react';
import { cx } from '@/lib/format';

// ------------------------------------------------------------------ Button
type Variant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'outline';
type Size = 'sm' | 'md' | 'lg';
const variants: Record<Variant, string> = {
  primary: 'bg-accent text-white hover:bg-accent-strong dark:text-navy-950 dark:hover:bg-accent-strong shadow-sm',
  secondary: 'bg-surface text-ink border border-line hover:bg-subtle shadow-sm',
  outline: 'border border-accent/50 text-accent-strong dark:text-accent hover:bg-accent-soft',
  ghost: 'text-muted hover:text-ink hover:bg-subtle',
  danger: 'bg-loss text-white hover:opacity-90 dark:text-navy-950 shadow-sm',
};
const sizes: Record<Size, string> = { sm: 'h-8 px-2.5 text-[13px] gap-1.5', md: 'h-10 px-4 text-sm gap-2', lg: 'h-11 px-5 text-[15px] gap-2' };

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> { variant?: Variant; size?: Size; loading?: boolean; icon?: ReactNode }
export const Button = forwardRef<HTMLButtonElement, ButtonProps>(function Button({ variant = 'primary', size = 'md', loading, icon, className, children, disabled, type = 'button', ...rest }, ref) {
  return (
    <button ref={ref} type={type} disabled={disabled || loading} aria-busy={loading || undefined}
      className={cx('inline-flex items-center justify-center rounded-lg font-medium transition-colors disabled:opacity-50 disabled:cursor-not-allowed select-none whitespace-nowrap', variants[variant], sizes[size], className)} {...rest}>
      {loading ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden /> : icon}
      {children}
    </button>
  );
});

export function ButtonLink({ to, variant = 'primary', size = 'md', icon, children, className }: { to: string; variant?: Variant; size?: Size; icon?: ReactNode; children: ReactNode; className?: string }) {
  return <Link to={to} className={cx('inline-flex items-center justify-center rounded-lg font-medium transition-colors whitespace-nowrap', variants[variant], sizes[size], className)}>{icon}{children}</Link>;
}

export function IconButton({ label, children, className, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { label: string }) {
  return (
    <button type="button" aria-label={label} title={label} className={cx('inline-flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:text-ink hover:bg-subtle transition-colors disabled:opacity-40', className)} {...rest}>
      {children}
    </button>
  );
}

// ------------------------------------------------------------------ Form alanları
interface FieldProps { label?: ReactNode; error?: string | null; help?: ReactNode; className?: string; children: (id: string, describedBy: string | undefined, invalid: boolean) => ReactNode; required?: boolean }
export function Field({ label, error, help, className, children, required }: FieldProps) {
  const id = useId();
  const desc = error ? `${id}-err` : help ? `${id}-help` : undefined;
  return (
    <div className={className}>
      {label && <label htmlFor={id} className="label">{label}{required && <span className="text-loss" aria-hidden> *</span>}</label>}
      {children(id, desc, !!error)}
      {error ? <p id={`${id}-err`} className="mt-1 text-xs text-loss" role="alert">{error}</p> : help ? <p id={`${id}-help`} className="help">{help}</p> : null}
    </div>
  );
}

type InputProps = InputHTMLAttributes<HTMLInputElement> & { label?: ReactNode; error?: string | null; help?: ReactNode; wrapClass?: string; suffix?: ReactNode };
export const Input = forwardRef<HTMLInputElement, InputProps>(function Input({ label, error, help, wrapClass, className, suffix, required, ...rest }, ref) {
  return (
    <Field label={label} error={error} help={help} className={wrapClass} required={required}>
      {(id, d, inv) => (
        <div className="relative">
          <input ref={ref} id={id} aria-describedby={d} aria-invalid={inv || undefined} required={required} className={cx('input', inv && 'input-invalid', suffix ? 'pr-10' : '', className)} {...rest} />
          {suffix && <div className="absolute inset-y-0 right-0 flex items-center pr-2">{suffix}</div>}
        </div>
      )}
    </Field>
  );
});

type SelectProps = SelectHTMLAttributes<HTMLSelectElement> & { label?: ReactNode; error?: string | null; help?: ReactNode; wrapClass?: string; options: { value: string; label: string; disabled?: boolean }[]; placeholder?: string };
export function Select({ label, error, help, wrapClass, className, options, placeholder, required, ...rest }: SelectProps) {
  return (
    <Field label={label} error={error} help={help} className={wrapClass} required={required}>
      {(id, d, inv) => (
        <select id={id} aria-describedby={d} aria-invalid={inv || undefined} required={required} className={cx('input pr-8 appearance-none bg-no-repeat bg-[right_0.6rem_center] bg-[length:14px] cursor-pointer', inv && 'input-invalid', className)}
          style={{ backgroundImage: "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%238C95A5' stroke-width='2'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E\")" }} {...rest}>
          {placeholder !== undefined && <option value="">{placeholder}</option>}
          {options.map((o) => <option key={o.value} value={o.value} disabled={o.disabled}>{o.label}</option>)}
        </select>
      )}
    </Field>
  );
}

type TextareaProps = TextareaHTMLAttributes<HTMLTextAreaElement> & { label?: ReactNode; error?: string | null; help?: ReactNode; wrapClass?: string };
export function Textarea({ label, error, help, wrapClass, className, required, ...rest }: TextareaProps) {
  return (
    <Field label={label} error={error} help={help} className={wrapClass} required={required}>
      {(id, d, inv) => <textarea id={id} aria-describedby={d} aria-invalid={inv || undefined} required={required} className={cx('input h-auto min-h-[88px] py-2', inv && 'input-invalid', className)} {...rest} />}
    </Field>
  );
}

export function Checkbox({ label, checked, onChange, error, disabled, className }: { label: ReactNode; checked: boolean; onChange: (v: boolean) => void; error?: string | null; disabled?: boolean; className?: string }) {
  const id = useId();
  return (
    <div className={className}>
      <div className="flex items-start gap-2.5">
        <input id={id} type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} aria-invalid={!!error || undefined} aria-describedby={error ? `${id}-e` : undefined}
          className="mt-0.5 h-4 w-4 shrink-0 rounded border-line text-accent accent-[rgb(var(--accent))] focus:ring-accent/40" />
        <label htmlFor={id} className="text-sm text-ink leading-snug">{label}</label>
      </div>
      {error && <p id={`${id}-e`} className="mt-1 text-xs text-loss" role="alert">{error}</p>}
    </div>
  );
}

export function Switch({ checked, onChange, label, disabled }: { checked: boolean; onChange: (v: boolean) => void; label: ReactNode; disabled?: boolean }) {
  return (
    <button type="button" role="switch" aria-checked={checked} disabled={disabled} onClick={() => onChange(!checked)} className="flex items-center gap-3 text-left text-sm disabled:opacity-50">
      <span className={cx('relative inline-flex h-5 w-9 shrink-0 rounded-full transition-colors', checked ? 'bg-accent' : 'bg-line')}>
        <span className={cx('absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition-transform', checked ? 'translate-x-[18px]' : 'translate-x-0.5')} />
      </span>
      <span>{label}</span>
    </button>
  );
}

// ------------------------------------------------------------------ Yüzeyler
export function Card({ children, className, as: As = 'section' }: { children: ReactNode; className?: string; as?: 'section' | 'div' | 'article' }) {
  return <As className={cx('card', className)}>{children}</As>;
}
export function CardHeader({ title, subtitle, actions, className, icon }: { title: ReactNode; subtitle?: ReactNode; actions?: ReactNode; className?: string; icon?: ReactNode }) {
  return (
    <div className={cx('flex flex-wrap items-start justify-between gap-3 px-5 pt-4 pb-3', className)}>
      <div className="min-w-0 flex items-start gap-2.5">
        {icon && <span className="mt-0.5 text-muted">{icon}</span>}
        <div className="min-w-0">
          <h2 className="text-[15px] font-semibold text-ink leading-tight">{title}</h2>
          {subtitle && <p className="mt-0.5 text-xs text-muted">{subtitle}</p>}
        </div>
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function PageHeader({ title, subtitle, actions, children }: { title: ReactNode; subtitle?: ReactNode; actions?: ReactNode; children?: ReactNode }) {
  return (
    <div className="mb-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-[22px] sm:text-2xl font-semibold tracking-tight text-ink">{title}</h1>
          {subtitle && <p className="mt-1 text-sm text-muted max-w-3xl">{subtitle}</p>}
        </div>
        {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
      </div>
      {children}
    </div>
  );
}

// ------------------------------------------------------------------ Rozet / ipucu / iskelet
type Tone = 'gray' | 'green' | 'red' | 'orange' | 'blue' | 'navy' | 'accent';
const tones: Record<Tone, string> = {
  gray: 'bg-subtle text-muted ring-1 ring-inset ring-line',
  green: 'bg-gain-soft text-gain',
  red: 'bg-loss-soft text-loss',
  orange: 'bg-warn-soft text-warn',
  blue: 'bg-info-soft text-info',
  navy: 'bg-navy-800 text-white dark:bg-navy-600',
  accent: 'bg-accent-soft text-accent-ink',
};
export function Badge({ tone = 'gray', children, className, title, icon }: { tone?: Tone; children: ReactNode; className?: string; title?: string; icon?: ReactNode }) {
  return <span title={title} className={cx('chip', tones[tone], className)}>{icon}{children}</span>;
}

/** Erişilebilir ipucu: odakla ve üzerine gelince açılır; içerik aria-describedby ile bağlanır. */
export function Tooltip({ content, children, className, side = 'top' }: { content: ReactNode; children: ReactNode; className?: string; side?: 'top' | 'bottom' }) {
  const id = useId();
  const [open, setOpen] = useState(false);
  return (
    <span className={cx('relative inline-flex', className)} onMouseEnter={() => setOpen(true)} onMouseLeave={() => setOpen(false)} onFocus={() => setOpen(true)} onBlur={() => setOpen(false)}
      onKeyDown={(e) => { if (e.key === 'Escape') setOpen(false); }}>
      <span aria-describedby={open ? id : undefined} className="inline-flex">{children}</span>
      {open && (
        <span role="tooltip" id={id} className={cx('absolute left-1/2 z-50 w-max max-w-[260px] -translate-x-1/2 rounded-lg bg-navy-900 px-2.5 py-1.5 text-xs font-normal leading-snug text-white shadow-pop whitespace-normal text-left animate-fade-in dark:bg-navy-700',
          side === 'top' ? 'bottom-full mb-1.5' : 'top-full mt-1.5')}>
          {content}
        </span>
      )}
    </span>
  );
}

export function InfoTip({ content, label = 'Açıklama' }: { content: ReactNode; label?: string }) {
  return (
    <Tooltip content={content}>
      <button type="button" aria-label={label} className="inline-flex text-faint hover:text-muted"><Info className="h-3.5 w-3.5" /></button>
    </Tooltip>
  );
}

export function Skeleton({ className }: { className?: string }) { return <div className={cx('skeleton', className)} aria-hidden />; }

export function SkeletonRows({ rows = 6, cols = 5 }: { rows?: number; cols?: number }) {
  return (
    <div className="p-4 space-y-3" role="status" aria-label="Yükleniyor">
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="flex gap-4">{Array.from({ length: cols }).map((__, j) => <Skeleton key={j} className={cx('h-4', j === 0 ? 'w-1/4' : 'flex-1')} />)}</div>
      ))}
    </div>
  );
}

export function Spinner({ className }: { className?: string }) { return <Loader2 className={cx('h-5 w-5 animate-spin text-muted', className)} aria-label="Yükleniyor" />; }

// ------------------------------------------------------------------ Sekmeler
export function Tabs<T extends string>({ tabs, value, onChange, className }: { tabs: { value: T; label: ReactNode; hidden?: boolean; badge?: ReactNode }[]; value: T; onChange: (v: T) => void; className?: string }) {
  const visible = tabs.filter((x) => !x.hidden);
  return (
    <div role="tablist" className={cx('flex gap-1 overflow-x-auto border-b border-line -mx-1 px-1', className)}
      onKeyDown={(e) => {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
        const i = visible.findIndex((x) => x.value === value);
        const n = visible[(i + (e.key === 'ArrowRight' ? 1 : visible.length - 1)) % visible.length];
        onChange(n.value);
        (e.currentTarget.querySelector(`[data-tab="${n.value}"]`) as HTMLElement | null)?.focus();
      }}>
      {visible.map((x) => (
        <button key={x.value} type="button" role="tab" data-tab={x.value} aria-selected={x.value === value} tabIndex={x.value === value ? 0 : -1} onClick={() => onChange(x.value)}
          className={cx('relative -mb-px inline-flex items-center gap-1.5 whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors border-b-2',
            x.value === value ? 'border-accent text-ink' : 'border-transparent text-muted hover:text-ink')}>
          {x.label}{x.badge}
        </button>
      ))}
    </div>
  );
}

export function Segmented<T extends string>({ options, value, onChange, label }: { options: { value: T; label: ReactNode }[]; value: T; onChange: (v: T) => void; label: string }) {
  return (
    <div role="radiogroup" aria-label={label} className="inline-flex rounded-lg border border-line bg-subtle p-0.5">
      {options.map((o) => (
        <button key={o.value} type="button" role="radio" aria-checked={o.value === value} onClick={() => onChange(o.value)}
          className={cx('rounded-md px-2.5 py-1 text-xs font-medium transition-colors', o.value === value ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}>{o.label}</button>
      ))}
    </div>
  );
}

export function Progress({ value, className, tone = 'accent' }: { value: number; className?: string; tone?: 'accent' | 'warn' | 'loss' }) {
  const c = tone === 'accent' ? 'bg-accent' : tone === 'warn' ? 'bg-warn' : 'bg-loss';
  return (
    <div className={cx('h-2 w-full overflow-hidden rounded-full bg-subtle', className)} role="progressbar" aria-valuenow={Math.round(value)} aria-valuemin={0} aria-valuemax={100}>
      <div className={cx('h-full rounded-full transition-all', c)} style={{ width: `${Math.max(0, Math.min(100, value))}%` }} />
    </div>
  );
}

export function KeyValue({ items, className }: { items: { k: ReactNode; v: ReactNode }[]; className?: string }) {
  return (
    <dl className={cx('divide-y divide-line', className)}>
      {items.map((it, i) => <div key={i} className="flex items-center justify-between gap-4 py-2 text-sm"><dt className="text-muted">{it.k}</dt><dd className="text-right font-medium text-ink tabular">{it.v}</dd></div>)}
    </dl>
  );
}
