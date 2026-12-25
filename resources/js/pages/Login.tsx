import { Head, useForm } from '@inertiajs/react';
import Rosette from '../parts/Rosette';

export default function Login({ demo }: { demo: { name: string; email: string; role: string }[] }) {
    const form = useForm({ email: demo[0]?.email ?? '', password: demo.length ? 'padanbank' : '' });

    return (
        <main className="login">
            <Head title="Sign in" />
            <div className="hero">
                <Rosette />
                <div className="hero-text">
                    <h1>Who paid which invoice?</h1>
                    <p>Match bank statements to invoices, and see the reason behind every match.</p>
                </div>
            </div>
            <form onSubmit={(e) => { e.preventDefault(); form.post('/login'); }}>
                <p className="brand"><img src="/favicon.svg" alt="" width="34" height="34" /><span>PadanBank</span></p>
                {demo.length > 0 && (
                    <fieldset className="demo">
                        <legend>Demo accounts</legend>
                        {demo.map((d) => (
                            <label key={d.email}>
                                <input type="radio" name="demo" checked={form.data.email === d.email} onChange={() => form.setData({ email: d.email, password: 'padanbank' })} />
                                <b>{d.name}</b><small>{d.role}</small>
                            </label>
                        ))}
                    </fieldset>
                )}
                <label className="field">Email<input type="email" autoComplete="username" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} /></label>
                <label className="field">Password<input type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} /></label>
                {form.errors.email && <p className="problem" role="alert">{form.errors.email}</p>}
                <button className="primary" disabled={form.processing}>Sign in</button>
            </form>
        </main>
    );
}
