import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { plural, rm } from '../money';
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
    const { write_off_limit: limit, approval_limit, split_rule, model_rate, user } = usePage<Shared & { write_off_limit: number; approval_limit: number; split_rule: boolean; model_rate: number }>().props;
    const second = row.needs_second;
    const allowed = !second || user!.can_approve; // setting aside and undoing
    const [view, setView] = useState<'main' | 'pick' | 'aside' | 'back'>('main');
    const [moved, setMoved] = useState(false);
    const [close, setClose] = useState(false);
    const go = (to: typeof view) => { setMoved(true); setView(to); };
    const [busy, setBusy] = useState(false);
    const p = row.pairing;

    const send = (url: string, data = {}) =>
        router.post(url, data, { preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false) });

    const act = (action: string, data = {}) => send(`/matches/${p!.id}/${action}`, data);

    if (view === 'aside') {
        return <SetAside row={row} onClose={onClose} onBack={() => go('main')} />;
    }
    if (view === 'back') {
        return <SendBack row={row} onClose={onClose} onBack={() => go('main')} />;
    }
    if (row.aside) {
        return (
            <Modal title="Payment set aside" onClose={onClose} footer={<button disabled={busy} onClick={() => send(`/payments/${row.id}/restore`)}><Icon name="undo" size={20} />Return to review</button>}>
                <div className="paying"><strong>{rm(row.amount_sen)}</strong><p>{row.description}</p><small>{row.date}</small></div>
                <h3>{row.aside.reason}</h3>
                {row.aside.note && <p>{row.aside.note}</p>}
                <p className="by">Set aside by {row.aside.by}</p>
            </Modal>
        );
    }
    if (view === 'pick' || !p) {
        return <InvoicePicker row={row} limit={limit} still={moved} onClose={onClose} onBack={p ? () => go('main') : undefined} onAside={allowed ? () => go('aside') : undefined} />;
    }

    const small = (sen: number) => sen > 0 && sen <= limit;
    const owed = p.invoices.reduce((sum, i) => sum + i.balance_sen, 0); // After confirming: what is left to pay.
    const writtenOff = p.invoices.reduce((sum, i) => sum + i.written_off_sen, 0);

    const plus = p.reasons.filter((r) => r.points > 0);

    return (
        <Modal
            title={state === 'pending' ? 'Waiting for approval' : state === 'confirmed' ? 'Match confirmed' : state === 'certain' ? 'Certain match' : p.by_model ? 'Model suggestion' : 'Review this match'}
            onClose={onClose}
            still={moved}
            footer={state === 'pending' ? (
                p.request!.mine ? <button disabled={busy} onClick={() => act('withdraw')}><Icon name="undo" size={20} />Withdraw request</button>
                    : user!.can_approve ? (
                        <>
                            <button className="danger" disabled={busy} onClick={() => go('back')}>Send back</button>
                            <button className="primary" disabled={busy} onClick={() => act('approve')}>Approve {rm(row.amount_sen)}</button>
                        </>
                    ) : undefined
            ) : state === 'confirmed' ? (!allowed && !small(owed) ? undefined :
                <>
                    {allowed && <button className="danger" disabled={busy} onClick={() => act('undo')}>Undo confirmation</button>}
                    {small(owed) && <button className="primary" disabled={busy} onClick={() => act('close-balance')}>Close balance of {rm(owed)}</button>}
                </>
            ) : (
                <>
                    <button className="danger" disabled={busy} onClick={() => act('reject')}>Reject</button>
                    <button disabled={busy} onClick={() => go('pick')}>Choose another</button>
                    <button className="primary" disabled={busy} onClick={() => act('confirm', { close_balance: close })}>{second ? 'Request approval' : 'Confirm'}</button>
                </>
            )}
        >
            {row.returned && p.status === 'suggested' && <p className="callout">{row.returned.by} sent back an earlier request: {row.returned.note}</p>}
            {row.split && <p className="callout">Possible split payment. This payer sent {rm(row.split.sen)} in {plural(row.split.days, 'day')}, each part under {rm(approval_limit)}. {split_rule ? 'Each part needs a second person until a supervisor checks them all under Approvals.' : 'See Approvals.'}</p>}
            {p.request && (
                <ol className="steps">
                    <li><span className="badge confirmed"><Icon name="check" size={18} /></span><p><b>{p.request.by} requested</b><small>{p.request.at}</small></p></li>
                    <li>
                        <span className={`badge ${p.decided ? 'confirmed' : 'pending'}`}><Icon name={p.decided ? 'check' : 'wait'} size={18} /></span>
                        <p><b>{p.decided ? `${p.decided.split(', ')[0]} approved` : p.request.mine ? 'Waiting for a supervisor' : user!.can_approve ? 'Waiting for your decision' : 'Waiting for a supervisor'}</b><small>{p.decided ? p.decided.split(', ')[1] : 'The invoices are held until there is a decision'}</small></p>
                    </li>
                </ol>
            )}
            <div className="match">
                <div>
                    <span>Payment, {row.date}</span>
                    <strong>{rm(row.amount_sen)}</strong>
                    <p>{row.description}</p>
                    {row.reference && <small>Reference {row.reference}</small>}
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
                <p className="callout">The payment is {rm(Math.abs(p.difference_sen))} {p.difference_sen < 0 ? 'short' : 'over'}. {p.difference_sen > 0 ? 'The extra is recorded but not allocated.' : p.status === 'pending' && p.close_balance ? 'The balance will be closed after approval.' : writtenOff > 0 ? `${rm(writtenOff)} closed as a small difference.` : close ? 'The balance will be closed.' : 'The invoice balance stays open.'}</p>
            )}
            {p.status === 'suggested' && small(-p.difference_sen) && <CloseBalance sen={-p.difference_sen} checked={close} onChange={setClose} />}

            <h3>{p.score === null ? 'Who made this match' : p.by_model ? 'What the model saw' : 'Why this match was suggested'}</h3>
            {p.by_model && p.score !== null && (
                <div className="guess">
                    <ul className="ten" aria-hidden="true">{Array.from({ length: 10 }, (_, i) => <li key={i} className={i < model_rate ? undefined : 'miss'} style={{ animationDelay: `${200 + i * 50}ms` }} />)}</ul>
                    <p>In testing, about {model_rate} in 10 suggestions like this were right. The rules were not sure enough, so check it carefully.</p>
                </div>
            )}
            {!p.by_model && p.score !== null && (
                <div className="build" aria-hidden="true">
                    <div className="build-track">
                        {plus.map((r, i) => <i key={r.label} style={{ flexBasis: `${r.points}%`, animationDelay: `${250 + i * 160}ms` }} className={`b${i % 4}`} />)}
                    </div>
                    <span className="limit">80 to be certain</span>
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
            {p.status === 'suggested' && second && !row.split && <p className="hint">{row.amount_sen >= approval_limit ? `Payments of ${rm(approval_limit)} or more must be approved by someone else.` : 'You checked the split payment this belongs to, so someone else must approve it.'}</p>}
            {p.status === 'suggested' && allowed && <button className="text aside-link" onClick={() => go('aside')}><Icon name="aside" size={20} />Not for an invoice</button>}
            {p.decided && !p.request && <p className="by">Confirmed by {p.decided}</p>}
        </Modal>
    );
}
