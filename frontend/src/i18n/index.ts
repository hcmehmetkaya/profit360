import { tr } from './tr';

/** Etkin sözlük. İleride dil seçimi eklendiğinde burada `me.user.locale` ile seçilir. */
export const t = tr;
export type Dict = typeof tr;

/** "{n} sipariş" → değişken yerleştirme. */
export function f(template: string, vars: Record<string, string | number | null | undefined>): string {
  return template.replace(/\{(\w+)\}/g, (_, k: string) => (vars[k] === undefined || vars[k] === null ? '' : String(vars[k])));
}
