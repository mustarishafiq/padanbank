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
    band: 'hijau' | 'kuning' | null;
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
};

/** Status dalam aliran duit. */
export type Status = 'kuning' | 'hijau' | 'merah' | 'sah' | 'tunggu';
export type Tab = Exclude<Status, 'tunggu'> | 'asing';

export type Filter = { q: string; bulan: string; susun: 'tarikh' | 'jumlah' };
export type Reason = { key: string; label: string };

export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null };

export type Shared = {
    user: { id: number; name: string; role: string; can_approve: boolean; is_admin: boolean } | null;
    company: { id: number; name: string } | null;
    to_approve: number;
    flash: { id: string; notice: string | null; problem: string | null } | null;
};

/** Susunan ini disemak untuk buta warna: jiran sentiasa boleh dibezakan. */
export const statuses: { key: Status; label: string }[] = [
    { key: 'sah', label: 'Disahkan' },
    { key: 'hijau', label: 'Pasti' },
    { key: 'tunggu', label: 'Tunggu lulus' },
    { key: 'kuning', label: 'Perlu semak' },
    { key: 'merah', label: 'Tiada padanan' },
];

/** "Tunggu lulus" hanya ditunjukkan bila ada bayaran yang menunggu. */
export const shown = (has: (key: Status) => boolean) => statuses.filter((s) => s.key !== 'tunggu' || has('tunggu'));
