import type { ApiErrorBody } from './types';
import { t } from '@/i18n';

/** Normalize edilmiş API hatası — tüm ekranlar yalnız bunu görür. */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly fields: Record<string, string>;
  readonly extra: Omit<ApiErrorBody['error'], 'code' | 'message' | 'fields'>;
  constructor(status: number, code: string, message: string, fields: Record<string, string> = {}, extra: ApiErrorBody['error'] | Record<string, never> = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.fields = fields;
    const { code: _c, message: _m, fields: _f, ...rest } = extra as ApiErrorBody['error'];
    void _c; void _m; void _f;
    this.extra = rest;
  }
  get isNotImplemented() { return this.status === 404 || this.status === 405; }
}

type GlobalEvent = 'unauthenticated' | 'maintenance' | 'no_company' | 'rate_limited';
const listeners = new Map<GlobalEvent, Set<(e: ApiError) => void>>();
export function onApiEvent(ev: GlobalEvent, fn: (e: ApiError) => void): () => void {
  if (!listeners.has(ev)) listeners.set(ev, new Set());
  listeners.get(ev)!.add(fn);
  return () => listeners.get(ev)!.delete(fn);
}
function emit(ev: GlobalEvent, e: ApiError) { listeners.get(ev)?.forEach((fn) => fn(e)); }

let csrfToken: string | null = null;
export function setCsrf(token: string | null | undefined) { if (token) csrfToken = token; }

const BASE = '/api/v1';

export type Query = Record<string, string | number | boolean | null | undefined | (string | number)[]>;

export function qs(q?: Query): string {
  if (!q) return '';
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(q)) {
    if (v === undefined || v === null || v === '') continue;
    p.set(k, Array.isArray(v) ? v.join(',') : String(v));
  }
  const s = p.toString();
  return s ? `?${s}` : '';
}

interface Opts { query?: Query; body?: unknown; form?: FormData; signal?: AbortSignal; raw?: boolean; silent?: boolean }

async function refreshCsrf(): Promise<void> {
  const r = await fetch(`${BASE}/auth/csrf`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
  if (r.ok) setCsrf(((await r.json()) as { csrf?: string }).csrf);
}

async function toError(res: Response): Promise<ApiError> {
  let body: Partial<ApiErrorBody> | null = null;
  try { body = (await res.json()) as ApiErrorBody; } catch { /* JSON olmayan yanıt */ }
  const e = body?.error;
  if (e) return new ApiError(res.status, e.code, e.message || t.errors.generic, e.fields ?? {}, e);
  const code = res.status === 404 ? 'not_found' : res.status >= 500 ? 'server_error' : 'http_' + res.status;
  return new ApiError(res.status, code, res.status === 404 ? t.errors.notImplemented : t.errors.generic);
}

async function send(method: string, path: string, o: Opts, retried = false): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  let body: BodyInit | undefined;
  if (o.form) body = o.form;
  else if (o.body !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(o.body); }
  if (method !== 'GET' && method !== 'HEAD') {
    if (!csrfToken) await refreshCsrf().catch(() => undefined);
    if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
  }
  let res: Response;
  try {
    res = await fetch(BASE + path + qs(o.query), { method, headers, body, credentials: 'same-origin', signal: o.signal });
  } catch (err) {
    if ((err as Error).name === 'AbortError') throw err;
    throw new ApiError(0, 'network_error', t.errors.network);
  }
  if (res.ok) return res;
  const e = await toError(res);
  // 419: güvenlik anahtarını yenile ve isteği BİR kez otomatik tekrarla
  if (res.status === 419 && !retried) { await refreshCsrf().catch(() => undefined); return send(method, path, o, true); }
  if (!o.silent) {
    if (e.status === 401) emit('unauthenticated', e);
    else if (e.status === 503 && e.code === 'maintenance') emit('maintenance', e);
    else if (e.status === 409 && e.code === 'no_company') emit('no_company', e);
    else if (e.status === 429) emit('rate_limited', e);
  }
  throw e;
}

async function json<T>(method: string, path: string, o: Opts = {}): Promise<T> {
  const res = await send(method, path, o);
  if (res.status === 204) return undefined as T;
  const ct = res.headers.get('content-type') ?? '';
  if (!ct.includes('json')) return (await res.blob()) as unknown as T;
  const data = (await res.json()) as T & { csrf?: string };
  if (data && typeof data === 'object' && typeof data.csrf === 'string') setCsrf(data.csrf);
  return data;
}

export const api = {
  get: <T>(path: string, query?: Query, o: Omit<Opts, 'query'> = {}) => json<T>('GET', path, { ...o, query }),
  post: <T>(path: string, body?: unknown, o: Opts = {}) => json<T>('POST', path, { ...o, body: body ?? {} }),
  put: <T>(path: string, body?: unknown, o: Opts = {}) => json<T>('PUT', path, { ...o, body: body ?? {} }),
  del: <T>(path: string, o: Opts = {}) => json<T>('DELETE', path, o),
  upload: <T>(path: string, form: FormData) => json<T>('POST', path, { form }),
  /** Dosya indirme (CSV/XLSX) ya da yazdırılabilir HTML (PDF). JSON dönerse çağırana verir (ör. asenkron `export_id`). */
  async download(method: 'GET' | 'POST', path: string, o: { query?: Query; body?: unknown; fallbackName?: string } = {}): Promise<unknown | null> {
    const res = await send(method, path, { query: o.query, body: method === 'POST' ? o.body ?? {} : undefined });
    const ct = res.headers.get('content-type') ?? '';
    if (ct.includes('application/json')) return res.json();
    const blob = await res.blob();
    const cd = res.headers.get('content-disposition') ?? '';
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
    const name = m ? decodeURIComponent(m[1]) : o.fallbackName ?? 'profit360-export';
    const url = URL.createObjectURL(blob);
    if (ct.includes('text/html')) {
      window.open(url, '_blank', 'noopener');
    } else {
      const a = document.createElement('a');
      a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
    }
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
    return null;
  },
};

/** Liste uçları farklı zarflar döndürebilir: `[...]`, `{data:[...]}` ya da `{<anahtar>:[...]}`. Tek yerde çözülür. */
export function asList<T>(x: unknown, key?: string): T[] {
  if (Array.isArray(x)) return x as T[];
  if (x && typeof x === 'object') {
    const o = x as Record<string, unknown>;
    if (key && Array.isArray(o[key])) return o[key] as T[];
    if (Array.isArray(o.data)) return o.data as T[];
    if (Array.isArray(o.rows)) return o.rows as T[];
    if (Array.isArray(o.items)) return o.items as T[];
  }
  return [];
}
