import { Head, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { rm } from '../money';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import type { Shared } from '../types';

type RoleKey = 'staff' | 'supervisor' | 'admin';
type Role = { key: RoleKey; label: string };
type Person = { id: number; name: string; email: string; active: boolean; role: RoleKey; waiting: boolean };
type Props = { users: Person[]; roles: Role[]; approvers: number; limit_sen: number };

const can: Record<RoleKey, string> = {
    staff: 'Upload, review, and request approval',
    supervisor: 'Everything staff can do, and approve other people\'s large payments',
    admin: 'Everything a supervisor can do, and manage people and the limit',
};

export default function Team({ users, roles, approvers, limit_sen }: Props) {
    const { user } = usePage<Shared>().props;
    const [open, setOpen] = useState<Person | 'new' | 'limit' | null>(null);
    const label = (key: RoleKey) => roles.find((r) => r.key === key)!.label;
    const close = () => setOpen(null);

    return (
        <>
            <Head title="People" />
            <div className="heading">
                <h1>People</h1>
                <button className="primary" onClick={() => setOpen('new')}>Add</button>
            </div>

            <section className="rule">
                <div>
                    <h2>Approval limit</h2>
                    <p className="big">{rm(limit_sen)}</p>
                    <p>Payments of this size or more need two people.</p>
                </div>
                <ol className="two" aria-label="Approval steps">
                    <li><span className="badge"><Icon name="review" /></span>One person requests</li>
                    <li><span className="badge"><Icon name="approve" /></span>Another approves</li>
                </ol>
                <button onClick={() => setOpen('limit')}>Change limit</button>
            </section>
            {approvers < 2 && <p className="callout">Only {approvers === 1 ? '1 person' : `${approvers} people`} can approve. Nobody could approve their own requests, so add another supervisor or admin.</p>}

            <ul className="people">
                {users.map((u) => (
                    <li key={u.id} className={u.active ? undefined : 'off'}>
                        <span className="face" aria-hidden="true">{u.name[0]}</span>
                        <p><b>{u.name}</b><small>{u.email}</small></p>
                        <p className="role"><b>{label(u.role)}</b><small>{!u.active ? 'Inactive' : u.waiting ? 'Has not changed the temporary password' : can[u.role]}</small></p>
                        {u.id === user!.id ? <span className="you">You</span> : <button aria-label={`Edit ${u.name}`} onClick={() => setOpen(u)}>Edit</button>}
                    </li>
                ))}
            </ul>

            {open === 'new' && <NewPerson roles={roles} onClose={close} />}
            {open === 'limit' && <Limit sen={limit_sen} onClose={close} />}
            {open && typeof open === 'object' && <EditPerson person={open} roles={roles} onClose={close} />}
        </>
    );
}

function RolePicker({ roles, value, onChange }: { roles: Role[]; value: RoleKey; onChange: (role: RoleKey) => void }) {
    return (
        <fieldset className="choices">
            <legend>Role</legend>
            {roles.map((r) => (
                <label key={r.key}>
                    <input type="radio" name="role" checked={value === r.key} onChange={() => onChange(r.key)} />
                    <span><b>{r.label}</b><small>{can[r.key]}</small></span>
                </label>
            ))}
        </fieldset>
    );
}

function NewPerson({ roles, onClose }: { roles: Role[]; onClose: () => void }) {
    const form = useForm<{ name: string; email: string; role: RoleKey; password: string }>({ name: '', email: '', role: 'staff', password: '' });
    const error = (key: keyof typeof form.data) => form.errors[key] && <span className="problem" role="alert">{form.errors[key]}</span>;

    return (
        <Modal title="Add person" onClose={onClose} footer={<button className="primary" form="new-person" disabled={form.processing}>Add person</button>}>
            <form id="new-person" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/people', { onSuccess: onClose }); }}>
                <label className="field">Name<input required maxLength={60} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{error('name')}</label>
                <label className="field">Email<input type="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />{error('email')}</label>
                <RolePicker roles={roles} value={form.data.role} onChange={(role) => form.setData('role', role)} />
                <label className="field">Temporary password<input required minLength={10} autoComplete="off" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />{error('password')}</label>
                <p className="hint">They must change it when they first sign in. If this email already has an account in another company, its name and password stay as they are.</p>
            </form>
        </Modal>
    );
}

function EditPerson({ person, roles, onClose }: { person: Person; roles: Role[]; onClose: () => void }) {
    const [reset, setReset] = useState(false);
    const [moved, setMoved] = useState(false);
    const form = useForm({ role: person.role, active: person.active });
    const pass = useForm({ password: '' });
    const go = (to: boolean) => { setMoved(true); setReset(to); };

    if (reset) {
        return (
            <Modal key="reset" still title="Reset password" onClose={onClose} onBack={() => go(false)} footer={<button className="primary" form="reset" disabled={pass.processing}>Reset</button>}>
                <form id="reset" className="stack" onSubmit={(e) => { e.preventDefault(); pass.post(`/people/${person.id}/password`, { onSuccess: onClose }); }}>
                    <label className="field">Temporary password for {person.name}<input required minLength={10} autoComplete="off" value={pass.data.password} onChange={(e) => pass.setData('password', e.target.value)} />{pass.errors.password && <span className="problem" role="alert">{pass.errors.password}</span>}</label>
                    <p className="hint">{person.name} will be signed out, and must change it when they next sign in.</p>
                </form>
            </Modal>
        );
    }

    return (
        <Modal key="edit" still={moved} title={person.name} onClose={onClose} footer={<button className="primary" disabled={form.processing || !form.isDirty} onClick={() => form.post(`/people/${person.id}`, { onSuccess: onClose })}>Save</button>}>
            <p className="hint">{person.email}</p>
            <RolePicker roles={roles} value={form.data.role} onChange={(role) => form.setData('role', role)} />
            <label className="close-balance">
                <input type="checkbox" checked={form.data.active} onChange={(e) => form.setData('active', e.target.checked)} />
                <span><b>Active access</b><small>If turned off, they can no longer open this company. Their history stays.</small></span>
            </label>
            <button className="text aside-link" onClick={() => go(true)}><Icon name="key" size={20} />Reset password</button>
        </Modal>
    );
}

function Limit({ sen, onClose }: { sen: number; onClose: () => void }) {
    const form = useForm({ limit: rm(sen).replace('RM', '') });

    return (
        <Modal title="Change approval limit" onClose={onClose} footer={<button className="primary" form="limit" disabled={form.processing}>Save limit</button>}>
            <form id="limit" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/people/limit', { onSuccess: onClose }); }}>
                <label className="field">Amount in ringgit<input inputMode="decimal" required value={form.data.limit} onChange={(e) => form.setData('limit', e.target.value)} />{form.errors.limit && <span className="problem" role="alert">{form.errors.limit}</span>}</label>
                <p className="hint">Requests already waiting do not change. This change is recorded in History.</p>
            </form>
        </Modal>
    );
}
