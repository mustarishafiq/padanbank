import { Head, router, useForm } from '@inertiajs/react';
import { useRef, useState, type CSSProperties, type FormEvent } from 'react';
import { plural, rm } from '../money';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';

type Values = { approval_limit_sen: number; split_needs_approval: boolean; split_days: number; split_near_percent: number; write_off_limit_sen: number; set_aside_reasons: string[]; payment_terms_days: number; reminder_gap_days: number; reminder_messages: string[] };
type Props = { settings: Values; approvers: number; ranges: { days: [number, number]; near: [number, number]; write_off: number; terms: [number, number]; gap: [number, number] }; places: string[] };
type Open = 'limit' | 'split' | 'balance' | 'reasons' | 'times' | 'messages' | null;

const tones = ['Friendly', 'Firm', 'Final'];
const ringgit = (sen: number) => rm(sen).replace('RM', '');

export default function Settings({ settings: s, approvers, ranges, places }: Props) {
    const [open, setOpen] = useState<Open>(null);
    const [busy, setBusy] = useState(false);
    const close = () => setOpen(null);
    const strict = s.split_needs_approval;
    const flip = () => router.post('/settings', { split_needs_approval: !strict }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    return (
        <>
            <Head title="Settings" />
            <div className="heading"><h1>Settings</h1></div>

            <section className="rule corner">
                <div>
                    <h2>Approval limit</h2>
                    <p className="big">{rm(s.approval_limit_sen)}</p>
                    <p>Payments of this size or more need two people.</p>
                </div>
                <ol className="two" aria-label="Approval steps">
                    <li><span className="badge"><Icon name="review" /></span>One person requests</li>
                    <li><span className="badge"><Icon name="approve" /></span>Another approves</li>
                </ol>
                <button onClick={() => setOpen('limit')} aria-label="Change approval limit">Change</button>
            </section>
            {approvers < 2 && <p className="callout">Only {approvers === 1 ? '1 person' : `${approvers} people`} can approve. Nobody can approve their own requests, so add another supervisor or admin under People.</p>}

            <section className={`rule corner parts-rule ${strict ? 'on' : ''}`}>
                <div>
                    <h2>Split payments</h2>
                    <p>One payer, within <b>{plural(s.split_days, 'day')}</b>, reaching the limit together. A payment of <b>{s.split_near_percent}%</b> of the limit or more counts as just under it.</p>
                </div>
                <ol className="parts-art" aria-hidden="true">
                    {[0, 1, 2].map((i) => <li key={i}><i /><span className="badge"><Icon name={strict ? 'approve' : 'check'} size={16} /></span></li>)}
                </ol>
                <button onClick={() => setOpen('split')} aria-label="Change how split payments are found">Change</button>
                <button className="switch" role="switch" aria-checked={strict} aria-describedby="strict-about" disabled={busy} onClick={flip}>
                    <i />
                    <span><b>Require a second person</b><small id="strict-about">{strict ? 'On. Each part needs approval, even under the limit.' : 'Off. Only a warning is shown, and one person can confirm.'}</small></span>
                </button>
            </section>

            <div className="rule-pair">
                <section className="rule corner">
                    <div>
                        <h2>Small balances</h2>
                        <p className="big">{s.write_off_limit_sen ? rm(s.write_off_limit_sen) : 'Off'}</p>
                        <p>{s.write_off_limit_sen ? 'Up to this much can be closed without a payment, for example a bank fee.' : 'Every unpaid balance stays open.'}</p>
                    </div>
                    <button onClick={() => setOpen('balance')} aria-label="Change small balances">Change</button>
                </section>
                <section className="rule corner">
                    <div>
                        <h2>Set-aside reasons</h2>
                        <p>Choices for money that is not for an invoice.</p>
                    </div>
                    <ul className="tags">{s.set_aside_reasons.map((r) => <li key={r}>{r}</li>)}</ul>
                    <button onClick={() => setOpen('reasons')} aria-label="Change set-aside reasons">Change</button>
                </section>
            </div>

            <div className="rule-pair">
                <section className="rule corner">
                    <div>
                        <h2>Overdue invoices</h2>
                        <p className="big">{plural(s.payment_terms_days, 'day')}</p>
                        <p>An invoice is overdue this long after its date. After a reminder, the customer comes back to the list in {plural(s.reminder_gap_days, 'day')}.</p>
                    </div>
                    <button onClick={() => setOpen('times')} aria-label="Change when invoices are overdue">Change</button>
                </section>
                <section className="rule corner">
                    <div>
                        <h2>Reminder messages</h2>
                        <p>One for each tone. You can still edit every reminder before you send it.</p>
                    </div>
                    <ul className="tags">{tones.map((t) => <li key={t}>{t}</li>)}</ul>
                    <button onClick={() => setOpen('messages')} aria-label="Change reminder messages">Change</button>
                </section>
            </div>

            {open === 'times' && <Times settings={s} ranges={ranges} onClose={close} />}
            {open === 'messages' && <Messages list={s.reminder_messages} places={places} onClose={close} />}
            {open === 'limit' && <Amount title="Change approval limit" field="approval_limit" sen={s.approval_limit_sen} hint="Requests already waiting do not change." onClose={close} />}
            {open === 'balance' && <Amount title="Change small balances" field="write_off_limit" sen={s.write_off_limit_sen} hint={`From 0 to ${rm(ranges.write_off)}. Enter 0 to turn this off.`} onClose={close} />}
            {open === 'split' && <Split settings={s} ranges={ranges} onClose={close} />}
            {open === 'reasons' && <Reasons list={s.set_aside_reasons} onClose={close} />}
        </>
    );
}

function Amount({ title, field, sen, hint, onClose }: { title: string; field: 'approval_limit' | 'write_off_limit'; sen: number; hint: string; onClose: () => void }) {
    const form = useForm<Record<string, string>>({ [field]: ringgit(sen) });

    return (
        <Modal title={title} onClose={onClose} footer={<button className="primary" form="amount" disabled={form.processing || !form.isDirty}>Save</button>}>
            <form id="amount" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/settings', { preserveScroll: true, onSuccess: onClose }); }}>
                <label className="field">Amount in ringgit<input inputMode="decimal" required value={form.data[field]} onChange={(e) => form.setData(field, e.target.value)} />{form.errors[field] && <span className="problem" role="alert">{form.errors[field]}</span>}</label>
                <p className="hint">{hint} This change is recorded in History.</p>
            </form>
        </Modal>
    );
}

function Split({ settings, ranges, onClose }: { settings: Values; ranges: Props['ranges']; onClose: () => void }) {
    const form = useForm({ split_days: settings.split_days, split_near_percent: settings.split_near_percent });
    const { split_days: days, split_near_percent: near } = form.data;
    const from = Math.ceil((settings.approval_limit_sen * near) / 100);
    return (
        <Modal title="Find split payments" onClose={onClose} footer={<button className="primary" form="split" disabled={form.processing || !form.isDirty}>Save</button>}>
            <form id="split" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/settings', { preserveScroll: true, onSuccess: onClose }); }}>
                <label className="slide">
                    <span>Period<b>{plural(days, 'day')}</b></span>
                    <input type="range" min={ranges.days[0]} max={ranges.days[1]} value={days} aria-valuetext={plural(days, 'day')} style={fill(days, ranges.days)} onChange={(e) => form.setData('split_days', Number(e.target.value))} />
                </label>
                <ol className="days" aria-hidden="true">{Array.from({ length: ranges.days[1] }, (_, i) => <li key={i} className={i < days ? 'in' : undefined} />)}</ol>
                <label className="slide">
                    <span>Just under the limit<b>{near}%</b></span>
                    <input type="range" min={ranges.near[0]} max={ranges.near[1]} value={near} aria-valuetext={`${near} percent`} style={fill(near, ranges.near)} onChange={(e) => form.setData('split_near_percent', Number(e.target.value))} />
                </label>
                <div className="band" aria-hidden="true"><i style={{ left: `${near}%` }} /></div>
                <p className="callout">A warning appears when one payer sends two payments from {rm(from)} up to just under {rm(settings.approval_limit_sen)} within {plural(days, 'day')}. Several payments for one invoice also count.</p>
                {(form.errors.split_days || form.errors.split_near_percent) && <p className="problem" role="alert">{form.errors.split_days ?? form.errors.split_near_percent}</p>}
                <p className="hint">A longer period or a lower share finds more, and also gives more false alarms.</p>
            </form>
        </Modal>
    );
}

const fill = (value: number, [min, max]: [number, number]) => ({ '--at': `${((value - min) / (max - min)) * 100}%` }) as CSSProperties;

function Times({ settings, ranges, onClose }: { settings: Values; ranges: Props['ranges']; onClose: () => void }) {
    const form = useForm({ payment_terms_days: settings.payment_terms_days, reminder_gap_days: settings.reminder_gap_days });
    const { payment_terms_days: terms, reminder_gap_days: gap } = form.data;

    return (
        <Modal title="Overdue invoices" onClose={onClose} footer={<button className="primary" form="times" disabled={form.processing || !form.isDirty}>Save</button>}>
            <form id="times" className="stack" onSubmit={(e) => { e.preventDefault(); form.post('/settings', { preserveScroll: true, onSuccess: onClose }); }}>
                <label className="slide">
                    <span>Days to pay<b>{plural(terms, 'day')}</b></span>
                    <input type="range" min={ranges.terms[0]} max={ranges.terms[1]} value={terms} aria-valuetext={plural(terms, 'day')} style={fill(terms, ranges.terms)} onChange={(e) => form.setData('payment_terms_days', Number(e.target.value))} />
                </label>
                <label className="slide">
                    <span>Rest after a reminder<b>{plural(gap, 'day')}</b></span>
                    <input type="range" min={ranges.gap[0]} max={ranges.gap[1]} value={gap} aria-valuetext={plural(gap, 'day')} style={fill(gap, ranges.gap)} onChange={(e) => form.setData('reminder_gap_days', Number(e.target.value))} />
                </label>
                <p className="callout">An invoice dated 1 March is due on {dueFrom(terms)}. A customer who was reminded comes back to the list {plural(gap, 'day')} later, if still unpaid.</p>
                {(form.errors.payment_terms_days || form.errors.reminder_gap_days) && <p className="problem" role="alert">{form.errors.payment_terms_days ?? form.errors.reminder_gap_days}</p>}
            </form>
        </Modal>
    );
}

const dueFrom = (days: number) => new Date(Date.UTC(2027, 2, 1 + days)).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', timeZone: 'UTC' });

function Messages({ list, places, onClose }: { list: string[]; places: string[]; onClose: () => void }) {
    const [texts, setTexts] = useState(list);
    const [at, setAt] = useState(0);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const area = useRef<HTMLTextAreaElement>(null);
    const write = (text: string) => setTexts(texts.map((t, i) => (i === at ? text : t)));
    const insert = (word: string) => {
        const { selectionStart: from, selectionEnd: to } = area.current!;
        write(texts[at].slice(0, from) + word + texts[at].slice(to));
        requestAnimationFrame(() => { area.current?.focus(); area.current?.setSelectionRange(from + word.length, from + word.length); });
    };
    const save = (e: FormEvent) => {
        e.preventDefault();
        router.post('/settings', { reminder_messages: texts }, {
            preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose,
            onError: (e) => { setErrors(e); const first = [0, 1, 2].find((i) => e[`reminder_messages.${i}`]); if (first !== undefined) setAt(first); },
        });
    };

    return (
        <Modal title="Reminder messages" onClose={onClose} footer={<button className="primary" form="messages" disabled={busy || texts.join('\0') === list.join('\0')}>Save</button>}>
            <form id="messages" className="stack" onSubmit={save}>
                <div className="quick" role="group" aria-label="Tone">{tones.map((t, i) => <button key={t} type="button" aria-pressed={at === i} onClick={() => setAt(i)}>{t}{errors[`reminder_messages.${i}`] && <span className="problem"> !</span>}</button>)}</div>
                <label className="field letter">{tones[at]} message<textarea ref={area} rows={12} maxLength={2000} value={texts[at]} onChange={(e) => write(e.target.value)} /></label>
                {errors[`reminder_messages.${at}`] && <p className="problem" role="alert">{errors[`reminder_messages.${at}`]}</p>}
                <div>
                    <p className="hint">Add a word that is filled in for each customer:</p>
                    <div className="words">{places.map((p) => <button key={p} type="button" onClick={() => insert(p)}>{p}</button>)}</div>
                </div>
            </form>
        </Modal>
    );
}

function Reasons({ list, onClose }: { list: string[]; onClose: () => void }) {
    const [rows, setRows] = useState(() => list.map((name, id) => ({ id, name })));
    const [next, setNext] = useState(list.length);
    const [errors, setErrors] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const same = rows.map((r) => r.name).join('\n') === list.join('\n');
    const add = () => { setRows([...rows, { id: next, name: '' }]); setNext(next + 1); };
    const save = (e: FormEvent) => {
        e.preventDefault();
        router.post('/settings', { set_aside_reasons: rows.map((r) => r.name) }, {
            preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose, onError: (e) => setErrors([...new Set(Object.values(e))]),
        });
    };

    return (
        <Modal title="Change set-aside reasons" onClose={onClose} footer={<button className="primary" form="reasons" disabled={busy || same}>Save</button>}>
            <form id="reasons" onSubmit={save}>
                <ul className="edit-list">
                    {rows.map((r, i) => (
                        <li key={r.id}>
                            {/* A text area, so a long reason wraps on a small phone instead of being cut off. */}
                            <textarea
                                rows={1} aria-label={`Reason ${i + 1}`} required maxLength={60} autoFocus={r.id >= list.length} value={r.name}
                                onChange={(e) => setRows(rows.map((o) => (o.id === r.id ? { ...o, name: e.target.value.replace(/\n/g, ' ') } : o)))}
                                onKeyDown={(e) => { if (e.key === 'Enter' && !e.nativeEvent.isComposing) { e.preventDefault(); e.currentTarget.form!.requestSubmit(); } }}
                            />
                            <button type="button" className="icon" aria-label={`Remove ${r.name || `reason ${i + 1}`}`} disabled={rows.length === 1} onClick={() => setRows(rows.filter((o) => o.id !== r.id))}><Icon name="close" size={20} /></button>
                        </li>
                    ))}
                </ul>
                {rows.length < 12 && <button type="button" onClick={add}>Add reason</button>}
                {errors.map((e) => <p key={e} className="problem" role="alert">{e}</p>)}
                <p className="hint">Payments already set aside keep the reason they were given.</p>
            </form>
        </Modal>
    );
}
