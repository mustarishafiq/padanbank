import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { plural, rm } from '../money';
import { late, longDay, phoneText, type Debt } from '../reminders';
import type { Shared } from '../types';
import Icon from './Icon';
import Modal from './Modal';

const tones = ['Friendly', 'Firm', 'Final'];
type Channel = 'whatsapp' | 'email' | 'other';

/** The app sends nothing. It opens WhatsApp or email with the text, and the person says when it was really sent. */
export default function RemindModal({ row, live, onClose }: { row: Debt; live?: Debt; onClose: () => void }) {
    const company = usePage<Shared>().props.company!;
    const [tone, setTone] = useState(row.tone);
    const [texts, setTexts] = useState(row.messages); // each tone keeps its own edits
    const [used, setUsed] = useState<Channel | null>(null);
    const [busy, setBusy] = useState(false);
    const [contact, setContact] = useState(false);
    const [error, setError] = useState('');
    const { phone, email } = live ?? row;
    const text = texts[tone - 1];
    const changed = !live ? 'This customer has just left this list. Someone else reminded or paused them, or a payment came in. Check before you send.'
        : live.sen !== row.sen ? 'What this customer owes has just changed. Close this and open it again for the new amounts.'
        : live.past[0]?.id !== row.past[0]?.id ? `${live.past[0]?.by} has just reminded this customer.`
        : live.pause?.id !== row.pause?.id ? 'Reminders to this customer have just been paused or started again.' : null;

    if (contact) return <Contact row={{ ...row, phone, email }} onDone={() => setContact(false)} onClose={onClose} />;

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            // No clipboard without https. Select the text, so that it can be copied by hand.
            const area = document.getElementById('reminder-text') as HTMLTextAreaElement;
            area.focus();
            area.select();
            if (!document.execCommand('copy')) return setError('Your browser did not copy it. The text is selected, so copy it yourself.');
        }
        setError('');
        setUsed('other');
    };
    const record = () => router.post('/reminders', { customer: row.customer, tone, channel: used, message: text, sen: row.sen }, {
        preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose, onError: (e) => setError(Object.values(e)[0]),
    });
    const blank = text.trim() === '';
    const link = (href: string, channel: Channel) => ({ href: blank ? undefined : href, target: channel === 'whatsapp' ? '_blank' : undefined, rel: 'noreferrer', 'aria-disabled': blank, onClick: () => !blank && setUsed(channel) });

    return (
        <Modal
            title="Reminder"
            still={contact}
            onClose={onClose}
            footer={used ? (
                <>
                    <p className="ask">{used === 'other' ? 'Copied. Did you send it?' : `Did you send it in ${used === 'email' ? 'your email' : 'WhatsApp'}?`}</p>
                    <button onClick={() => setUsed(null)}>Not yet</button>
                    <button className="primary" disabled={busy} onClick={record}><Icon name="check" size={20} />Mark as sent</button>
                </>
            ) : (
                <div className="ways">
                    <a className="button primary" {...link(`https://wa.me/${phone ?? ''}?text=${encodeURIComponent(text)}`, 'whatsapp')}><Icon name="chat" size={20} />WhatsApp</a>
                    <a className="button" {...link(`mailto:${encodeURIComponent(email ?? '').replace('%40', '@')}?subject=${encodeURIComponent(`Overdue invoices, ${company.name}`)}&body=${encodeURIComponent(text).replaceAll('%0A', '%0D%0A')}`, 'email')}><Icon name="mail" size={20} />Email</a>
                    <button disabled={blank} onClick={copy}><Icon name="copy" size={20} />Copy</button>
                </div>
            )}
        >
            <div className="debtor">
                <p className="big-name">{row.customer}</p>
                <p className="big">{rm(row.sen)}</p>
                <button className="text reach" onClick={() => setContact(true)}>
                    <Icon name="names" size={20} />
                    <span>{phone || email ? [phone && phoneText(phone), email].filter(Boolean).map((v) => <span key={v}>{v}</span>) : 'Add phone or email'}</span>
                    {(phone || email) && <b>Change</b>}
                </button>
            </div>
            {changed && <p className="callout" role="status">{changed}</p>}

            <fieldset className="tones">
                <legend>Tone</legend>
                {tones.map((name, i) => (
                    <label key={name}>
                        <input type="radio" name="tone" checked={tone === i + 1} onChange={() => setTone(i + 1)} />
                        <span className="steps-up" aria-hidden="true">{[0, 1, 2].map((n) => <i key={n} className={n <= i ? 'on' : undefined} />)}</span>
                        {name}
                    </label>
                ))}
            </fieldset>
            <p className="hint tone-hint">{row.tone === 1 ? 'Friendly is suggested, because these invoices were not in a reminder before.' : `${tones[row.tone - 1]} is suggested, because these invoices were in ${plural(row.tone - 1, 'reminder')}${row.tone === 3 ? ' or more' : ''} before.`}</p>

            <label className="field letter">Message<textarea id="reminder-text" rows={12} maxLength={8000} value={text} onChange={(e) => setTexts(texts.map((t, i) => (i === tone - 1 ? e.target.value : t)))} /></label>
            {error && <p className="problem" role="alert">{error}</p>}

            <h3 className="sub">{plural(row.count, 'invoice')}</h3>
            <ul className="part-list due-list">
                {row.invoices.filter((i) => !i.maybe).map((i) => (
                    <li key={i.number}><p><b>{i.number}</b><small>Due {longDay(i.due)}</small></p><p><b>{rm(i.sen)}</b><small><i className={`dot late${late(i.days)}`} />{plural(i.days, 'day')} late</small></p></li>
                ))}
            </ul>
            {row.maybe.count > 0 && <p className="hint">{plural(row.maybe.count, 'invoice')} worth {rm(row.maybe.sen)} {row.maybe.count === 1 ? 'is' : 'are'} left out, because a payment that may settle {row.maybe.count === 1 ? 'it' : 'them'} is waiting.</p>}
            {row.past.length > 0 && (
                <>
                    <h3 className="sub">Earlier reminders</h3>
                    <ul className="part-list">{row.past.map((p) => <li key={p.id}><p><b>{p.tone}</b><small>{p.at} by {p.by}</small></p><p><b>{rm(p.sen)}</b><small>{{ whatsapp: 'WhatsApp', email: 'Email', other: 'Copied' }[p.channel]}</small></p></li>)}</ul>
                </>
            )}
        </Modal>
    );
}

function Contact({ row, onDone, onClose }: { row: Debt; onDone: () => void; onClose: () => void }) {
    const form = useForm({ customer: row.customer, phone: row.phone ? phoneText(row.phone) : '', email: row.email ?? '' });

    return (
        <Modal still title="Contact details" onBack={onDone} onClose={onClose} footer={<button className="primary" form="contact" disabled={form.processing || !form.isDirty}>Save</button>}>
            <form id="contact" className="stack" noValidate onSubmit={(e) => { e.preventDefault(); form.post('/reminders/contact', { preserveScroll: true, preserveState: true, onSuccess: onDone }); }}>
                <p className="big-name">{row.customer}</p>
                <label className="field">WhatsApp number<input type="tel" inputMode="tel" maxLength={30} placeholder="012-345 6789" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} />{form.errors.phone && <span className="problem" role="alert">{form.errors.phone}</span>}</label>
                <label className="field">Email<input type="email" maxLength={255} placeholder="accounts@example.com" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />{form.errors.email && <span className="problem" role="alert">{form.errors.email}</span>}</label>
                <p className="hint">Everyone in your company can see and change these. A number without a country code is taken as Malaysian.</p>
            </form>
        </Modal>
    );
}
