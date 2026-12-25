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
            <Head title="Kata laluan" />
            <div className="heading"><h1>{forced ? 'Pilih kata laluan sendiri' : 'Tukar kata laluan'}</h1></div>
            {forced && <p className="lead">Kata laluan sekarang diberi oleh admin. Tukar dahulu, supaya hanya kau yang tahu.</p>}
            <form className="sheet" onSubmit={(e) => { e.preventDefault(); form.post('/kata-laluan', { onError: () => form.reset('password', 'password_confirmation') }); }}>
                {field('current', 'Kata laluan semasa', 'current-password')}
                {field('password', 'Kata laluan baru (sekurang-kurangnya 10 aksara)', 'new-password')}
                {field('password_confirmation', 'Taip sekali lagi', 'new-password')}
                <button className="primary" disabled={form.processing}>Tukar kata laluan</button>
            </form>
        </>
    );
}
