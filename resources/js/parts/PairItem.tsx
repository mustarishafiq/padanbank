import { router } from '@inertiajs/react';
import { motion } from 'motion/react';
import { useState } from 'react';
import { rm } from '../money';
import type { Row } from '../types';
import Icon from './Icon';
import Ring from './Ring';

export const stateOf = (row: Row) => (row.aside ? 'asing' : !row.pairing ? 'merah' : row.pairing.status === 'confirmed' ? 'sah' : row.pairing.band!);

export default function PairItem({ row, onOpen }: { row: Row; onOpen: () => void }) {
    const [busy, setBusy] = useState(false);
    const p = row.pairing;
    const state = stateOf(row);

    return (
        <motion.li
            className={`pair ${state}`}
            exit={{ opacity: 0, height: 0, x: 60, transition: { duration: 0.38, ease: [0.5, 0, 0.2, 1] } }}
        >
            <div className="pair-in">
                <button className="cover" onClick={onOpen} aria-label={`Buka butiran ${row.description}, ${rm(row.amount_sen)}`} />
                <div className="from">
                    <p className="title">{row.description}</p>
                    <p className="meta"><span>{row.date}</span><b>{rm(row.amount_sen)}</b></p>
                </div>
                <Ring score={p?.score ?? (state === 'sah' ? 100 : null)} state={busy ? 'sah' : state} />
                <div className="to">
                    {row.aside ? (
                        <>
                            <p className="title">{row.aside.reason}</p>
                            {row.aside.note && <p className="meta">{row.aside.note}</p>}
                        </>
                    ) : p ? (
                        <>
                            <p className="title">{p.invoices[0].customer}</p>
                            <p className="meta">
                                <span>{p.invoices.map((i) => i.number).join(', ')}</span>
                                {p.difference_sen !== 0 && <b className="diff">{p.difference_sen < 0 ? 'Kurang' : 'Lebih'} {rm(Math.abs(p.difference_sen))}</b>}
                            </p>
                        </>
                    ) : <p className="meta">Belum jumpa invois yang serupa</p>}
                </div>
                <div className="do">
                    {p?.status === 'suggested' ? (
                        <button className="primary" disabled={busy} onClick={() => router.post(`/padanan/${p.id}/sahkan`, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>Sahkan</button>
                    ) : <button onClick={onOpen}>{state === 'merah' ? 'Cari invois' : 'Butiran'}</button>}
                    <span className="chev"><Icon name="next" size={18} /></span>
                </div>
            </div>
        </motion.li>
    );
}
