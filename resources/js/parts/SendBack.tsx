import { useForm } from '@inertiajs/react';
import { rm } from '../money';
import type { Row } from '../types';
import Modal from './Modal';

export default function SendBack({ row, onClose, onBack }: { row: Row; onClose: () => void; onBack: () => void }) {
    const form = useForm({ nota: '' });
    const send = () => form.post(`/padanan/${row.pairing!.id}/pulangkan`, { preserveScroll: true, onSuccess: onClose });

    return (
        <Modal still title="Pulangkan permohonan" onClose={onClose} onBack={onBack} footer={<button className="danger" disabled={form.processing || !form.data.nota.trim()} onClick={send}>Pulangkan kepada {row.pairing!.request!.by}</button>}>
            <div className="paying"><strong>{rm(row.amount_sen)}</strong><p>{row.description}</p></div>
            <label className="field">Kenapa dipulangkan?<textarea rows={3} maxLength={200} value={form.data.nota} onChange={(e) => form.setData('nota', e.target.value)} /></label>
            {form.errors.nota && <p className="problem" role="alert">{form.errors.nota}</p>}
            <p className="hint">Pemohon akan nampak sebab ini. Padanan yang sama tak akan dicadangkan lagi, tapi masih boleh dipilih sendiri.</p>
        </Modal>
    );
}
