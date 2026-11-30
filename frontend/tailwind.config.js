/** @type {import('tailwindcss').Config} */
const v = (name) => `rgb(var(--${name}) / <alpha-value>)`;

export default {
  content: ['./index.html', './src/**/*.{ts,tsx}'],
  darkMode: 'class',
  theme: {
    extend: {
      fontFamily: {
        sans: ['Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'sans-serif'],
        mono: ['ui-monospace', 'SFMono-Regular', 'Menlo', 'monospace'],
      },
      colors: {
        bg: v('bg'),
        surface: v('surface'),
        subtle: v('subtle'),
        line: v('line'),
        ink: v('ink'),
        muted: v('muted'),
        faint: v('faint'),
        accent: { DEFAULT: v('accent'), strong: v('accent-strong'), soft: v('accent-soft'), ink: v('accent-ink') },
        navy: { 950: '#070D1A', 900: '#0B1324', 850: '#0D1629', 800: '#0F172A', 700: '#1A2540', 600: '#24314F' },
        loss: { DEFAULT: v('loss'), soft: v('loss-soft') },
        warn: { DEFAULT: v('warn'), soft: v('warn-soft') },
        gain: { DEFAULT: v('gain'), soft: v('gain-soft') },
        info: { DEFAULT: v('info'), soft: v('info-soft') },
      },
      boxShadow: {
        card: '0 1px 2px rgb(15 23 42 / 0.04), 0 1px 3px rgb(15 23 42 / 0.06)',
        pop: '0 10px 30px -8px rgb(2 6 23 / 0.25), 0 4px 10px -4px rgb(2 6 23 / 0.12)',
      },
      borderRadius: { xl: '0.875rem', '2xl': '1.125rem' },
      keyframes: {
        shimmer: { '100%': { transform: 'translateX(100%)' } },
        'slide-in': { from: { transform: 'translateX(100%)' }, to: { transform: 'translateX(0)' } },
        'fade-in': { from: { opacity: '0' }, to: { opacity: '1' } },
        'pop-in': { from: { opacity: '0', transform: 'translateY(4px) scale(.98)' }, to: { opacity: '1', transform: 'none' } },
      },
      animation: {
        shimmer: 'shimmer 1.4s infinite',
        'slide-in': 'slide-in .22s cubic-bezier(.2,.8,.2,1)',
        'fade-in': 'fade-in .15s ease-out',
        'pop-in': 'pop-in .14s ease-out',
      },
    },
  },
  plugins: [],
};
