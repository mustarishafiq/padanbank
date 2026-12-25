import { useForm, usePage } from '@inertiajs/react';
import { plural, rm } from '../money';
import { statuses, type Row, type Shared, type Split } from '../types';
import Modal from './Modal';
import { stateOf } from './PairItem';
import Steps from './Steps';

const state = (row: Row) => {
    const key = stateOf(row);
    return row.aside ? `Set aside by ${row.aside.by.split(', ')[0]}` : row.pairing?.decided ? `Confirmed by ${row.pairing.decided.split(', ')[0]}` : statuses.find((s) => s.key === key)!.label;
};

export default function SplitModal({ split, onClose }: { split: Split; onClose: () => void }) {
    const { user, split_rule } = usePage<Shared & { split_rule: boolean }>().props;
    const form = useForm({ note: '', total_sen: split.total_sen });

    return (
        <Modal
            title="Possible split payment"
            onClose={onClose}
            footer={split.can_check ? <button className="primary" disabled={form.processing || !form.data.note.trim()} onClick={() => form.post(`/splits/${split.id}/check`, { preserveScroll: true, onSuccess: onClose })}>Mark as checked</button> : undefined}
        >
            <p className="big">{rm(split.total_sen)}</p>
            <p>{split.payer} sent {plural(split.payments.length, 'payment')} in {plural(split.days, 'day')}. Each one is under {rm(split.limit_sen)}, {split_rule ? 'but together they reach it, so each part needs a second person.' : 'so none of them needs a second person.'}</p>
            <Steps split={split} />
            <p className="callout">{split.why}</p>
            {split.earlier && <p className="callout calm">{split.earlier.by} checked {split.earlier.count} of these on {split.earlier.at}: {split.earlier.note}</p>}

            <h3>Payments</h3>
            <ul className="part-list">
                {split.payments.map((p) => (
                    <li key={p.id} className={stateOf(p)}>
                        <p><b>{p.description}</b><small>{p.date}{p.pairing && `, ${p.pairing.invoices.map((i) => i.number).join(', ')}`}</small></p>
                        <p><b>{rm(p.amount_sen)}</b><small><i className="dot" />{state(p)}</small></p>
                    </li>
                ))}
            </ul>

            {split.can_check ? (
                <>
                    <label className="field note">What did you find?<textarea rows={2} maxLength={200} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} /></label>
                    {form.errors.note && <p className="problem" role="alert">{form.errors.note}</p>}
                    <p className="hint">Your note is kept in the history. {split_rule ? 'After this, anyone except you can confirm the parts without another approval.' : 'Checking does not confirm or undo any payment.'}</p>
                </>
            ) : <p className="hint">{split.mine && user!.can_approve ? 'You decided one of these payments, so another supervisor must check this.' : 'A supervisor who did not decide any of these payments must check this.'}</p>}
        </Modal>
    );
}
