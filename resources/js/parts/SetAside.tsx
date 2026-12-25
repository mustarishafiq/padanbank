import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { rm } from '../money';
import type { Row } from '../types';
import Modal from './Modal';

export default function SetAside({ row, onClose, onBack }: { row: Row; onClose: () => void; onBack: () => void }) {
    const { reasons, errors } = usePage<{ reasons: string[] }>().props;
    const [reason, setReason] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    return (
        <Modal
            still
            title="Not for an invoice"
            onClose={onClose}
            onBack={onBack}
            footer={
                <button className="primary" disabled={busy || !reason} onClick={() => router.post(`/payments/${row.id}/set-aside`, { reason: reason, note: note }, {
                    preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false),
                })}>Set payment aside</button>
            }
        >
            <div className="paying"><strong>{rm(row.amount_sen)}</strong><p>{row.description}</p></div>
            <fieldset className="choices">
                <legend>What is this money for?</legend>
                {reasons.map((r) => (
                    <label key={r}>
                        <input type="radio" name="reason" value={r} checked={reason === r} onChange={() => setReason(r)} />
                        <b>{r}</b>
                    </label>
                ))}
            </fieldset>
            <label className="field note">Note (optional)<input maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} /></label>
            {Object.values(errors).map((e) => <p key={e} className="problem">{e}</p>)}
        </Modal>
    );
}
