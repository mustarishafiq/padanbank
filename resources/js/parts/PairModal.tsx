import { router } from '@inertiajs/react';
import { useState } from 'react';
import { rm } from '../money';
import type { Row } from '../types';
import InvoicePicker from './InvoicePicker';
import Modal from './Modal';
import { stateOf } from './PairItem';
import Ring from './Ring';

export default function PairModal({ row, onClose }: { row: Row; onClose: () => void }) {
    const state = stateOf(row);
    const [picking, setPicking] = useState(state === 'merah');
    const [busy, setBusy] = useState(false);
    const p = row.pairing;

    const act = (action: string) =>
        router.post(`/padanan/${p!.id}/${action}`, {}, { preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false) });

    if (picking || !p) {
        return <InvoicePicker row={row} onClose={onClose} onBack={p ? () => setPicking(false) : undefined} />;
    }

    const plus = p.reasons.filter((r) => r.points > 0);

    return (
        <Modal
            title={state === 'sah' ? 'Padanan disahkan' : state === 'hijau' ? 'Padanan pasti' : 'Semak padanan ini'}
            onClose={onClose}
            footer={state === 'sah' ? (
                <button className="danger" disabled={busy} onClick={() => act('batal')}>Batalkan pengesahan</button>
            ) : (
                <>
                    <button className="danger" disabled={busy} onClick={() => act('tolak')}>Tolak</button>
                    <button disabled={busy} onClick={() => setPicking(true)}>Pilih lain</button>
                    <button className="primary" disabled={busy} onClick={() => act('sahkan')}>Sahkan</button>
                </>
            )}
        >
            <div className="match">
                <div>
                    <span>Bayaran, {row.date}</span>
                    <strong>{rm(row.amount_sen)}</strong>
                    <p>{row.description}</p>
                    {row.reference && <small>Rujukan {row.reference}</small>}
                </div>
                <Ring score={p.score ?? 100} state={state} size={68} />
                <div>
                    {p.invoices.map((i) => (
                        <div key={i.id} className="bill">
                            <span>{i.number}, {i.date}</span>
                            <strong>{rm(p.status === 'confirmed' ? i.allocated_sen : i.balance_sen)}</strong>
                            <p>{i.customer}</p>
                        </div>
                    ))}
                </div>
            </div>

            {p.difference_sen !== 0 && (
                <p className="callout">Bayaran {p.difference_sen < 0 ? 'kurang' : 'lebih'} {rm(Math.abs(p.difference_sen))}. {p.difference_sen < 0 ? 'Baki invois kekal terbuka.' : 'Lebihan direkod, tapi tak diagih.'}</p>
            )}

            <h3>{p.score === null ? 'Siapa yang padankan' : 'Kenapa padanan ini dicadangkan'}</h3>
            {p.score !== null && (
                <div className="build" aria-hidden="true">
                    <div className="build-track">
                        {plus.map((r, i) => <i key={r.label} style={{ flexBasis: `${r.points}%`, animationDelay: `${250 + i * 160}ms` }} className={`b${i % 4}`} />)}
                    </div>
                    <span className="limit">80 untuk pasti</span>
                </div>
            )}
            <ul className="reasons">
                {p.reasons.map((r) => (
                    <li key={r.label}>
                        <i className={r.points > 0 ? `b${plus.indexOf(r) % 4}` : 'flat'} />
                        <span>{r.label}</span>
                        {r.points !== 0 && <b>{r.points > 0 ? '+' : ''}{r.points}</b>}
                    </li>
                ))}
            </ul>
            {p.decided && <p className="by">Disahkan oleh {p.decided}</p>}
        </Modal>
    );
}
