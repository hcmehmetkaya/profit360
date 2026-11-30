import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { KeyRound, LifeBuoy, Mail, Trash2, UserPlus, X, Download, AlertTriangle } from 'lucide-react';
import { api, asList } from '@/api/client';
import { qk, useApi, useApiMutation } from '@/api/hooks';
import type { AlertSettings, Company, ProfitRules, Ticket, UsersPayload, Role } from '@/api/types';
import { useAuth } from '@/auth/AuthContext';
import { ConfirmDialog, Modal, useToast } from '@/components/overlay';
import { ErrorState, FormError } from '@/components/states';
import { Badge, Button, Card, CardHeader, Checkbox, IconButton, Input, PageHeader, Select, SkeletonRows, Tabs, Textarea } from '@/components/ui';
import { PasswordInput } from '@/pages/auth/AuthLayout';
import { t, f } from '@/i18n';
import { useUrlState } from '@/lib/filters';
import { fmt } from '@/lib/format';

type Tab = 'company' | 'rules' | 'users' | 'alerts' | 'security' | 'support' | 'data';

export default function Settings() {
  const { can } = useAuth();
  const u = useUrlState();
  const tabs: { value: Tab; label: string; hidden?: boolean }[] = [
    { value: 'company', label: t.settings.tabs.company },
    { value: 'rules', label: t.settings.tabs.rules },
    { value: 'users', label: t.settings.tabs.users, hidden: !can('users.manage') },
    { value: 'alerts', label: t.settings.tabs.alerts },
    { value: 'security', label: t.settings.tabs.security },
    { value: 'support', label: t.settings.tabs.support },
    { value: 'data', label: t.settings.tabs.data, hidden: !can('data.manage') },
  ];
  const requested = u.get('tab', 'company') as Tab;
  const tab = tabs.find((x) => x.value === requested && !x.hidden) ? requested : 'company';
  return (
    <div>
      <PageHeader title={t.settings.title} />
      <Tabs<Tab> className="mb-5" value={tab} onChange={(v) => u.set({ tab: v })} tabs={tabs} />
      <div className="max-w-4xl">
        {tab === 'company' && <CompanyTab />}
        {tab === 'rules' && <RulesTab />}
        {tab === 'users' && <UsersTab />}
        {tab === 'alerts' && <AlertsTab />}
        {tab === 'security' && <SecurityTab />}
        {tab === 'support' && <SupportTab />}
        {tab === 'data' && <DataTab />}
      </div>
    </div>
  );
}

function SaveBar({ loading, disabled, onSave }: { loading: boolean; disabled?: boolean; onSave: () => void }) {
  return <div className="flex justify-end border-t border-line px-5 py-3"><Button loading={loading} disabled={disabled} onClick={onSave}>{t.common.save}</Button></div>;
}

function CompanyTab() {
  const { can, writable, refresh } = useAuth();
  const toast = useToast();
  const q = useApi<{ company: Company }>(qk.company.all, '/company', undefined, { retry: false });
  const [v, setV] = useState<Partial<Company>>({});
  useEffect(() => { if (q.data?.company) setV(q.data.company); }, [q.data]);
  const m = useApiMutation((b: Partial<Company>) => api.put<{ company: Company }>('/company', b), { invalidate: [qk.company.all, qk.onboarding], onSuccess: () => { toast.success(t.common.changesSaved); void refresh(); } });
  if (q.isLoading) return <Card><SkeletonRows rows={4} /></Card>;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const fe = m.error?.fields ?? {};
  const dis = !can('settings.manage') || !writable;
  const s = (k: keyof Company) => (e: { target: { value: string } }) => setV((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Card>
      <CardHeader title={t.settings.company.title} />
      <div className="grid gap-4 px-5 pb-5 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input label={t.settings.company.name} value={v.name ?? ''} onChange={s('name')} error={fe.name} disabled={dis} required />
        <Input label={t.settings.company.legal} value={v.legal_name ?? ''} onChange={s('legal_name')} error={fe.legal_name} disabled={dis} />
        <Input label={t.settings.company.taxOffice} value={v.tax_office ?? ''} onChange={s('tax_office')} error={fe.tax_office} disabled={dis} />
        <Input label={t.settings.company.taxNo} inputMode="numeric" value={v.tax_no ?? ''} onChange={s('tax_no')} error={fe.tax_no} disabled={dis} />
        <Input label={t.settings.company.phone} type="tel" value={v.phone ?? ''} onChange={s('phone')} error={fe.phone} disabled={dis} />
        <Input label={t.settings.company.city} value={v.city ?? ''} onChange={s('city')} error={fe.city} disabled={dis} />
        <Select label={t.settings.company.sector} value={v.sector ?? ''} onChange={s('sector')} disabled={dis} placeholder={t.common.select} options={Object.entries(t.auth.sectors).map(([value, label]) => ({ value, label }))} />
      </div>
      {!dis && <SaveBar loading={m.isPending} onSave={() => m.mutate({ name: v.name, legal_name: v.legal_name, tax_office: v.tax_office, tax_no: v.tax_no, phone: v.phone, city: v.city, sector: v.sector })} />}
    </Card>
  );
}

const MONEY_RULES = ['shipping_estimate', 'service_fee_estimate', 'packaging_per_order', 'return_shipping_estimate', 'return_handling_cost'] as const;

/** GET /company/profit-rules iç biçimi (bp, kuruş) döndürebilir; sunum biçimine çevrilir. */
function normalizeRules(raw: Record<string, unknown>): Partial<ProfitRules> {
  if ('commission_rate' in raw || 'fee_vat_rate' in raw) return raw as Partial<ProfitRules>;
  const kurus = (x: unknown) => (x === null || x === undefined ? null : (Number(x) / 100).toFixed(2));
  const bp = (x: unknown) => (x === null || x === undefined ? null : (Number(x) / 100).toFixed(2));
  const o: Record<string, unknown> = { commission_rate: bp(raw.commission_bp), fee_vat_rate: bp(raw.fee_vat_bp), commission_base: raw.commission_base, default_resellable: raw.default_resellable, fees_include_vat: raw.fees_include_vat };
  MONEY_RULES.forEach((k) => { o[k] = kurus(raw[k]); });
  Object.keys(o).forEach((k) => o[k] === undefined && delete o[k]);
  return o as Partial<ProfitRules>;
}

function RulesTab() {
  const { can, writable } = useAuth();
  const toast = useToast();
  const q = useApi<{ rules: Record<string, unknown> }>(qk.company.rules, '/company/profit-rules', undefined, { retry: false });
  const [v, setV] = useState<Record<string, string | boolean>>({});
  useEffect(() => {
    if (!q.data) return;
    const r = normalizeRules(q.data.rules ?? {});
    setV({ commission_rate: r.commission_rate ?? '', fee_vat_rate: r.fee_vat_rate ?? '20.00', commission_base: r.commission_base ?? 'after_seller_discount', default_resellable: r.default_resellable ?? true, fees_include_vat: r.fees_include_vat ?? true,
      ...Object.fromEntries(MONEY_RULES.map((k) => [k, r[k] ?? ''])) });
  }, [q.data]);
  const m = useApiMutation((b: unknown) => api.put('/company/profit-rules', b), { invalidate: [qk.company.rules, qk.orders.all, qk.dashboard.all], onSuccess: () => toast.success(t.settings.rules.queued) });
  if (q.isLoading) return <Card><SkeletonRows rows={5} /></Card>;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const dis = !can('settings.manage') || !writable;
  const fe = m.error?.fields ?? {};
  const R = t.settings.rules;
  return (
    <Card>
      <CardHeader title={R.title} subtitle={R.help} />
      <div className="grid gap-4 px-5 pb-5 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        <Input label={R.commission_rate} inputMode="decimal" value={String(v.commission_rate ?? '')} onChange={(e) => setV({ ...v, commission_rate: e.target.value })} help={R.commission_rate_help} error={fe.commission_rate} disabled={dis} />
        <Select label={R.commission_base} value={String(v.commission_base ?? '')} onChange={(e) => setV({ ...v, commission_base: e.target.value })} options={Object.entries(R.bases).map(([value, label]) => ({ value, label }))} error={fe.commission_base} disabled={dis} />
        {MONEY_RULES.map((k) => <Input key={k} label={R[k]} inputMode="decimal" value={String(v[k] ?? '')} onChange={(e) => setV({ ...v, [k]: e.target.value })} error={fe[k]} disabled={dis} suffix={<span className="text-xs text-faint">₺</span>} />)}
        <Input label={R.fee_vat_rate} inputMode="decimal" value={String(v.fee_vat_rate ?? '')} onChange={(e) => setV({ ...v, fee_vat_rate: e.target.value })} error={fe.fee_vat_rate} disabled={dis} />
        <div className="space-y-3 sm:col-span-2">
          <Checkbox label={R.fees_include_vat} checked={!!v.fees_include_vat} onChange={(x) => setV({ ...v, fees_include_vat: x })} disabled={dis} />
          <Checkbox label={R.default_resellable} checked={!!v.default_resellable} onChange={(x) => setV({ ...v, default_resellable: x })} disabled={dis} />
        </div>
      </div>
      {!dis && <SaveBar loading={m.isPending} onSave={() => m.mutate(v)} />}
    </Card>
  );
}

function UsersTab() {
  const { me, writable } = useAuth();
  const toast = useToast();
  const q = useApi<UsersPayload>(qk.users.all, '/users', undefined, { retry: false });
  const [invite, setInvite] = useState(false);
  const [rm, setRm] = useState<{ id: number; name: string } | null>(null);
  const role = useApiMutation((b: { id: number; role: Role }) => api.put(`/users/${b.id}/role`, { role: b.role }), { invalidate: [qk.users.all], onSuccess: () => toast.success(t.common.changesSaved) });
  const remove = useApiMutation((id: number) => api.del(`/users/${id}`), { invalidate: [qk.users.all], onSuccess: () => { toast.success(t.common.deleted); setRm(null); } });
  const revoke = useApiMutation((id: number) => api.del(`/invitations/${id}`), { invalidate: [qk.users.all] });
  if (q.isLoading) return <Card><SkeletonRows /></Card>;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const d = q.data!;
  const roleOpts = d.roles.map((r) => ({ value: r.code, label: r.label }));
  return (
    <div className="space-y-4">
      <Card className="overflow-hidden">
        <CardHeader title={t.settings.users.title} actions={<Button size="sm" icon={<UserPlus className="h-3.5 w-3.5" />} disabled={!writable} onClick={() => setInvite(true)}>{t.settings.users.invite}</Button>} />
        <ul className="divide-y divide-line border-t border-line">
          {d.users.map((x) => (
            <li key={x.id} className="flex flex-wrap items-center gap-3 px-5 py-3">
              <span className="flex h-9 w-9 items-center justify-center rounded-full bg-subtle text-xs font-semibold text-muted">{x.name.split(/\s+/).map((s) => s[0]).slice(0, 2).join('')}</span>
              <div className="min-w-0 flex-1"><div className="font-medium text-ink">{x.name}{x.id === me?.user.id && <Badge tone="accent" className="ml-2">{t.settings.users.you}</Badge>}</div><div className="text-xs text-muted">{x.email} · {t.settings.users.lastLogin}: {fmt.dateTime(x.last_login_at)}</div></div>
              <select aria-label={t.common.role} className="input h-9 w-40 py-0 text-[13px]" value={x.role} disabled={x.id === me?.user.id || !writable} onChange={(e) => role.mutate({ id: x.id, role: e.target.value as Role }, { onError: (er) => toast.error(er.fields.role ?? er.message) })}>
                {roleOpts.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
              </select>
              {x.id !== me?.user.id && <IconButton label={t.settings.users.remove} onClick={() => setRm({ id: x.id, name: x.name })}><Trash2 className="h-4 w-4" /></IconButton>}
            </li>
          ))}
        </ul>
      </Card>
      {d.invitations.length > 0 && (
        <Card className="overflow-hidden">
          <CardHeader title={t.settings.users.pending} />
          <ul className="divide-y divide-line border-t border-line">
            {d.invitations.map((i) => (
              <li key={i.id} className="flex items-center gap-3 px-5 py-3 text-sm">
                <Mail className="h-4 w-4 text-faint" />
                <span className="min-w-0 flex-1"><span className="text-ink">{i.email}</span><span className="block text-xs text-muted">{t.roles[i.role] ?? i.role} · {t.settings.users.expires}: {fmt.date(i.expires_at)}</span></span>
                <IconButton label={t.settings.users.revoke} onClick={() => revoke.mutate(i.id)}><X className="h-4 w-4" /></IconButton>
              </li>
            ))}
          </ul>
        </Card>
      )}
      <Card>
        <CardHeader title={t.settings.users.roles} />
        <div className="grid gap-3 px-5 pb-5 sm:grid-cols-2">
          {d.roles.map((r) => (
            <div key={r.code} className="rounded-xl border border-line p-3">
              <div className="font-medium text-ink">{r.label}</div>
              <div className="mt-2 flex flex-wrap gap-1">{r.permissions.map((p) => <Badge key={p}>{t.permissions[p] ?? p}</Badge>)}</div>
            </div>
          ))}
        </div>
      </Card>
      {invite && <InviteModal roles={roleOpts} onClose={() => setInvite(false)} />}
      <ConfirmDialog open={!!rm} onClose={() => setRm(null)} danger title={t.settings.users.remove} body={rm ? f(t.settings.users.removeConfirm, { name: rm.name }) : ''} loading={remove.isPending} onConfirm={() => rm && remove.mutate(rm.id, { onError: (e) => toast.error(e.message) })} />
    </div>
  );
}

function InviteModal({ roles, onClose }: { roles: { value: string; label: string }[]; onClose: () => void }) {
  const toast = useToast();
  const [email, setEmail] = useState('');
  const [role, setRole] = useState('viewer');
  const m = useApiMutation((b: unknown) => api.post('/invitations', b), { invalidate: [qk.users.all], onSuccess: () => { toast.success(t.settings.users.invited); onClose(); } });
  return (
    <Modal open onClose={onClose} title={t.settings.users.inviteTitle} size="sm"
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ email: email.trim(), role })}>{t.settings.users.invite}</Button></>}>
      <div className="space-y-4">
        <FormError error={m.error} />
        <Input label={t.common.email} type="email" value={email} onChange={(e) => setEmail(e.target.value)} error={m.error?.fields.email} required autoFocus />
        <Select label={t.common.role} value={role} onChange={(e) => setRole(e.target.value)} options={roles} error={m.error?.fields.role} />
      </div>
    </Modal>
  );
}

const ALERT_FIELDS = ['low_margin_threshold_pct', 'target_margin_pct', 'return_rate_threshold_pct', 'shipping_increase_pct'] as const;

function AlertsTab() {
  const { can, writable } = useAuth();
  const toast = useToast();
  const q = useApi<AlertSettings | { settings: AlertSettings }>(qk.alerts.settings, '/alerts/settings', undefined, { retry: false });
  const [v, setV] = useState<Record<string, string>>({});
  useEffect(() => {
    if (!q.data) return;
    const d = ('settings' in q.data ? q.data.settings : q.data) as AlertSettings;
    setV(Object.fromEntries(ALERT_FIELDS.map((k) => [k, d[k] ?? ''])));
  }, [q.data]);
  const m = useApiMutation((b: unknown) => api.put('/alerts/settings', b), { invalidate: [qk.alerts.settings], onSuccess: () => toast.success(t.common.changesSaved) });
  if (q.isLoading) return <Card><SkeletonRows rows={3} /></Card>;
  if (q.isError) return <Card><ErrorState error={q.error} onRetry={() => q.refetch()} /></Card>;
  const dis = !can('alerts.manage') || !writable;
  return (
    <Card>
      <CardHeader title={t.settings.alerts.title} subtitle={t.settings.alerts.help} />
      <div className="grid gap-4 px-5 pb-5 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={m.error} /></div>
        {ALERT_FIELDS.map((k) => <Input key={k} label={t.settings.alerts[k]} inputMode="decimal" value={v[k] ?? ''} onChange={(e) => setV({ ...v, [k]: e.target.value })} error={m.error?.fields[k]} disabled={dis} suffix={<span className="text-xs text-faint">%</span>} />)}
      </div>
      {!dis && <SaveBar loading={m.isPending} onSave={() => m.mutate(v)} />}
    </Card>
  );
}

function SecurityTab() {
  const toast = useToast();
  const [cur, setCur] = useState('');
  const [p1, setP1] = useState('');
  const m = useApiMutation((b: unknown) => api.post('/auth/change-password', b), { onSuccess: () => { toast.success(t.settings.security.changed); setCur(''); setP1(''); } });
  return (
    <Card>
      <CardHeader title={t.settings.security.title} icon={<KeyRound className="h-4 w-4" />} />
      <div className="grid max-w-md gap-4 px-5 pb-5">
        <FormError error={m.error} />
        <PasswordInput label={t.settings.security.current} value={cur} onChange={setCur} autoComplete="current-password" error={m.error?.fields.current_password} />
        <PasswordInput label={t.auth.newPassword} value={p1} onChange={setP1} autoComplete="new-password" help={t.auth.passwordHint} error={m.error?.fields.password} />
      </div>
      <SaveBar loading={m.isPending} disabled={!cur || !p1} onSave={() => m.mutate({ current_password: cur, password: p1 })} />
    </Card>
  );
}

function SupportTab() {
  const { me } = useAuth();
  const toast = useToast();
  const [hours, setHours] = useState('24');
  const [reason, setReason] = useState('');
  const [newTicket, setNewTicket] = useState(false);
  const grant = useApiMutation((b: unknown) => api.post('/support/access-grants', b), { onSuccess: () => { toast.success(t.settings.support.granted); setReason(''); } });
  const revoke = useApiMutation(() => api.del('/support/access-grants'), { onSuccess: () => toast.success(t.settings.support.revoked) });
  const tickets = useApi<unknown>(qk.support.all, '/support/tickets', undefined, { retry: false });
  const isOwner = me?.role === 'owner';
  return (
    <div className="space-y-4">
      <Card>
        <CardHeader title={t.settings.support.title} subtitle={t.settings.support.help} icon={<LifeBuoy className="h-4 w-4" />} />
        <div className="px-5 pb-5">
          {!isOwner ? <p className="text-sm text-muted">{t.settings.data.ownerOnly}</p> : (
            <div className="grid gap-4 sm:grid-cols-[160px_1fr_auto] sm:items-end">
              <FormError error={grant.error ?? revoke.error} />
              <Select label={t.settings.support.hours} value={hours} onChange={(e) => setHours(e.target.value)} options={[{ value: '24', label: t.settings.support.h24 }, { value: '72', label: t.settings.support.h72 }]} />
              <Input label={t.settings.support.reason} value={reason} onChange={(e) => setReason(e.target.value)} error={grant.error?.fields.reason} />
              <div className="flex gap-2"><Button loading={grant.isPending} disabled={reason.trim().length < 3} onClick={() => grant.mutate({ hours: Number(hours), reason })}>{t.settings.support.grant}</Button><Button variant="ghost" loading={revoke.isPending} onClick={() => revoke.mutate(undefined)}>{t.settings.support.revoke}</Button></div>
            </div>
          )}
        </div>
      </Card>
      <Card className="overflow-hidden">
        <CardHeader title={t.settings.support.tickets} actions={<Button size="sm" variant="secondary" onClick={() => setNewTicket(true)}>{t.settings.support.newTicket}</Button>} />
        {tickets.isLoading ? <SkeletonRows rows={3} /> : tickets.isError ? <ErrorState error={tickets.error} compact /> : !asList(tickets.data).length ? <p className="px-5 pb-5 text-sm text-muted">{t.settings.support.noTickets}</p> : (
          <ul className="divide-y divide-line border-t border-line">{asList<Ticket>(tickets.data).map((x) => <li key={x.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm"><span className="min-w-0"><span className="block truncate text-ink">{x.subject}</span><span className="text-xs text-faint">#{x.id} · {fmt.dateTime(x.updated_at ?? x.created_at)}</span></span><Badge>{x.status}</Badge></li>)}</ul>
        )}
      </Card>
      {newTicket && <TicketModal onClose={() => setNewTicket(false)} />}
    </div>
  );
}

function TicketModal({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const m = useApiMutation((b: unknown) => api.post('/support/tickets', b), { invalidate: [qk.support.all], onSuccess: () => { toast.success(t.common.done); onClose(); } });
  return (
    <Modal open onClose={onClose} title={t.settings.support.newTicket}
      footer={<><Button variant="secondary" onClick={onClose}>{t.common.cancel}</Button><Button loading={m.isPending} onClick={() => m.mutate({ subject, message: body })}>{t.settings.support.send}</Button></>}>
      <div className="space-y-4"><FormError error={m.error} />
        <Input label={t.settings.support.subject} value={subject} onChange={(e) => setSubject(e.target.value)} error={m.error?.fields.subject} required autoFocus />
        <Textarea label={t.settings.support.message} rows={6} value={body} onChange={(e) => setBody(e.target.value)} error={m.error?.fields.message} required />
      </div>
    </Modal>
  );
}

function DataTab() {
  const { me, setMe } = useAuth();
  const toast = useToast();
  const nav = useNavigate();
  const [confirm, setConfirm] = useState('');
  const [open, setOpen] = useState(false);
  const exp = useApiMutation(() => api.post<{ export_id?: number }>('/data/export'), { onSuccess: () => toast.success(t.settings.data.exportQueued) });
  const del = useApiMutation((b: unknown) => api.post('/data/delete-company', b), {
    onSuccess: async () => { toast.success(t.settings.data.deleted); const m = await api.get<import('@/api/types').Me>('/auth/me').catch(() => null); setMe(m); nav('/select-company'); },
  });
  const name = me?.company?.name ?? '';
  return (
    <div className="space-y-4">
      <Card>
        <CardHeader title={t.settings.data.exportTitle} subtitle={t.settings.data.exportHelp} icon={<Download className="h-4 w-4" />} />
        <div className="px-5 pb-5"><FormError error={exp.error} /><Button className="mt-2" variant="secondary" loading={exp.isPending} onClick={() => exp.mutate(undefined)}>{t.settings.data.exportCta}</Button></div>
      </Card>
      <Card className="border-loss/30">
        <CardHeader title={<span className="text-loss">{t.settings.data.deleteTitle}</span>} subtitle={t.settings.data.deleteHelp} icon={<AlertTriangle className="h-4 w-4 text-loss" />} />
        <div className="px-5 pb-5"><Button variant="danger" icon={<Trash2 className="h-4 w-4" />} onClick={() => setOpen(true)}>{t.settings.data.deleteCta}</Button></div>
      </Card>
      <ConfirmDialog open={open} onClose={() => setOpen(false)} danger title={t.settings.data.deleteTitle} body={t.settings.data.deleteHelp} confirmLabel={t.settings.data.deleteCta} loading={del.isPending}
        onConfirm={() => { if (confirm.trim() === name) del.mutate({ confirm_name: confirm.trim() }); }}>
        <Input wrapClass="mt-4" label={f(t.settings.data.deleteConfirmLabel, { name })} value={confirm} onChange={(e) => setConfirm(e.target.value)} error={confirm && confirm.trim() !== name ? t.validation.confirmName : del.error?.fields.confirm_name} />
        {del.error && <div className="mt-3"><FormError error={del.error} /></div>}
      </ConfirmDialog>
    </div>
  );
}
