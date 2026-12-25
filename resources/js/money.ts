const exact = new Intl.NumberFormat('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const whole = new Intl.NumberFormat('en-MY', { maximumFractionDigits: 0 });
const compact = new Intl.NumberFormat('en-MY', { notation: 'compact', maximumFractionDigits: 1 });

/** Server hantar sen. Pembahagian dengan 100 hanya untuk paparan. */
export const rm = (sen: number) => `${sen < 0 ? '-' : ''}RM${exact.format(Math.abs(sen) / 100)}`;
export const rmWhole = (sen: number) => `RM${whole.format(sen / 100)}`;
/** RM9,400 / RM65.2K */
export const rmShort = (sen: number) => (sen < 1_000_000 ? rmWhole(sen) : `RM${compact.format(sen / 100)}`);

const months = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];
/** "2026-09-14" -> "14 Sep" */
export const day = (iso: string) => `${Number(iso.slice(8, 10))} ${months[Number(iso.slice(5, 7)) - 1]}`;
/** "2026-09" -> "Sep 2026" */
export const month = (iso: string) => `${months[Number(iso.slice(5, 7)) - 1]} ${iso.slice(0, 4)}`;
