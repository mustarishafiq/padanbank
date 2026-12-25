const exact = new Intl.NumberFormat('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const whole = new Intl.NumberFormat('en-MY', { maximumFractionDigits: 0 });
const compact = new Intl.NumberFormat('en-MY', { notation: 'compact', maximumFractionDigits: 1 });

/** The server sends sen. Dividing by 100 is only for display. */
export const rm = (sen: number) => `${sen < 0 ? '-' : ''}RM${exact.format(Math.abs(sen) / 100)}`;
export const rmWhole = (sen: number) => `RM${whole.format(sen / 100)}`;
/** RM9,400 / RM65.2K */
export const rmShort = (sen: number) => (sen < 1_000_000 ? rmWhole(sen) : `RM${compact.format(sen / 100)}`);

/** plural(1, 'invoice') -> "1 invoice" */
export const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString('en-MY')} ${n === 1 ? one : many}`;

const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
/** "2026-09-14" -> "14 Sep" */
export const day = (iso: string) => `${Number(iso.slice(8, 10))} ${months[Number(iso.slice(5, 7)) - 1]}`;
/** "2026-09" -> "Sep 2026" */
export const month = (iso: string) => `${months[Number(iso.slice(5, 7)) - 1]} ${iso.slice(0, 4)}`;
