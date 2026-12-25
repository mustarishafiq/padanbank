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
                const response = await fetch(`/invois-terbuka?${new URLSearchParams({ q: query, sen: String(sen) })}`, { signal: abort.signal, headers: { Accept: 'application/json' } });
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
    // Yang dah dipilih kekal nampak walaupun carian berubah.
    const list = [...picked.filter((p) => !found?.some((f) => f.id === p.id)), ...(found ?? [])];

    return (
        <Modal
            still={still}
            title="Pilih invois"
            onClose={onClose}
            onBack={onBack}
            footer={
                <>
                    {small && <CloseBalance sen={-left} checked={close} onChange={setClose} />}
                    <div className={`balance ${picked.length > 0 && left === 0 ? 'exact' : ''}`} role="status">
                        <span>{picked.length === 0 ? 'Belum ada invois dipilih' : left === 0 ? 'Jumlah tepat' : left > 0 ? `Lebih ${rm(left)}` : small && close ? `Kurang ${rm(-left)}, baki akan ditutup` : `Kurang ${rm(-left)}, baki kekal terbuka`}</span>
                        <div className="meter"><i style={{ width: `${Math.min(100, (total / sen) * 100)}%` }} /></div>
                    </div>
                    <button className="primary" disabled={busy || picked.length === 0} onClick={() => router.post(`/bayaran/${row.id}/padan`, { invoices: picked.map((i) => i.id), tutup_baki: small && close }, {
                        preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false),
                    })}>{large ? 'Mohon kelulusan' : 'Padankan'}</button>
                </>
            }
        >
            <div className="paying"><strong>{rm(sen)}</strong><p>{row.description}</p></div>
            {row.returned && <p className="callout">{row.returned.by} memulangkan permohonan sebelum ini: {row.returned.note}</p>}
            {onAside ? <button className="text aside-link" onClick={onAside}><Icon name="aside" size={20} />Bukan bayaran invois</button> : <p className="hint">Kalau ini bukan bayaran invois, minta penyelia mengasingkannya.</p>}
            <label className="field">Cari nombor invois atau pelanggan<input type="search" value={query} onChange={(e) => setQuery(e.target.value)} /></label>
            {failed && <p className="problem">Senarai invois gagal dimuatkan. Semak sambungan, kemudian ubah carian untuk cuba lagi.</p>}
            {found && list.length === 0 && <p className="none">Tiada invois terbuka yang sepadan.</p>}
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
