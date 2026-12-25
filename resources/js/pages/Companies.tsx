import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { plural, rmShort } from '../money';
import CountUp from '../parts/CountUp';
import Modal from '../parts/Modal';
import { shown, type Shared, type Status } from '../types';

type Company = { id: number; name: string; role: string; flow: Record<Status, { count: number; sen: number }>; to_approve: number; to_check: number; owed_sen: number };

export default function Companies({ companies, can_add }: { companies: Company[]; can_add: boolean }) {
    const { company } = usePage<Shared>().props;
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Companies" />
            <div className="heading">
                <h1>Companies</h1>
                {can_add && <button className="primary" onClick={() => setAdding(true)}>Add</button>}
            </div>
            <p className="lead">Each company's data is fully separate. Your role can differ too.</p>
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
    const left = c.flow.certain.count + c.flow.review.count + c.flow.unmatched.count;
    const todo = [left > 0 && `${plural(left, 'payment')} to decide`, c.to_approve > 0 && `${c.to_approve} waiting for your approval`, c.to_check > 0 && `${plural(c.to_check, 'split payment')} to check`].filter(Boolean).join(', ');

    return (
        <li className={here ? 'here-now hero' : undefined}>
            <header><span className="tile" aria-hidden="true">{c.name[0]}</span><p><b>{c.name}</b><small>{c.role}</small></p></header>
            {parts.length > 0 ? (
                <>
                    <dl>
                        <div><dt>Money in</dt><dd><CountUp value={total} format={rmShort} /></dd></div>
                        <div><dt>Not collected</dt><dd><CountUp value={c.owed_sen} format={rmShort} /></dd></div>
                    </dl>
                    <div className="mix" aria-hidden="true">{parts.map((s) => <i key={s.key} className={s.key} style={{ flexGrow: c.flow[s.key].sen }} />)}</div>
                    <ul className="legend">{parts.map((s) => <li key={s.key} className={s.key}><i className="dot" />{s.label} {c.flow[s.key].count}</li>)}</ul>
                    <p className="todo">{todo || 'Every payment has been decided.'}</p>
                </>
            ) : <p className="todo">No bank statement yet.</p>}
            {here
                ? <Link href="/" className="button gold">Go to Dashboard</Link>
                : <button className="primary" onClick={() => router.post(`/companies/${c.id}/choose`)}>Open {c.name}</button>}
        </li>
    );
}

function Add({ onClose }: { onClose: () => void }) {
    const form = useForm({ name: '' });

    return (
        <Modal title="Add company" onClose={onClose} footer={<button className="primary" form="new-company" disabled={form.processing}>Add company</button>}>
            <form id="new-company" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/companies/new', { onSuccess: onClose }); }}>
                <label className="field">Company name<input required maxLength={80} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{form.errors.name && <span className="problem" role="alert">{form.errors.name}</span>}</label>
                <p className="hint">You become the admin of this company. Nobody else sees anything until you add them.</p>
            </form>
        </Modal>
    );
}
