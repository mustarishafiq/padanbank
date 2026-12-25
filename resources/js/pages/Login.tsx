import { Head, useForm } from '@inertiajs/react';
import Rosette from '../parts/Rosette';

export default function Login({ demo }: { demo: boolean }) {
    const form = useForm({ email: demo ? 'aina@contoh.test' : '', password: demo ? 'padanbank' : '' });

    return (
        <main className="login">
            <Head title="Log masuk" />
            <div className="hero">
                <Rosette />
                <div className="hero-text">
                    <h1>Siapa dah bayar invois mana?</h1>
                    <p>Padankan penyata bank dengan invois, dan lihat sebab di sebalik setiap padanan.</p>
                </div>
            </div>
            <form onSubmit={(e) => { e.preventDefault(); form.post('/masuk'); }}>
                <p className="brand"><img src="/favicon.svg" alt="" width="34" height="34" /><span>PadanBank</span></p>
                <label className="field">Email<input type="email" autoComplete="username" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} /></label>
                <label className="field">Kata laluan<input type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} /></label>
                {form.errors.email && <p className="problem" role="alert">{form.errors.email}</p>}
                <button className="primary" disabled={form.processing}>Log masuk</button>
                {demo && <p className="hint">Mod demo: akaun Aina dah diisi. Guna badrul@contoh.test dalam browser lain untuk cuba dua orang serentak.</p>}
            </form>
        </main>
    );
}
