import type { ReactNode } from 'react';
import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, ChevronsUpDown, Columns3 } from 'lucide-react';
import type { PageMeta } from '@/api/types';
import { t, f } from '@/i18n';
import { cx, fmt } from '@/lib/format';
import { Popover } from './overlay';
import { IconButton } from './ui';

export interface Column<T> {
  key: string;
  header: ReactNode;
  render: (row: T) => ReactNode;
  align?: 'left' | 'right' | 'center';
  sortable?: boolean;
  className?: string;
  /** Kullanıcı sütun menüsünden gizleyebilir mi (varsayılan evet). */
  hideable?: boolean;
  footer?: ReactNode;
  sticky?: boolean;
}

interface Props<T> {
  columns: Column<T>[];
  rows: T[];
  rowKey: (r: T) => string | number;
  sort?: { key: string; dir: 'asc' | 'desc' };
  onSort?: (key: string, dir: 'asc' | 'desc') => void;
  meta?: PageMeta;
  onPage?: (p: number) => void;
  onPerPage?: (n: number) => void;
  rowClassName?: (r: T) => string;
  onRowClick?: (r: T) => void;
  hidden?: string[];
  onHiddenChange?: (h: string[]) => void;
  selectable?: { selected: Set<string | number>; onChange: (s: Set<string | number>) => void };
  caption?: string;
  dense?: boolean;
  footerRow?: boolean;
  toolbar?: ReactNode;
}

export function DataTable<T>({ columns, rows, rowKey, sort, onSort, meta, onPage, onPerPage, rowClassName, onRowClick, hidden = [], onHiddenChange, selectable, caption, footerRow, toolbar }: Props<T>) {
  const visible = columns.filter((c) => !hidden.includes(c.key));
  const allSel = selectable && rows.length > 0 && rows.every((r) => selectable.selected.has(rowKey(r)));
  const pages = meta ? Math.max(1, Math.ceil(meta.total / meta.per_page)) : 1;
  return (
    <div>
      {(toolbar || onHiddenChange) && (
        <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 border-b border-line">
          <div className="flex flex-wrap items-center gap-2 min-w-0">{toolbar}</div>
          {onHiddenChange && (
            <Popover trigger={({ toggle, open, id }) => <IconButton label={t.orders.columnsMenu} aria-expanded={open} aria-controls={id} onClick={toggle}><Columns3 className="h-4 w-4" /></IconButton>} className="w-56 p-2">
              <p className="px-2 pb-1 text-xs font-semibold text-muted">{t.orders.columnsMenu}</p>
              {columns.filter((c) => c.hideable !== false).map((c) => (
                <label key={c.key} className="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-subtle cursor-pointer">
                  <input type="checkbox" className="accent-[rgb(var(--accent))]" checked={!hidden.includes(c.key)} onChange={(e) => onHiddenChange(e.target.checked ? hidden.filter((h) => h !== c.key) : [...hidden, c.key])} />
                  {c.header}
                </label>
              ))}
            </Popover>
          )}
        </div>
      )}
      <div className="overflow-x-auto">
        <table className="w-full border-separate border-spacing-0">
          {caption && <caption className="sr-only">{caption}</caption>}
          <thead className="sticky top-0 z-10 bg-subtle/95 backdrop-blur">
            <tr>
              {selectable && (
                <th className="th w-10 border-b border-line">
                  <input type="checkbox" aria-label={t.common.all} className="accent-[rgb(var(--accent))]" checked={!!allSel}
                    onChange={(e) => { const s = new Set(selectable.selected); rows.forEach((r) => (e.target.checked ? s.add(rowKey(r)) : s.delete(rowKey(r)))); selectable.onChange(s); }} />
                </th>
              )}
              {visible.map((c) => {
                const active = sort?.key === c.key;
                const ariaSort = active ? (sort!.dir === 'asc' ? 'ascending' : 'descending') : c.sortable ? 'none' : undefined;
                return (
                  <th key={c.key} scope="col" aria-sort={ariaSort} className={cx('th border-b border-line', c.align === 'right' && 'text-right', c.align === 'center' && 'text-center', c.sticky && 'sticky left-0 bg-subtle z-10', c.className)}>
                    {c.sortable && onSort ? (
                      <button type="button" onClick={() => onSort(c.key, active && sort!.dir === 'desc' ? 'asc' : 'desc')} className={cx('inline-flex items-center gap-1 uppercase hover:text-ink', active && 'text-ink', c.align === 'right' && 'flex-row-reverse')}>
                        {c.header}
                        {active ? (sort!.dir === 'asc' ? <ArrowUp className="h-3 w-3" /> : <ArrowDown className="h-3 w-3" />) : <ChevronsUpDown className="h-3 w-3 opacity-40" />}
                      </button>
                    ) : c.header}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => {
              const k = rowKey(r);
              return (
                <tr key={k} className={cx('group transition-colors', onRowClick && 'cursor-pointer', rowClassName ? rowClassName(r) : 'hover:bg-subtle')}
                  onClick={onRowClick ? () => onRowClick(r) : undefined}
                  onKeyDown={onRowClick ? (e) => { if (e.key === 'Enter' && e.target === e.currentTarget) onRowClick(r); } : undefined}
                  tabIndex={onRowClick ? 0 : undefined}>
                  {selectable && (
                    <td className="td border-b border-line" onClick={(e) => e.stopPropagation()}>
                      <input type="checkbox" aria-label={String(k)} className="accent-[rgb(var(--accent))]" checked={selectable.selected.has(k)}
                        onChange={(e) => { const s = new Set(selectable.selected); if (e.target.checked) s.add(k); else s.delete(k); selectable.onChange(s); }} />
                    </td>
                  )}
                  {visible.map((c) => (
                    <td key={c.key} className={cx('td border-b border-line', c.align === 'right' && 'text-right tabular', c.align === 'center' && 'text-center', c.sticky && 'sticky left-0 bg-surface group-hover:bg-subtle', c.className)}>{c.render(r)}</td>
                  ))}
                </tr>
              );
            })}
          </tbody>
          {footerRow && (
            <tfoot className="bg-subtle/70">
              <tr>
                {selectable && <td className="td" />}
                {visible.map((c) => <td key={c.key} className={cx('td font-semibold', c.align === 'right' && 'text-right tabular')}>{c.footer}</td>)}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
      {meta && onPage && (
        <nav className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm text-muted" aria-label={t.common.page}>
          <span>{f(t.common.results, { n: fmt.int(meta.total) })}</span>
          <div className="flex items-center gap-2">
            {onPerPage && (
              <label className="hidden sm:flex items-center gap-2 text-xs">{t.common.perPage}
                <select className="input h-8 w-20 py-0 text-xs" value={meta.per_page} onChange={(e) => onPerPage(Number(e.target.value))}>
                  {[25, 50, 100, 200].map((n) => <option key={n} value={n}>{n}</option>)}
                </select>
              </label>
            )}
            <IconButton label="Önceki sayfa" disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}><ChevronLeft className="h-4 w-4" /></IconButton>
            <span className="tabular text-ink">{meta.page} {t.common.of} {pages}</span>
            <IconButton label="Sonraki sayfa" disabled={meta.page >= pages} onClick={() => onPage(meta.page + 1)}><ChevronRight className="h-4 w-4" /></IconButton>
          </div>
        </nav>
      )}
    </div>
  );
}
