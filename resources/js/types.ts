export type Invoice = {
    id: number;
    number: string;
    customer: string;
    date: string;
    amount_sen: number;
    balance_sen: number;
    allocated_sen: number;
    written_off_sen: number;
};

export type Pairing = {
    id: number;
    band: 'certain' | 'review' | null;
    score: number | null;
    reasons: { label: string; points: number }[];
    difference_sen: number;
    status: 'suggested' | 'pending' | 'confirmed';
    by_model: boolean;
    close_balance: boolean;
    request: { by: string; at: string; mine: boolean } | null;
    decided: string | null;
    invoices: Invoice[];
};

export type Row = {
    id: number;
    date: string;
    description: string;
    reference: string;
    amount_sen: number;
    pairing: Pairing | null;
    aside: { reason: string; note: string | null; by: string } | null;
    returned: { note: string; by: string } | null;
    /** Confirming it makes a request that someone else must approve. */
    needs_second: boolean;
    /** Part of an open warning about split payments. */
    split: { sen: number; days: number } | null;
};

export type Split = {
    id: number;
    payer: string;
    total_sen: number;
    limit_sen: number;
    days: number;
    why: string;
    payments: Row[];
    earlier: { count: number; by: string; at: string; note: string } | null;
    can_check: boolean;
    mine: boolean;
};

/** Status in the money flow. */
export type Status = 'review' | 'certain' | 'unmatched' | 'confirmed' | 'pending';
export type Tab = Exclude<Status, 'pending'> | 'aside';

export type Filter = { q: string; month: string; sort: 'date' | 'amount' };

export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null };

export type Shared = {
    user: { id: number; name: string; role: string; can_approve: boolean; is_admin: boolean } | null;
    company: { id: number; name: string } | null;
    to_approve: number;
    to_check: number;
    flash: { id: string; notice: string | null; problem: string | null } | null;
};

/** This order was checked for colour blindness: neighbours can always be told apart. */
export const statuses: { key: Status; label: string }[] = [
    { key: 'confirmed', label: 'Confirmed' },
    { key: 'certain', label: 'Certain' },
    { key: 'pending', label: 'In approval' },
    { key: 'review', label: 'To review' },
    { key: 'unmatched', label: 'No match' },
];

/** "In approval" is only shown when payments are waiting. */
export const shown = (has: (key: Status) => boolean) => statuses.filter((s) => s.key !== 'pending' || has('pending'));
