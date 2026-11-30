import { useState, type ReactNode } from 'react';
import { CheckCircle2, Eye, EyeOff } from 'lucide-react';
import { Logo } from '@/components/Logo';
import { Input } from '@/components/ui';
import { ThemeToggle } from '@/layout/Topbar';
import { t } from '@/i18n';

export function AuthLayout({ title, subtitle, children, footer }: { title: ReactNode; subtitle?: ReactNode; children: ReactNode; footer?: ReactNode }) {
  return (
    <div className="flex min-h-screen bg-bg">
      <aside className="relative hidden w-[44%] max-w-[620px] flex-col justify-between overflow-hidden bg-navy-900 p-10 text-white lg:flex">
        <div aria-hidden className="pointer-events-none absolute -right-40 -top-40 h-[480px] w-[480px] rounded-full bg-accent/10 blur-3xl" />
        <div aria-hidden className="pointer-events-none absolute -bottom-48 -left-24 h-[420px] w-[420px] rounded-full bg-blue-500/10 blur-3xl" />
        <Logo light />
        <div className="relative">
          <p className="text-sm font-medium uppercase tracking-[0.16em] text-accent">{t.brand.name}</p>
          <h1 className="mt-3 text-[34px] font-semibold leading-tight tracking-tight">{t.brand.slogan}</h1>
          <ul className="mt-8 space-y-3.5">
            {t.auth.heroPoints.map((p) => <li key={p} className="flex gap-3 text-[15px] text-slate-300"><CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-accent" aria-hidden />{p}</li>)}
          </ul>
          <HeroCard />
        </div>
        <p className="relative text-xs text-slate-500">{t.auth.heroFoot}</p>
      </aside>
      <main className="flex flex-1 flex-col">
        <div className="flex items-center justify-between px-5 py-4 sm:px-8">
          <Logo className="lg:invisible" />
          <ThemeToggle />
        </div>
        <div className="flex flex-1 items-start justify-center px-5 pb-12 pt-4 sm:items-center sm:px-8">
          <div className="w-full max-w-[420px]">
            <h2 className="text-2xl font-semibold tracking-tight text-ink">{title}</h2>
            {subtitle && <p className="mt-1.5 text-sm text-muted">{subtitle}</p>}
            <div className="mt-7">{children}</div>
            {footer && <div className="mt-6 text-center text-sm text-muted">{footer}</div>}
          </div>
        </div>
      </main>
    </div>
  );
}

/** Tanıtım kartı: bir siparişin satıştan kâra dökümü (örnek, gerçek veri değildir). */
function HeroCard() {
  const rows: [string, string, string][] = [['Satış (KDV hariç)', '1.249,17 ₺', 'text-white'], ['Ürün maliyeti', '−612,40 ₺', 'text-slate-400'], ['Komisyon', '−224,85 ₺', 'text-slate-400'], ['Kargo + hizmet', '−96,20 ₺', 'text-slate-400']];
  return (
    <div className="mt-10 rounded-2xl border border-white/10 bg-white/[0.04] p-5 backdrop-blur" aria-hidden>
      <div className="flex items-center justify-between text-xs text-slate-400"><span>Sipariş #TY-48213</span><span className="rounded-full bg-accent/15 px-2 py-0.5 text-accent">Kesinleşmiş</span></div>
      <div className="mt-3 space-y-1.5 text-sm">{rows.map(([k, v, c]) => <div key={k} className="flex justify-between"><span className="text-slate-400">{k}</span><span className={`tabular ${c}`}>{v}</span></div>)}</div>
      <div className="mt-3 flex items-center justify-between border-t border-white/10 pt-3"><span className="text-sm font-medium">Gerçek kâr</span><span className="text-lg font-semibold tabular text-accent">315,72 ₺ <span className="text-xs text-slate-400">%25,3</span></span></div>
    </div>
  );
}

export function PasswordInput(props: { label: string; value: string; onChange: (v: string) => void; error?: string | null; help?: string; autoComplete?: string; required?: boolean }) {
  const [show, setShow] = useState(false);
  return (
    <Input label={props.label} type={show ? 'text' : 'password'} value={props.value} onChange={(e) => props.onChange(e.target.value)} error={props.error} help={props.help} autoComplete={props.autoComplete} required={props.required}
      suffix={<button type="button" onClick={() => setShow(!show)} aria-label={show ? t.auth.hidePassword : t.auth.showPassword} className="rounded p-1 text-faint hover:text-ink">{show ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}</button>} />
  );
}
