import { useForm } from '@inertiajs/react';
import { rm } from '../money';
import type { Row } from '../types';
import Modal from './Modal';

export default function SendBack({ row, onClose, onBack }: { row: Row; onClose: () => void; onBack: () => void }) {
    const form = useForm({ note: '' });
    const send = () => form.post(`/matches/${row.pairing!.id}/send-back`, { preserveScroll: true, onSuccess: onClose });

    return (
        <Modal still title="Send request back" onClose={onClose} onBack={onBack} footer={<button className="danger" disabled={form.processing || !form.data.note.trim()} onClick={send}>Send back to {row.pairing!.request!.by}</button>}>
            <div className="paying"><strong>{rm(row.amount_sen)}</strong><p>{row.description}</p></div>
            <label className="field">Why are you sending it back?<textarea rows={3} maxLength={200} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} /></label>
            {form.errors.note && <p className="problem" role="alert">{form.errors.note}</p>}
            <p className="hint">The requester will see this reason. The same match will not be suggested again, but can still be chosen by hand.</p>
        </Modal>
    );
}
