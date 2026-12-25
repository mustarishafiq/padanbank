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
const events: Record<string, string> = { 'invoice.paid': 'paid', 'invoice.reopened': 'reopened', ping: 'Test message' };
const looks: Record<Delivery['status'], [string, IconName]> = { delivered: ['Delivered', 'check'], pending: ['Waiting', 'wait'], failed: ['Failed', 'close'] };

export default function Integrations({ base, tokens, webhook, received, sent, waiting, deliveries, fresh }: Props) {
    const [open, setOpen] = useState<null | 'token' | 'webhook' | 'example' | Token>(null);
    const [seen, setSeen] = useState<string | null>(null);
    const on = !!webhook?.active;
    const close = () => setOpen(null);
    const { start, stop } = usePoll(2000, { only: ['deliveries', 'sent', 'waiting'] }, { autoStart: false });
    useEffect(() => { waiting ? start() : stop(); return stop; }, [waiting]);

    return (
        <>
            <Head title="Integrations" />
            <div className="heading"><h1>Integrations</h1><button onClick={() => setOpen('example')}>Examples</button></div>

            <section className="hero bridge">
                <div className="from-out"><h2>Invoices in</h2><p className="figure"><CountUp value={received} format={whole} /></p><p>{tokens.length > 0 ? 'Received straight from other systems' : 'No system connected yet'}</p></div>
                <Bridge inbound={tokens.length > 0} outbound={on} />
                <div className="to-out"><h2>Updates out</h2><p className="figure"><CountUp value={sent} format={whole} /></p><p>{on ? 'Sent when an invoice is paid' : 'No address to send to yet'}</p></div>
            </section>

            <div className="links">
                <section className="card">
                    <header><div><h2>API keys</h2><p>For systems that send invoices here</p></div><button className="primary" onClick={() => setOpen('token')}>Create key</button></header>
                    {tokens.length === 0 && <p className="blank">Create one key for each system. If one leaks, revoke only that one.</p>}
                    <ul className="rows">
                        {tokens.map((t) => (
                            <li key={t.id}>
                                <span className="badge certain-badge"><Icon name="key" size={20} /></span>
                                <p><b>{t.name}</b><small>Ends in {t.hint}, by {t.by}, {t.at}</small><small>{t.used ? `Used ${t.used}` : 'Never used'}</small></p>
                                <button aria-label={`Revoke key ${t.name}`} onClick={() => setOpen(t)}>Revoke</button>
                            </li>
                        ))}
                    </ul>
                </section>

                <section className="card">
                    <header><div><h2>Webhook</h2><p>Tell another system when an invoice is paid</p></div>{!on && <button className="primary" onClick={() => setOpen('webhook')}>Set up</button>}</header>
                    {on ? (
                        <>
                            <p className="address">{webhook!.url}</p>
                            <div className="acts">
                                <button onClick={() => router.post('/integrations/webhook/test', {}, { preserveScroll: true })}>Send test</button>
                                <button onClick={() => setOpen('webhook')}>Change</button>
                                <button className="danger" onClick={() => router.post('/integrations/webhook/stop', {}, { preserveScroll: true })}>Turn off</button>
                            </div>
                        </>
                    ) : <p className="blank">Without a webhook, other systems can still ask for an invoice's status through the API.</p>}
                </section>
            </div>

            {deliveries.length > 0 && (
                <section className="card sent">
                    <header><div><h2>Recent deliveries</h2><p>Failed deliveries are tried up to 6 times</p></div></header>
                    <ol className="ticks" aria-hidden="true">{[...deliveries].reverse().map((d, i) => <li key={d.id} className={d.status} title={looks[d.status][0]} style={{ animationDelay: `${i * 14}ms` }} />)}</ol>
                    <ul className="rows">
                        {deliveries.slice(0, 10).map((d) => (
                            <li key={d.id}>
                                <span className={`badge ${{ delivered: 'certain-badge', pending: 'review', failed: 'failed' }[d.status]}`}><Icon name={looks[d.status][1]} size={20} /></span>
                                <p><b>{d.number} {events[d.type] ?? d.type}</b><small>{looks[d.status][0]}, {d.at}{d.attempts > 1 && `, attempt ${d.attempts}`}</small>{d.error && <small className="problem">{d.error}</small>}</p>
                                {d.status === 'failed' && on && <button onClick={() => router.post(`/integrations/deliveries/${d.id}/retry`, {}, { preserveScroll: true })}>Try again</button>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {open === 'token' && <NewToken onClose={close} />}
            {open === 'webhook' && <SetWebhook url={webhook?.url ?? ''} onClose={close} />}
            {open === 'example' && <Example base={base} onClose={close} />}
            {open && typeof open === 'object' && (
                <Modal title="Revoke this key?" onClose={close} footer={<button className="danger" onClick={() => router.post(`/integrations/keys/${open.id}/revoke`, {}, { onSuccess: close })}>Revoke key</button>}>
                    <p>"{open.name}" stops being able to send invoices at once. Invoices already received stay. A revoked key cannot be turned back on.</p>
                </Modal>
            )}
            {fresh && fresh.value !== seen && !open && (
                <Modal title={fresh.kind === 'token' ? 'Save this key' : 'Save this secret'} onClose={() => setSeen(fresh.value)} footer={<button className="primary" onClick={() => setSeen(fresh.value)}>I saved it</button>}>
                    <p className="callout">It is shown only once. Copy it now.</p>
                    <Copy text={fresh.value} label={fresh.kind === 'token' ? 'API key' : 'Webhook secret'} />
                    <p className="hint">{fresh.kind === 'token' ? 'Put this key in the system that will send invoices. Anyone who has it can add and read this company\'s invoices.' : 'Use this secret to check that a message really came from PadanBank.'}</p>
                </Modal>
            )}
        </>
    );
}

function NewToken({ onClose }: { onClose: () => void }) {
    const form = useForm({ name: '' });

    return (
        <Modal title="Create API key" onClose={onClose} footer={<button className="primary" form="new-token" disabled={form.processing}>Create key</button>}>
            <form id="new-token" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/integrations/keys', { onSuccess: onClose }); }}>
                <label className="field">System that will use it<input required maxLength={60} placeholder="Example: Invoice system" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />{form.errors.name && <span className="problem" role="alert">{form.errors.name}</span>}</label>
            </form>
        </Modal>
    );
}

function SetWebhook({ url, onClose }: { url: string; onClose: () => void }) {
    const form = useForm({ url });

    return (
        <Modal title="Set up webhook" onClose={onClose} footer={<button className="primary" form="webhook" disabled={form.processing}>Save address</button>}>
            <form id="webhook" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/integrations/webhook', { onSuccess: onClose }); }}>
                <label className="field">Receiver address<input type="url" inputMode="url" autoCapitalize="off" required maxLength={500} placeholder="https://your-system.com/padanbank" value={form.data.url} onChange={(e) => form.setData('url', e.target.value)} />{form.errors.url && <span className="problem" role="alert">{form.errors.url}</span>}</label>
                <p className="hint">Each time you save an address, a new secret is made and the old one stops working.</p>
            </form>
        </Modal>
    );
}

function Example({ base, onClose }: { base: string; onClose: () => void }) {
    return (
        <Modal title="Examples" onClose={onClose}>
            <h3>Send an invoice</h3>
            <Copy label="Example of sending an invoice" text={`curl ${base}/invoices \\\n  -H "Authorization: Bearer YOUR_KEY" \\\n  -H "Content-Type: application/json" \\\n  -d '{"invoices":[{"number":"INV-3001","customer":"Kedai Maju","date":"2026-11-02","amount_sen":125000}]}'`} />
            <p className="hint">Amounts are in sen. Safe to send again: the same number is never added twice.</p>
            <h3>Ask for a status</h3>
            <Copy label="Example of asking for a status" text={`curl ${base}/invoices/INV-3001 \\\n  -H "Authorization: Bearer YOUR_KEY"`} />
            <p className="hint">Full documentation is in docs/API.md.</p>
        </Modal>
    );
}
