import { useState } from 'react';
import { Pencil, Plus, Receipt, Repeat, Trash2 } from 'lucide-react';
import { api, asList, type Query } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { Expense, ExpenseCategory } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { DataTable } from '@/components/DataTable';
import { FilterBar, useStoresLite } from '@/components/FilterBar';
import { Money } from '@/components/finance';
import { ConfirmDialog, Modal, useToast } from '@/components/overlay';
import { EmptyState, ErrorState, FormError, LockedFeature } from '@/components/states';
import { Badge, Button, Card, Checkbox, IconButton, Input, PageHeader, Select, SkeletonRows } from '@/components/ui';
import { t } from '@/i18n';
import { useGlobalFilters } from '@/lib/filters';
import { fmt, isoDate, num } from '@/lib/format';

export default function Expenses() {
  const { hasFeature, can, writable } = useAuth();
  const { filters } = useGlobalFilters();
  const toast = useToast();
  const q = useApi<unknown>([...qk.expenses.all, filters], hasFeature('expenses') ? '/expenses' : null, filters as Query, { retry: false });
  const cats = useApi<unknown>(qk.expenses.categories, hasFeature('expenses') ? '/expense-categories' : null, undefined, { retry: false, staleTime: 10 * 60_000 });
  const categories = asList<ExpenseCategory>(cats.data, 'categories');
  const rows = asList<Expense>(q.data);
  const [edit, setEdit] = useState<Expense | 'new' | null>(null);
  const [del, setDel] = useState<Expense | null>(null);
  const rm = useApiMutation((id: number) => api.del(`/expenses/${id}`), { invalidate: [qk.expenses.all, qk.dashboard.all, qk.reports.all], onSuccess: () => { toast.success(t.common.deleted); setDel(null); } });
  if (!hasFeature('expenses')) return <div><PageHeader title={t.expenses.title} subtitle={t.expenses.subtitle} /><Card><LockedFeature feature="expenses" /></Card></div>;
  const editable = can('expenses.manage') && writable;
  const total = rows.reduce((s, r) => s + (num(r.amount) ?? 0), 0);
  const recurring = rows.filter((r) => r.recurring === 'monthly').reduce((s, r) => s + (num(r.amount) ?? 0), 0);
  const catName = (id: number, fallback?: string) => fallback ?? categories.find((c) => c.id === id)?.name ?? '—';
  return (
    <div>
      <PageHeader title={t.expenses.title} subtitle={t.expenses.subtitle} actions={can('expenses.manage') && <Button icon={<Plus className="h-4 w-4" />} disabled={!writable} onClick={() => setEdit('new')}>{t.expenses.add}</Button>} />
      <FilterBar hide={['marketplace', 'category', 'brand', 'product']} />
      <div className="mb-4 grid grid-cols-2 gap-3 sm:max-w-xl">
        <div className="card p-4"><div className="text-xs text-muted">{t.expenses.monthTotal}</div><div className="mt-1 text-xl font-semibold tabular">{fmt.money(total)}</div></div>
        <div className="card p-4"><div className="text-xs text-muted">{t.expenses.recurringTotal}</div><div className="mt-1 text-xl font-semibold tabular">{fmt.money(recurring)}</div></div>
      </div>
      <Card className="overflow-hidden">
        {q.isLoading ? <SkeletonRows /> : q.isError ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : !rows.length ? (
          <EmptyState icon={<Receipt className="h-6 w-6" />} title={t.expenses.empty} body={t.expenses.emptyBody} actions={editable && <Button onClick={() => setEdit('new')}>{t.expenses.add}</Button>} />
        ) : (
          <DataTable<Expense> rows={rows} rowKey={(r) => r.id} columns={[
            { key: 'expense_date', header: t.expenses.date, render: (r) => <span className="text-muted">{fmt.date(r.expense_date)}</span> },
            { key: 'category', header: t.expenses.category, render: (r) => catName(r.category_id, r.category_name) },
            { key: 'description', header: t.common.description, render: (r) => <span className="flex items-center gap-2"><span className="max-w-[320px] truncate text-ink">{r.description}</span>{r.recurring === 'monthly' && <Badge tone="blue" icon={<Repeat className="h-3 w-3" />}>{t.expenses.recurringBadge}</Badge>}</span> },
            { key: 'vat_pct', header: t.common.vat, align: 'right', render: (r) => fmt.pct(r.vat_pct) },
            { key: 'amount', header: t.common.amount, align: 'right', render: (r) => <Money value={r.amount} className="font-medium" /> },
            { key: 'a', header: '', align: 'right', render: (r) => editable && <span className="inline-flex"><IconButton label={t.common.edit} onClick={() => setEdit(r)}><Pencil className="h-4 w-4" /></IconButton><IconButton label={t.common.delete} onClick={() => setDel(r)}><Trash2 className="h-4 w-4" /></IconButton></span> },
          ]} />
        )}
      </Card>
      {edit && <ExpenseModal expense={edit === 'new' ? null : edit} categories={categories} onClose={() => setEdit(null)} />}
      <ConfirmDialog open={!!del} onClose={() => setDel(null)} danger title={t.common.delete} body={t.expenses.deleteConfirm} loading={rm.isPending} onConfirm={() => del && rm.mutate(del.id)} />
    </div>
  );
}

function ExpenseModal({ expense, categories, onClose }: { expense: Expense | null; categories: ExpenseCategory[]; onClose: () => void }) {
  const toast = useToast();
  const stores = useStoresLite();
  const [v, setV] = useState({
    category_id: expense ? String(expense.category_id) : '', description: expense?.description ?? '', expense_date: expense?.expense_date ?? isoDate(new Date()),
    amount: expense?.amount ?? '', vat_pct: expense?.vat_pct ?? '20', store_id: expense?.store_id ? String(expense.store_id) : '', recurring: expense?.recurring === 'monthly',
  });
  const m = useApiMutation((b: unknown) => (expense ? api.put(`/expenses/${expense.id}`, b) : api.post('/expenses', b)), {
    invalidate: [qk.expenses.all, qk.dashboard.all, qk.reports.all], onSuccess: () => { toast.success(t.common.changesSaved); onClose(); },
  });
  const fe = m.error?.fields ?? {};
  const submit = () => m.mutate({ category_id: Number(v.category_id), description: v.description, expense_date: v.expense_date, amount: v.amount, vat_pct: v.vat_pct || undefined, store_id: v.store_id ? Number(v.store_id) : null, recurring: v.recurring ? 'monthly' : null });
  return (
    <Modal open onClose={onClose} title={expense ? t.expenses.editTitle : t.expenses.addTitle}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={submit}>{t.common.save}</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Select label={t.expenses.category} value={v.category_id} onChange={(e) => setV({ ...v, category_id: e.target.value })} placeholder={t.common.select} options={categories.map((c) => ({ value: String(c.id), label: c.name }))} error={fe.category_id} required />
        <Input type="date" label={t.expenses.date} value={v.expense_date} onChange={(e) => setV({ ...v, expense_date: e.target.value })} error={fe.expense_date} required />
        <Input wrapClass="sm:col-span-2" label={t.common.description} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} error={fe.description} required />
        <Input label={t.expenses.amount} inputMode="decimal" placeholder="0,00" value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value })} error={fe.amount} required />
        <Input label={t.expenses.vat} inputMode="decimal" value={v.vat_pct} onChange={(e) => setV({ ...v, vat_pct: e.target.value })} error={fe.vat_pct} />
        <Select label={t.expenses.storeOpt} value={v.store_id} onChange={(e) => setV({ ...v, store_id: e.target.value })} placeholder="—" options={stores.map((s) => ({ value: String(s.id), label: s.name }))} />
        <div className="flex items-end pb-2"><Checkbox label={t.expenses.recurring} checked={v.recurring} onChange={(x) => setV({ ...v, recurring: x })} /></div>
      </div>
    </Modal>
  );
}
