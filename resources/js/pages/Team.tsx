import { Head, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { rm } from '../money';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import type { Shared } from '../types';

type RoleKey = 'staff' | 'penyelia' | 'admin';
type Role = { key: RoleKey; label: string };
type Person = { id: number; name: string; email: string; active: boolean; role: RoleKey; waiting: boolean };
type Props = { users: Person[]; roles: Role[]; approvers: number; limit_sen: number };

const can: Record<RoleKey, string> = {
    staff: 'Muat naik, semak, dan mohon kelulusan',
    penyelia: 'Semua kerja staff, dan luluskan bayaran besar orang lain',
    admin: 'Semua kerja penyelia, dan urus pengguna serta had',
};

export default function Team({ users, roles, approvers, limit_sen }: Props) {
    const { user } = usePage<Shared>().props;
    const [open, setOpen] = useState<Person | 'new' | 'limit' | null>(null);
    const label = (key: RoleKey) => roles.find((r) => r.key === key)!.label;
    const close = () => setOpen(null);

    return (
        <>
            <Head title="Pengguna" />
            <div className="heading">
                <h1>Pengguna</h1>
                <button className="primary" onClick={() => setOpen('new')}>Tambah</button>
            </div>

            <section className="rule">
                <div>
                    <h2>Had kelulusan</h2>
                    <p className="big">{rm(limit_sen)}</p>
                    <p>Bayaran sebesar ini atau lebih perlu dua orang.</p>
                </div>
                <ol className="two" aria-label="Langkah kelulusan">
                    <li><span className="badge"><Icon name="review" /></span>Seorang memohon</li>
                    <li><span className="badge"><Icon name="approve" /></span>Orang lain meluluskan</li>
                </ol>
                <button onClick={() => setOpen('limit')}>Tukar had</button>
            </section>
            {approvers < 2 && <p className="callout">Hanya {approvers} orang boleh meluluskan. Permohonannya sendiri tak boleh diluluskan sesiapa, jadi tambah seorang lagi penyelia atau admin.</p>}

            <ul className="people">
                {users.map((u) => (
                    <li key={u.id} className={u.active ? undefined : 'off'}>
                        <span className="face" aria-hidden="true">{u.name[0]}</span>
                        <p><b>{u.name}</b><small>{u.email}</small></p>
                        <p className="role"><b>{label(u.role)}</b><small>{!u.active ? 'Tak aktif' : u.waiting ? 'Belum tukar kata laluan sementara' : can[u.role]}</small></p>
                        {u.id === user!.id ? <span className="you">Kau</span> : <button aria-label={`Ubah ${u.name}`} onClick={() => setOpen(u)}>Ubah</button>}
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
            <legend>Peranan</legend>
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
        <Modal title="Tambah pengguna" onClose={onClose} footer={<button className="primary" form="new-person" disabled={form.processing}>Tambah pengguna</button>}>
            <form id="new-person" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/pengguna', { onSuccess: onClose }); }}>
                <label className="field">Nama<input required maxLength={60} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{error('name')}</label>
                <label className="field">Email<input type="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />{error('email')}</label>
                <RolePicker roles={roles} value={form.data.role} onChange={(role) => form.setData('role', role)} />
                <label className="field">Kata laluan sementara<input required minLength={10} autoComplete="off" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />{error('password')}</label>
                <p className="hint">Mereka perlu menukarnya semasa log masuk pertama. Kalau email ini dah ada akaun di syarikat lain, nama dan kata laluan sedia ada dikekalkan.</p>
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
            <Modal key="reset" still title="Set semula kata laluan" onClose={onClose} onBack={() => go(false)} footer={<button className="primary" form="reset" disabled={pass.processing}>Set semula</button>}>
                <form id="reset" className="stack" onSubmit={(e) => { e.preventDefault(); pass.post(`/pengguna/${person.id}/kata-laluan`, { onSuccess: onClose }); }}>
                    <label className="field">Kata laluan sementara untuk {person.name}<input required minLength={10} autoComplete="off" value={pass.data.password} onChange={(e) => pass.setData('password', e.target.value)} />{pass.errors.password && <span className="problem" role="alert">{pass.errors.password}</span>}</label>
                    <p className="hint">{person.name} akan dilog keluar, dan perlu menukarnya semasa log masuk seterusnya.</p>
                </form>
            </Modal>
        );
    }

    return (
        <Modal key="edit" still={moved} title={person.name} onClose={onClose} footer={<button className="primary" disabled={form.processing || !form.isDirty} onClick={() => form.post(`/pengguna/${person.id}`, { onSuccess: onClose })}>Simpan</button>}>
            <p className="hint">{person.email}</p>
            <RolePicker roles={roles} value={form.data.role} onChange={(role) => form.setData('role', role)} />
            <label className="close-balance">
                <input type="checkbox" checked={form.data.active} onChange={(e) => form.setData('active', e.target.checked)} />
                <span><b>Akses aktif</b><small>Kalau dimatikan, mereka terus tak boleh buka syarikat ini. Sejarah mereka kekal.</small></span>
            </label>
            <button className="text aside-link" onClick={() => go(true)}><Icon name="key" size={20} />Set semula kata laluan</button>
        </Modal>
    );
}

function Limit({ sen, onClose }: { sen: number; onClose: () => void }) {
    const form = useForm({ limit: rm(sen).replace('RM', '') });

    return (
        <Modal title="Tukar had kelulusan" onClose={onClose} footer={<button className="primary" form="limit" disabled={form.processing}>Simpan had</button>}>
            <form id="limit" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/pengguna/had', { onSuccess: onClose }); }}>
                <label className="field">Jumlah dalam ringgit<input inputMode="decimal" required value={form.data.limit} onChange={(e) => form.setData('limit', e.target.value)} />{form.errors.limit && <span className="problem" role="alert">{form.errors.limit}</span>}</label>
                <p className="hint">Permohonan yang sedang menunggu tak berubah. Perubahan ini direkod dalam Sejarah.</p>
            </form>
        </Modal>
    );
}
