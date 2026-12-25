import { Head, router, useForm, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Bridge from '../charts/Bridge';
import Copy from '../parts/Copy';
import CountUp from '../parts/CountUp';
import Icon, { type IconName } from '../parts/Icon';
import Modal from '../parts/Modal';

type Token = { id: number; name: string; hint: string; by: string; at: string; used: string | null };
type Delivery = { id: number; type: string; status: 'pending' | 'delivered' | 'failed'; attempts: number; error: string | null; number: string | null; at: string };
type Props = {
    base: string; tokens: Token[]; webhook: { url: string; active: boolean } | null; received: number; sent: number; waiting: boolean;
    deliveries: Delivery[]; fresh: { kind: 'token' | 'webhook'; value: string } | null;
};

const whole = (n: number) => n.toLocaleString('en-MY');
const events: Record<string, string> = { 'invoice.paid': 'dah dibayar', 'invoice.reopened': 'dibuka semula', ping: 'Mesej ujian' };
const looks: Record<Delivery['status'], [string, IconName]> = { delivered: ['Diterima', 'check'], pending: ['Menunggu', 'wait'], failed: ['Gagal', 'close'] };

export default function Integrations({ base, tokens, webhook, received, sent, waiting, deliveries, fresh }: Props) {
    const [open, setOpen] = useState<null | 'token' | 'webhook' | 'example' | Token>(null);
    const [seen, setSeen] = useState<string | null>(null);
    const on = !!webhook?.active;
    const close = () => setOpen(null);
    const { start, stop } = usePoll(2000, { only: ['deliveries', 'sent', 'waiting'] }, { autoStart: false });
    useEffect(() => { waiting ? start() : stop(); return stop; }, [waiting]);

    return (
        <>
            <Head title="Sambungan" />
            <div className="heading"><h1>Sambungan</h1><button onClick={() => setOpen('example')}>Contoh</button></div>

            <section className="hero bridge">
                <div className="from-out"><h2>Invois masuk</h2><p className="figure"><CountUp value={received} format={whole} /></p><p>{tokens.length > 0 ? 'Diterima terus daripada sistem lain' : 'Belum ada sistem yang disambung'}</p></div>
                <Bridge inbound={tokens.length > 0} outbound={on} />
                <div className="to-out"><h2>Berita keluar</h2><p className="figure"><CountUp value={sent} format={whole} /></p><p>{on ? 'Dihantar bila invois dah dibayar' : 'Belum ada alamat untuk dihantar'}</p></div>
            </section>

            <div className="links">
                <section className="card">
                    <header><div><h2>Kunci API</h2><p>Untuk sistem yang menghantar invois ke sini</p></div><button className="primary" onClick={() => setOpen('token')}>Cipta kunci</button></header>
                    {tokens.length === 0 && <p className="blank">Cipta satu kunci untuk setiap sistem. Kalau satu bocor, batalkan yang itu sahaja.</p>}
                    <ul className="rows">
                        {tokens.map((t) => (
                            <li key={t.id}>
                                <span className="badge hijau-badge"><Icon name="key" size={20} /></span>
                                <p><b>{t.name}</b><small>Berakhir {t.hint}, oleh {t.by}, {t.at}</small><small>{t.used ? `Diguna ${t.used}` : 'Belum pernah diguna'}</small></p>
                                <button aria-label={`Batalkan kunci ${t.name}`} onClick={() => setOpen(t)}>Batalkan</button>
                            </li>
                        ))}
                    </ul>
                </section>

                <section className="card">
                    <header><div><h2>Webhook</h2><p>Beritahu sistem lain bila invois dibayar</p></div>{!on && <button className="primary" onClick={() => setOpen('webhook')}>Tetapkan</button>}</header>
                    {on ? (
                        <>
                            <p className="address">{webhook!.url}</p>
                            <div className="acts">
                                <button onClick={() => router.post('/sambungan/webhook/uji', {}, { preserveScroll: true })}>Hantar ujian</button>
                                <button onClick={() => setOpen('webhook')}>Tukar</button>
                                <button className="danger" onClick={() => router.post('/sambungan/webhook/matikan', {}, { preserveScroll: true })}>Matikan</button>
                            </div>
                        </>
                    ) : <p className="blank">Tanpa webhook, sistem lain masih boleh bertanya status invois melalui API.</p>}
                </section>
            </div>

            {deliveries.length > 0 && (
                <section className="card sent">
                    <header><div><h2>Penghantaran terkini</h2><p>Kalau gagal, dicuba semula sehingga 6 kali</p></div></header>
                    <ol className="ticks" aria-hidden="true">{[...deliveries].reverse().map((d, i) => <li key={d.id} className={d.status} title={looks[d.status][0]} style={{ animationDelay: `${i * 14}ms` }} />)}</ol>
                    <ul className="rows">
                        {deliveries.slice(0, 10).map((d) => (
                            <li key={d.id}>
                                <span className={`badge ${{ delivered: 'hijau-badge', pending: 'kuning', failed: 'failed' }[d.status]}`}><Icon name={looks[d.status][1]} size={20} /></span>
                                <p><b>{d.number} {events[d.type] ?? d.type}</b><small>{looks[d.status][0]}, {d.at}{d.attempts > 1 && `, percubaan ke-${d.attempts}`}</small>{d.error && <small className="problem">{d.error}</small>}</p>
                                {d.status === 'failed' && on && <button onClick={() => router.post(`/sambungan/penghantaran/${d.id}/semula`, {}, { preserveScroll: true })}>Cuba semula</button>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {open === 'token' && <NewToken onClose={close} />}
            {open === 'webhook' && <SetWebhook url={webhook?.url ?? ''} onClose={close} />}
            {open === 'example' && <Example base={base} onClose={close} />}
            {open && typeof open === 'object' && (
                <Modal title="Batalkan kunci ini?" onClose={close} footer={<button className="danger" onClick={() => router.post(`/sambungan/kunci/${open.id}/batal`, {}, { onSuccess: close })}>Batalkan kunci</button>}>
                    <p>"{open.name}" terus tak boleh menghantar invois. Invois yang dah diterima kekal. Kunci yang dibatalkan tak boleh dihidupkan semula.</p>
                </Modal>
            )}
            {fresh && fresh.value !== seen && !open && (
                <Modal title={fresh.kind === 'token' ? 'Simpan kunci ini' : 'Simpan rahsia ini'} onClose={() => setSeen(fresh.value)} footer={<button className="primary" onClick={() => setSeen(fresh.value)}>Dah simpan</button>}>
                    <p className="callout">Ia ditunjukkan sekali sahaja. Salin sekarang.</p>
                    <Copy text={fresh.value} label={fresh.kind === 'token' ? 'Kunci API' : 'Rahsia webhook'} />
                    <p className="hint">{fresh.kind === 'token' ? 'Letak kunci ini dalam sistem yang akan menghantar invois. Sesiapa yang memegangnya boleh menambah dan membaca invois syarikat ini.' : 'Guna rahsia ini untuk memastikan mesej yang diterima memang daripada PadanBank.'}</p>
                </Modal>
            )}
        </>
    );
}

function NewToken({ onClose }: { onClose: () => void }) {
    const form = useForm({ name: '' });

    return (
        <Modal title="Cipta kunci API" onClose={onClose} footer={<button className="primary" form="new-token" disabled={form.processing}>Cipta kunci</button>}>
            <form id="new-token" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/sambungan/kunci', { onSuccess: onClose }); }}>
                <label className="field">Sistem yang akan menggunakannya<input required maxLength={60} placeholder="Contoh: Sistem invois" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{form.errors.name && <span className="problem" role="alert">{form.errors.name}</span>}</label>
            </form>
        </Modal>
    );
}

function SetWebhook({ url, onClose }: { url: string; onClose: () => void }) {
    const form = useForm({ url });

    return (
        <Modal title="Tetapkan webhook" onClose={onClose} footer={<button className="primary" form="webhook" disabled={form.processing}>Simpan alamat</button>}>
            <form id="webhook" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/sambungan/webhook', { onSuccess: onClose }); }}>
                <label className="field">Alamat penerima<input type="url" inputMode="url" autoCapitalize="off" required maxLength={500} placeholder="https://sistem-kau.com/padanbank" value={form.data.url} onChange={(e) => form.setData('url', e.target.value)} />{form.errors.url && <span className="problem" role="alert">{form.errors.url}</span>}</label>
                <p className="hint">Setiap kali alamat disimpan, rahsia baru dijana dan yang lama terbatal.</p>
            </form>
        </Modal>
    );
}

function Example({ base, onClose }: { base: string; onClose: () => void }) {
    return (
        <Modal title="Contoh penggunaan" onClose={onClose}>
            <h3>Hantar invois</h3>
            <Copy label="Contoh menghantar invois" text={`curl ${base}/invoices \\\n  -H "Authorization: Bearer KUNCI_KAU" \\\n  -H "Content-Type: application/json" \\\n  -d '{"invoices":[{"number":"INV-3001","customer":"Kedai Maju","date":"2026-11-02","amount_sen":125000}]}'`} />
            <p className="hint">Jumlah dalam sen. Selamat dihantar semula: nombor yang sama tak akan masuk dua kali.</p>
            <h3>Tanya status</h3>
            <Copy label="Contoh bertanya status" text={`curl ${base}/invoices/INV-3001 \\\n  -H "Authorization: Bearer KUNCI_KAU"`} />
            <p className="hint">Dokumentasi penuh ada dalam docs/API.md.</p>
        </Modal>
    );
}
