import { Head, useForm } from '@inertiajs/react';

export default function Password({ forced }: { forced: boolean }) {
    const form = useForm({ current: '', password: '', password_confirmation: '' });
    const field = (key: keyof typeof form.data, label: string, complete: string) => (
        <label className="field">{label}
            <input type="password" required autoComplete={complete} value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} />
            {form.errors[key] && <span className="problem" role="alert">{form.errors[key]}</span>}
        </label>
    );

    return (
        <>
            <Head title="Password" />
            <div className="heading"><h1>{forced ? 'Choose your own password' : 'Change password'}</h1></div>
            {forced && <p className="lead">An admin gave you your current password. Change it first, so only you know it.</p>}
            <form className="sheet" onSubmit={(e) => { e.preventDefault(); form.post('/password', { onError: () => form.reset('password', 'password_confirmation') }); }}>
                {field('current', 'Current password', 'current-password')}
                {field('password', 'New password (at least 10 characters)', 'new-password')}
                {field('password_confirmation', 'Type it again', 'new-password')}
                <button className="primary" disabled={form.processing}>Change password</button>
            </form>
        </>
    );
}
