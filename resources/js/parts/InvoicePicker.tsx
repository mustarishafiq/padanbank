import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { rm } from '../money';
import type { Invoice, Row } from '../types';
import CloseBalance from './CloseBalance';
import Icon from './Icon';
import Modal from './Modal';

type Props = { row: Row; limit: number; still: boolean; onClose: () => void; onBack?: () => void; onAside?: () => void; large: boolean };

export default function InvoicePicker({ row, limit, still, onClose, onBack, onAside, large }: Props) {
    const sen = row.amount_sen;
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<Invoice[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [picked, setPicked] = useState<Invoice[]>([]);
    const [close, setClose] = useState(false);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        const abort = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`/open-invoices?${new URLSearchParams({ q: query, sen: String(sen) })}`, { signal: abort.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error(String(response.status));
                setFound(await response.json());
                setFailed(false);
            } catch {
                if (!abort.signal.aborted) setFailed(true);
            }
        }, 200);
        return () => { clearTimeout(timer); abort.abort(); };
    }, [query, sen]);

    const total = picked.reduce((sum, i) => sum + i.balance_sen, 0);
    const left = sen - total;
    const small = left < 0 && -left <= limit;
    const has = (i: Invoice) => picked.some((p) => p.id === i.id);
    // Chosen invoices stay visible even when the search changes.
    const list = [...picked.filter((p) => !found?.some((f) => f.id === p.id)), ...(found ?? [])];

    return (
        <Modal
            still={still}
            title="Choose invoices"
            onClose={onClose}
            onBack={onBack}
            footer={
                <>
                    {small && <CloseBalance sen={-left} checked={close} onChange={setClose} />}
                    <div className={`balance ${picked.length > 0 && left === 0 ? 'exact' : ''}`} role="status">
                        <span>{picked.length === 0 ? 'No invoices chosen yet' : left === 0 ? 'Exact amount' : left > 0 ? `${rm(left)} over` : small && close ? `${rm(-left)} short, balance will be closed` : `${rm(-left)} short, balance stays open`}</span>
                        <div className="meter"><i style={{ width: `${Math.min(100, (total / sen) * 100)}%` }} /></div>
                    </div>
                    <button className="primary" disabled={busy || picked.length === 0} onClick={() => router.post(`/payments/${row.id}/match`, { invoices: picked.map((i) => i.id), close_balance: small && close }, {
                        preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false),
                    })}>{large ? 'Request approval' : 'Match'}</button>
                </>
            }
        >
            <div className="paying"><strong>{rm(sen)}</strong><p>{row.description}</p></div>
            {row.returned && <p className="callout">{row.returned.by} sent back an earlier request: {row.returned.note}</p>}
            {onAside ? <button className="text aside-link" onClick={onAside}><Icon name="aside" size={20} />Not for an invoice</button> : <p className="hint">If this is not for an invoice, ask a supervisor to set it aside.</p>}
            <label className="field">Search by invoice number or customer<input type="search" value={query} onChange={(e) => setQuery(e.target.value)} /></label>
            {failed && <p className="problem">The invoice list could not be loaded. Check your connection, then change the search to try again.</p>}
            {found && list.length === 0 && <p className="none">No open invoices match.</p>}
            <ul className="choices">
                {list.map((i) => (
                    <li key={i.id}>
                        <label>
                            <input type="checkbox" checked={has(i)} onChange={() => setPicked(has(i) ? picked.filter((p) => p.id !== i.id) : [...picked, i])} />
                            <span><b>{i.customer}</b><small>{i.number}, {i.date}</small></span>
                            <strong>{rm(i.balance_sen)}</strong>
                        </label>
                    </li>
                ))}
            </ul>
        </Modal>
    );
}
