import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { rmShort } from '../money';
import CountUp from '../parts/CountUp';
import Modal from '../parts/Modal';
import { shown, type Shared, type Status } from '../types';

type Company = { id: number; name: string; role: string; flow: Record<Status, { count: number; sen: number }>; to_approve: number; owed_sen: number };

export default function Companies({ companies, can_add }: { companies: Company[]; can_add: boolean }) {
    const { company } = usePage<Shared>().props;
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Syarikat" />
            <div className="heading">
                <h1>Syarikat</h1>
                {can_add && <button className="primary" onClick={() => setAdding(true)}>Tambah</button>}
            </div>
            <p className="lead">Data setiap syarikat terasing sepenuhnya. Peranan kau juga boleh berbeza.</p>
            <ul className="companies">
                {companies.map((c) => <Card key={c.id} company={c} here={c.id === company!.id} />)}
            </ul>
            {adding && <Add onClose={() => setAdding(false)} />}
        </>
    );
}

function Card({ company: c, here }: { company: Company; here: boolean }) {
    const parts = shown((s) => c.flow[s].count > 0).filter((s) => c.flow[s.key].count > 0);
    const total = Object.values(c.flow).reduce((sum, f) => sum + f.sen, 0);
    const left = c.flow.hijau.count + c.flow.kuning.count + c.flow.merah.count;
    const todo = [left > 0 && `${left} bayaran belum diputuskan`, c.to_approve > 0 && `${c.to_approve} menunggu kelulusan kau`].filter(Boolean).join(', ');

    return (
        <li className={here ? 'here-now hero' : undefined}>
            <header><span className="tile" aria-hidden="true">{c.name[0]}</span><p><b>{c.name}</b><small>{c.role}</small></p></header>
            {parts.length > 0 ? (
                <>
                    <dl>
                        <div><dt>Duit masuk</dt><dd><CountUp value={total} format={rmShort} /></dd></div>
                        <div><dt>Belum dikutip</dt><dd><CountUp value={c.owed_sen} format={rmShort} /></dd></div>
                    </dl>
                    <div className="mix" aria-hidden="true">{parts.map((s) => <i key={s.key} className={s.key} style={{ flexGrow: c.flow[s.key].sen }} />)}</div>
                    <ul className="legend">{parts.map((s) => <li key={s.key} className={s.key}><i className="dot" />{s.label} {c.flow[s.key].count}</li>)}</ul>
                    <p className="todo">{todo || 'Semua bayaran dah diputuskan.'}</p>
                </>
            ) : <p className="todo">Belum ada penyata bank.</p>}
            {here
                ? <Link href="/" className="button gold">Ke Ringkasan</Link>
                : <button className="primary" onClick={() => router.post(`/syarikat/${c.id}/pilih`)}>Buka {c.name}</button>}
        </li>
    );
}

function Add({ onClose }: { onClose: () => void }) {
    const form = useForm({ name: '' });

    return (
        <Modal title="Tambah syarikat" onClose={onClose} footer={<button className="primary" form="new-company" disabled={form.processing}>Tambah syarikat</button>}>
            <form id="new-company" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/syarikat/baru', { onSuccess: onClose }); }}>
                <label className="field">Nama syarikat<input required maxLength={80} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{form.errors.name && <span className="problem" role="alert">{form.errors.name}</span>}</label>
                <p className="hint">Kau jadi admin syarikat ini. Orang lain tak nampak apa-apa sehingga kau menambah mereka.</p>
            </form>
        </Modal>
    );
}
