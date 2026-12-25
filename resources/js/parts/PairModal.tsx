import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { rm } from '../money';
import type { Row, Shared } from '../types';
import CloseBalance from './CloseBalance';
import Icon from './Icon';
import InvoicePicker from './InvoicePicker';
import Modal from './Modal';
import { stateOf } from './PairItem';
import Ring from './Ring';
import SendBack from './SendBack';
import SetAside from './SetAside';

export default function PairModal({ row, onClose }: { row: Row; onClose: () => void }) {
    const state = stateOf(row);
    const { write_off_limit: limit, approval_limit, model_rate, user } = usePage<Shared & { write_off_limit: number; approval_limit: number; model_rate: number }>().props;
    const large = row.amount_sen >= approval_limit;
    const allowed = !large || user!.can_approve; // mengasingkan dan membatalkan
    const [view, setView] = useState<'main' | 'pick' | 'aside' | 'back'>('main');
    const [moved, setMoved] = useState(false);
    const [close, setClose] = useState(false);
    const go = (to: typeof view) => { setMoved(true); setView(to); };
    const [busy, setBusy] = useState(false);
    const p = row.pairing;

    const send = (url: string, data = {}) =>
        router.post(url, data, { preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false) });

    const act = (action: string, data = {}) => send(`/padanan/${p!.id}/${action}`, data);

    if (view === 'aside') {
        return <SetAside row={row} onClose={onClose} onBack={() => go('main')} />;
    }
    if (view === 'back') {
        return <SendBack row={row} onClose={onClose} onBack={() => go('main')} />;
    }
    if (row.aside) {
        return (
            <Modal title="Bayaran diasingkan" onClose={onClose} footer={<button disabled={busy} onClick={() => send(`/bayaran/${row.id}/kembalikan`)}><Icon name="undo" size={20} />Kembalikan ke semakan</button>}>
                <div className="paying"><strong>{rm(row.amount_sen)}</strong><p>{row.description}</p><small>{row.date}</small></div>
                <h3>{row.aside.reason}</h3>
                {row.aside.note && <p>{row.aside.note}</p>}
                <p className="by">Diasingkan oleh {row.aside.by}</p>
            </Modal>
        );
    }
    if (view === 'pick' || !p) {
        return <InvoicePicker row={row} limit={limit} still={moved} onClose={onClose} onBack={p ? () => go('main') : undefined} onAside={allowed ? () => go('aside') : undefined} large={large} />;
    }

    const small = (sen: number) => sen > 0 && sen <= limit;
    const owed = p.invoices.reduce((sum, i) => sum + i.balance_sen, 0); // Selepas disahkan: baki yang tinggal.
    const writtenOff = p.invoices.reduce((sum, i) => sum + i.written_off_sen, 0);

    const plus = p.reasons.filter((r) => r.points > 0);

    return (
        <Modal
            title={state === 'tunggu' ? 'Menunggu kelulusan' : state === 'sah' ? 'Padanan disahkan' : state === 'hijau' ? 'Padanan pasti' : p.by_model ? 'Cadangan model' : 'Semak padanan ini'}
            onClose={onClose}
            still={moved}
            footer={state === 'tunggu' ? (
                p.request!.mine ? <button disabled={busy} onClick={() => act('tarik-balik')}><Icon name="undo" size={20} />Tarik balik permohonan</button>
                    : user!.can_approve ? (
                        <>
                            <button className="danger" disabled={busy} onClick={() => go('back')}>Pulangkan</button>
                            <button className="primary" disabled={busy} onClick={() => act('lulus')}>Luluskan {rm(row.amount_sen)}</button>
                        </>
                    ) : undefined
            ) : state === 'sah' ? (!allowed && !small(owed) ? undefined :
                <>
                    {allowed && <button className="danger" disabled={busy} onClick={() => act('batal')}>Batalkan pengesahan</button>}
                    {small(owed) && <button className="primary" disabled={busy} onClick={() => act('tutup-baki')}>Tutup baki {rm(owed)}</button>}
                </>
            ) : (
                <>
                    <button className="danger" disabled={busy} onClick={() => act('tolak')}>Tolak</button>
                    <button disabled={busy} onClick={() => go('pick')}>Pilih lain</button>
                    <button className="primary" disabled={busy} onClick={() => act('sahkan', { tutup_baki: close })}>{large ? 'Mohon kelulusan' : 'Sahkan'}</button>
                </>
            )}
        >
            {row.returned && p.status === 'suggested' && <p className="callout">{row.returned.by} memulangkan permohonan sebelum ini: {row.returned.note}</p>}
            {p.request && (
                <ol className="steps">
                    <li><span className="badge sah"><Icon name="check" size={18} /></span><p><b>{p.request.by} memohon</b><small>{p.request.at}</small></p></li>
                    <li>
                        <span className={`badge ${p.decided ? 'sah' : 'tunggu'}`}><Icon name={p.decided ? 'check' : 'wait'} size={18} /></span>
                        <p><b>{p.decided ? `${p.decided.split(', ')[0]} meluluskan` : p.request.mine ? 'Menunggu penyelia' : user!.can_approve ? 'Menunggu keputusan kau' : 'Menunggu penyelia'}</b><small>{p.decided ? p.decided.split(', ')[1] : 'Invois ditahan sehingga ada keputusan'}</small></p>
                    </li>
                </ol>
            )}
            <div className="match">
                <div>
                    <span>Bayaran, {row.date}</span>
                    <strong>{rm(row.amount_sen)}</strong>
                    <p>{row.description}</p>
                    {row.reference && <small>Rujukan {row.reference}</small>}
                </div>
                <Ring score={p.score ?? 100} state={state} size={68} model={p.by_model} />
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
                <p className="callout">Bayaran {p.difference_sen < 0 ? 'kurang' : 'lebih'} {rm(Math.abs(p.difference_sen))}. {p.difference_sen > 0 ? 'Lebihan direkod, tapi tak diagih.' : p.status === 'pending' && p.close_balance ? 'Bakinya akan ditutup selepas diluluskan.' : writtenOff > 0 ? `${rm(writtenOff)} ditutup sebagai beza kecil.` : close ? 'Bakinya akan ditutup.' : 'Baki invois kekal terbuka.'}</p>
            )}
            {p.status === 'suggested' && small(-p.difference_sen) && <CloseBalance sen={-p.difference_sen} checked={close} onChange={setClose} />}

            <h3>{p.score === null ? 'Siapa yang padankan' : p.by_model ? 'Apa yang model nampak' : 'Kenapa padanan ini dicadangkan'}</h3>
            {p.by_model && p.score !== null && (
                <div className="guess">
                    <ul className="ten" aria-hidden="true">{Array.from({ length: 10 }, (_, i) => <li key={i} className={i < model_rate ? undefined : 'miss'} style={{ animationDelay: `${200 + i * 50}ms` }} />)}</ul>
                    <p>Dalam ujian, kira-kira {model_rate} daripada 10 cadangan begini betul. Peraturan biasa tak cukup yakin, jadi semak dengan teliti.</p>
                </div>
            )}
            {!p.by_model && p.score !== null && (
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
            {p.status === 'suggested' && large && <p className="hint">Bayaran {rm(approval_limit)} ke atas perlu diluluskan oleh orang lain.</p>}
            {p.status === 'suggested' && allowed && <button className="text aside-link" onClick={() => go('aside')}><Icon name="aside" size={20} />Bukan bayaran invois</button>}
            {p.decided && !p.request && <p className="by">Disahkan oleh {p.decided}</p>}
        </Modal>
    );
}
