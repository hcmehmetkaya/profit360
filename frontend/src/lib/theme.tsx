import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react';

export type ThemePref = 'light' | 'dark' | 'system';
interface ThemeCtx { pref: ThemePref; dark: boolean; setPref: (p: ThemePref) => void; cycle: () => void }
const Ctx = createContext<ThemeCtx | null>(null);
const KEY = 'p360.theme';

function readPref(): ThemePref {
  try { const v = localStorage.getItem(KEY); return v === 'light' || v === 'dark' ? v : 'system'; } catch { return 'system'; }
}
const mq = () => window.matchMedia('(prefers-color-scheme: dark)');

export function ThemeProvider({ children }: { children: ReactNode }) {
  const [pref, setPrefState] = useState<ThemePref>(readPref);
  const [sysDark, setSysDark] = useState(() => mq().matches);
  useEffect(() => {
    const m = mq(); const h = (e: MediaQueryListEvent) => setSysDark(e.matches);
    m.addEventListener('change', h); return () => m.removeEventListener('change', h);
  }, []);
  const dark = pref === 'dark' || (pref === 'system' && sysDark);
  useEffect(() => {
    document.documentElement.classList.toggle('dark', dark);
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? '#0B1324' : '#F6F7F9');
  }, [dark]);
  const setPref = useCallback((p: ThemePref) => { setPrefState(p); try { localStorage.setItem(KEY, p); } catch { /* yok say */ } }, []);
  const cycle = useCallback(() => setPref(pref === 'system' ? (dark ? 'light' : 'dark') : pref === 'dark' ? 'light' : 'dark'), [pref, dark, setPref]);
  return <Ctx.Provider value={{ pref, dark, setPref, cycle }}>{children}</Ctx.Provider>;
}

export function useTheme(): ThemeCtx {
  const c = useContext(Ctx);
  if (!c) throw new Error('ThemeProvider eksik');
  return c;
}
