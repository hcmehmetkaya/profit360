import { createContext, useCallback, useContext, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { X, CheckCircle2, AlertCircle, Info } from 'lucide-react';
import { t } from '@/i18n';
import { cx } from '@/lib/format';
import { Button, IconButton } from './ui';

/** Odak tuzağı + Escape + odağı geri verme. */
function useDialog(open: boolean, onClose: () => void) {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const prev = document.activeElement as HTMLElement | null;
    const el = ref.current;
    const focusables = () => Array.from(el?.querySelectorAll<HTMLElement>('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])') ?? []);
    setTimeout(() => { const auto = el?.querySelector<HTMLElement>('[data-autofocus]'); (auto ?? el)?.focus(); }, 10);
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.stopPropagation(); onClose(); }
      if (e.key === 'Tab') {
        const f = focusables(); if (!f.length) return;
        const first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    };
    document.addEventListener('keydown', onKey);
    lockScroll();
    return () => { document.removeEventListener('keydown', onKey); unlockScroll(); prev?.focus?.(); };
  }, [open, onClose]);
  return ref;
}

/** Sayfa kaydırma kilidi: açık pencere sayacıyla. İç içe / ters sırada kapanan pencerelerde kilit takılı kalmaz. */
let scrollLocks = 0;
function lockScroll() { if (scrollLocks++ === 0) document.body.style.overflow = 'hidden'; }
function unlockScroll() { scrollLocks = Math.max(0, scrollLocks - 1); if (scrollLocks === 0) document.body.style.overflow = ''; }

export function Modal({ open, onClose, title, children, footer, size = 'md', description }: { open: boolean; onClose: () => void; title: ReactNode; children: ReactNode; footer?: ReactNode; size?: 'sm' | 'md' | 'lg' | 'xl'; description?: ReactNode }) {
  const ref = useDialog(open, onClose);
  const id = useId();
  if (!open) return null;
  const w = { sm: 'max-w-md', md: 'max-w-lg', lg: 'max-w-2xl', xl: 'max-w-4xl' }[size];
  return createPortal(
    <div className="fixed inset-0 z-[60] flex items-end sm:items-center justify-center p-0 sm:p-4">
      <div className="absolute inset-0 bg-navy-950/50 backdrop-blur-[2px] animate-fade-in" onClick={onClose} aria-hidden />
      <div ref={ref} role="dialog" aria-modal="true" aria-labelledby={`${id}-t`} tabIndex={-1}
        className={cx('relative w-full bg-surface border border-line shadow-pop rounded-t-2xl sm:rounded-2xl animate-pop-in max-h-[92vh] flex flex-col', w)}>
        <div className="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
          <div><h2 id={`${id}-t`} className="text-base font-semibold text-ink">{title}</h2>{description && <p className="mt-0.5 text-sm text-muted">{description}</p>}</div>
          <IconButton label={t.common.close} onClick={onClose} className="-mr-2 -mt-1"><X className="h-4 w-4" /></IconButton>
        </div>
        <div className="overflow-y-auto px-5 py-4">{children}</div>
        {footer && <div className="flex flex-wrap justify-end gap-2 border-t border-line px-5 py-3">{footer}</div>}
      </div>
    </div>,
    document.body,
  );
}

export function Drawer({ open, onClose, title, subtitle, children, actions, width = 'max-w-3xl' }: { open: boolean; onClose: () => void; title: ReactNode; subtitle?: ReactNode; children: ReactNode; actions?: ReactNode; width?: string }) {
  const ref = useDialog(open, onClose);
  const id = useId();
  if (!open) return null;
  return createPortal(
    <div className="fixed inset-0 z-[60]">
      <div className="absolute inset-0 bg-navy-950/40 animate-fade-in" onClick={onClose} aria-hidden />
      <div ref={ref} role="dialog" aria-modal="true" aria-labelledby={`${id}-t`} tabIndex={-1}
        className={cx('absolute right-0 top-0 h-full w-full bg-bg border-l border-line shadow-pop flex flex-col animate-slide-in', width)}>
        <div className="flex items-start justify-between gap-3 border-b border-line bg-surface px-5 py-4">
          <div className="min-w-0"><h2 id={`${id}-t`} className="truncate text-lg font-semibold text-ink">{title}</h2>{subtitle && <div className="mt-0.5 text-sm text-muted">{subtitle}</div>}</div>
          <div className="flex items-center gap-2">{actions}<IconButton label={t.common.close} onClick={onClose}><X className="h-5 w-5" /></IconButton></div>
        </div>
        <div className="flex-1 overflow-y-auto p-4 sm:p-5">{children}</div>
      </div>
    </div>,
    document.body,
  );
}

export function ConfirmDialog({ open, onClose, onConfirm, title, body, confirmLabel, danger, loading, children }: { open: boolean; onClose: () => void; onConfirm: () => void; title: ReactNode; body?: ReactNode; confirmLabel?: string; danger?: boolean; loading?: boolean; children?: ReactNode }) {
  return (
    <Modal open={open} onClose={onClose} title={title} size="sm"
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button variant={danger ? 'danger' : 'primary'} loading={loading} onClick={onConfirm}>{confirmLabel ?? t.common.confirm}</Button></>}>
      {body && <p className="text-sm text-muted">{body}</p>}
      {children}
    </Modal>
  );
}

/** Basit açılır menü (popover): dışarı tıklama ve Escape ile kapanır. */
export function Popover({ trigger, children, align = 'right', className, open: ctrlOpen, onOpenChange }: { trigger: (p: { open: boolean; toggle: () => void; id: string }) => ReactNode; children: ReactNode | ((close: () => void) => ReactNode); align?: 'left' | 'right'; className?: string; open?: boolean; onOpenChange?: (o: boolean) => void }) {
  const [inner, setInner] = useState(false);
  const open = ctrlOpen ?? inner;
  const setOpen = useCallback((o: boolean) => { setInner(o); onOpenChange?.(o); }, [onOpenChange]);
  const ref = useRef<HTMLDivElement>(null);
  const id = useId();
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (!ref.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', onDoc); document.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDoc); document.removeEventListener('keydown', onKey); };
  }, [open, setOpen]);
  const close = () => setOpen(false);
  return (
    <div ref={ref} className="relative">
      {trigger({ open, toggle: () => setOpen(!open), id })}
      {open && (
        <div id={id} className={cx('absolute z-50 mt-2 rounded-xl border border-line bg-surface shadow-pop animate-pop-in', align === 'right' ? 'right-0' : 'left-0', className)}>
          {typeof children === 'function' ? children(close) : children}
        </div>
      )}
    </div>
  );
}

// ------------------------------------------------------------------ Toast
interface ToastItem { id: number; kind: 'success' | 'error' | 'info'; text: ReactNode }
const ToastCtx = createContext<{ push: (kind: ToastItem['kind'], text: ReactNode) => void } | null>(null);

export function ToastProvider({ children }: { children: ReactNode }) {
  const [items, setItems] = useState<ToastItem[]>([]);
  const push = useCallback((kind: ToastItem['kind'], text: ReactNode) => {
    const id = Date.now() + Math.random();
    setItems((x) => [...x.slice(-3), { id, kind, text }]);
    setTimeout(() => setItems((x) => x.filter((i) => i.id !== id)), kind === 'error' ? 7000 : 4000);
  }, []);
  return (
    <ToastCtx.Provider value={{ push }}>
      {children}
      <div className="pointer-events-none fixed bottom-4 right-4 left-4 sm:left-auto z-[70] flex flex-col items-end gap-2" aria-live="polite" role="status">
        {items.map((i) => (
          <div key={i.id} className="pointer-events-auto flex w-full sm:w-auto sm:max-w-sm items-start gap-2.5 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-ink shadow-pop animate-pop-in">
            {i.kind === 'success' ? <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-gain" /> : i.kind === 'error' ? <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-loss" /> : <Info className="mt-0.5 h-4 w-4 shrink-0 text-info" />}
            <div className="min-w-0">{i.text}</div>
            <button type="button" aria-label={t.common.close} className="ml-1 text-faint hover:text-ink" onClick={() => setItems((x) => x.filter((y) => y.id !== i.id))}><X className="h-3.5 w-3.5" /></button>
          </div>
        ))}
      </div>
    </ToastCtx.Provider>
  );
}

export function useToast() {
  const c = useContext(ToastCtx);
  if (!c) throw new Error('ToastProvider eksik');
  return {
    success: (text: ReactNode) => c.push('success', text),
    error: (text: ReactNode) => c.push('error', text),
    info: (text: ReactNode) => c.push('info', text),
  };
}
