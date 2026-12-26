import { day } from './money';

export type Debt = {
    customer: string;
    tab: 'now' | 'waiting' | 'check';
    sen: number;
    days: number;
    count: number;
    invoices: { number: string; due: string; days: number; sen: number; maybe: boolean }[];
    maybe: { sen: number; count: number; in: string | null };
    phone: string | null;
    email: string | null;
    tone: number;
    messages: string[];
    pause: { id: number; until: string; note: string | null; by: string } | null;
    rest_until: string | null;
    past: { id: number; tone: string; channel: string; sen: number; by: string; at: string }[];
};

/** The same four groups as the server: 1-30, 31-60, 61-90 and over 90 days. */
export const late = (days: number) => Math.min(3, Math.max(0, Math.ceil(days / 30) - 1));

/** "2026-09-14" -> "14 Sep 2026" */
export const longDay = (iso: string) => `${day(iso)} ${iso.slice(0, 4)}`;

/** 60123456789 -> 012-345 6789. Other countries keep their code. */
export const phoneText = (digits: string) => (digits.startsWith('60') ? `0${digits.slice(2)}`.replace(/^(01\d|0\d)(\d+)(\d{4})$/, '$1-$2 $3') : `+${digits}`);
