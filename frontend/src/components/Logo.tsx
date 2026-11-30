import { t } from '@/i18n';
import { cx } from '@/lib/format';

export function LogoMark({ className }: { className?: string }) {
  return (
    <svg viewBox="0 0 32 32" className={cx('h-8 w-8', className)} aria-hidden>
      <rect width="32" height="32" rx="8" fill="#0F1C33" />
      <rect x="0.5" y="0.5" width="31" height="31" rx="7.5" fill="none" stroke="#10B981" strokeOpacity=".35" />
      <path d="M8 21.5 13 16l4 3.5 7-8.5" fill="none" stroke="#10B981" strokeWidth="2.6" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="24" cy="11" r="2.1" fill="#34D399" />
    </svg>
  );
}

export function Logo({ collapsed, light, className }: { collapsed?: boolean; light?: boolean; className?: string }) {
  return (
    <div className={cx('flex items-center gap-2.5', className)}>
      <LogoMark />
      {!collapsed && (
        <div className="leading-none">
          <div className={cx('text-[15px] font-bold tracking-tight', light ? 'text-white' : 'text-ink')}>PROFIT<span className="text-accent">360</span></div>
          <div className={cx('mt-0.5 text-[10px] font-medium uppercase tracking-[0.14em]', light ? 'text-slate-400' : 'text-faint')}>{t.brand.by}</div>
        </div>
      )}
    </div>
  );
}
