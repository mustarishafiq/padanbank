import { Head, Link, router, usePoll } from '@inertiajs/react';
import { motion } from 'motion/react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { day, plural, rm, rmShort } from '../money';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import Pager from '../parts/Pager';
import RemindModal from '../parts/RemindModal';
import Rosette from '../parts/Rosette';
import { glide } from '../parts/Shell';
import { late, longDay, type Debt } from '../reminders';
import type { Page } from '../types';

type Tab = Debt['tab'];
type Band = { label: string; sen: number; count: number; maybe_sen: number };
type Props = { tab: Tab; q: string; as_of: string | null; old_days: number | null; terms: number; gap: number; max_pause: number; bands: Band[]; counts: Record<Tab, number>; rows: Page<Debt> };

const tabs: [Tab, string][] = [['now', 'To remind'], ['waiting', 'Waiting'], ['check', 'May have paid']];
const empty: Record<Tab, string> = {
    now: 'Nobody needs a reminder right now.',
    waiting: 'Nobody was reminded or paused lately.',
    check: 'No waiting payment may belong to an overdue invoice.',
};
const url = (tab: Tab, q: string) => `/reminders?${new URLSearchParams({ tab, ...(q && { q }) })}`;

export default function Reminders({ tab, q, as_of, old_days, terms, gap, max_pause, bands, counts, rows }: Props) {
    const [writing, setWriting] = useState<Debt | null>(null);
    const [pausing, setPausing] = useState<Debt | null>(null);
    const total = bands.reduce((sum, b) => sum + b.sen, 0);
    const people = counts.now + counts.waiting + counts.check;

    // Someone else may be reminding the same customer.
    const { start, stop } = usePoll(5000, { only: ['rows', 'counts', 'bands'] }, { autoStart: false });
    useEffect(() => { if (writing) start(); return stop; }, [writing !== null]);

    if (as_of === null) {
        return (
            <>
                <Head title="Reminders" />
                <div className="heading"><h1>Reminders</h1></div>
                <div className="none"><Rosette /><p>Upload a bank statement first. Without it, nobody knows who has already paid.</p><Link href="/upload" className="button primary">Upload files</Link></div>
            </>
        );
    }

    return (
        <>
            <Head title="Reminders" />
            <section className="hero owing">
                <div className="hero-text">
                    <h1>Overdue from {plural(people, 'customer')}</h1>
                    <p className="figure">{rmShort(total)}</p>
                    <p>Unpaid more than {plural(terms, 'day')} after the invoice date, counted to {day(as_of)}, the last day in your bank statements.</p>
                </div>
                {total > 0 && <Columns bands={bands} />}
            </section>

            {old_days! > 7 && <Link href="/upload" className="notice warn"><Icon name="upload" /><span>Your bank statements stop at {longDay(as_of)}. Upload the latest one first, so nobody who has paid gets a reminder.</span><Icon name="next" size={18} /></Link>}

            <nav className="tabs three" aria-label="Customers">
                {tabs.map(([key, label]) => (
                    <Link key={key} href={url(key, q)} preserveScroll preserveState aria-current={tab === key ? 'page' : undefined}>
                        {tab === key && <motion.span layoutId="debt-tab" className="here" transition={glide} />}
                        <b>{counts[key]}</b>
                        <span>{label}</span>
                    </Link>
                ))}
            </nav>
            {people > 0 && <Search tab={tab} q={q} />}

            {rows.data.length === 0 ? (
                <div className="none">
                    <Rosette />
                    <p>{q ? 'No customer here matches the search.' : empty[tab]}</p>
                    {q && <Link href={url(tab, '')} preserveState className="button">Clear search</Link>}
                </div>
            ) : (
                <ul className="debts" key={`${tab}-${q}-${rows.current_page}`}>
                    {rows.data.map((row) => <Card key={row.customer} row={row} gap={gap} onWrite={() => setWriting(row)} onPause={() => setPausing(row)} />)}
                </ul>
            )}
            <Pager page={rows} />

            {writing && <RemindModal row={writing} live={rows.data.find((r) => r.customer === writing.customer)} onClose={() => setWriting(null)} />}
            {pausing && <Pause row={pausing} max={max_pause} onClose={() => setPausing(null)} />}
        </>
    );
}

/** Four columns that grow with time: the longer a debt waits, the brighter it burns. */
function Columns({ bands }: { bands: Band[] }) {
    const most = Math.max(...bands.map((b) => b.sen));

    return (
        <div className="owing-art">
            <h2>Days past the due date</h2>
            <ol>
                {bands.map((b, i) => (
                    <li key={b.label} style={{ '--i': i } as CSSProperties}>
                        <div className="stand">
                            {b.sen > 0 && <b>{rmShort(b.sen)}</b>}
                            <div className={`tower late${i}`} style={{ height: `calc((100% - 1.75rem) * ${b.sen ? Math.max(0.03, b.sen / most) : 0})` }}>
                                {b.maybe_sen > 0 && <i className="maybe" style={{ height: `${(b.maybe_sen / b.sen) * 100}%` }} />}
                            </div>
                        </div>
                        <span>{b.label}<small>{plural(b.count, 'invoice')}</small></span>
                    </li>
                ))}
            </ol>
            {bands.some((b) => b.maybe_sen > 0) && <p className="maybe-key"><i className="maybe" />May already be paid. The payment waits in Review.</p>}
        </div>
    );
}

function Card({ row, gap, onWrite, onPause }: { row: Debt; gap: number; onWrite: () => void; onPause: () => void }) {
    const last = row.past[0];
    const waitingFor = `/${row.maybe.in === 'pending' ? 'approvals' : `review?${new URLSearchParams({ tab: row.maybe.in ?? 'review', q: row.customer })}`}`;

    return (
        <li>
            <header>
                <h2>{row.customer}</h2>
                <p className="owed">{rm(row.sen || row.maybe.sen)}</p>
            </header>
            <div className="blocks" aria-hidden="true">
                {row.invoices.map((i) => <i key={i.number} className={`late${late(i.days)} ${i.maybe ? 'maybe' : ''}`} style={{ flexGrow: i.sen }} />)}
            </div>
            <p className="soft">{plural(row.count || row.maybe.count, 'invoice')}, oldest {plural(row.days, 'day')} late</p>

            {row.pause && <p className="state"><Icon name="wait" size={20} /><span><b>Paused until {longDay(row.pause.until)}</b>{row.pause.note && <span>{row.pause.note}</span>}<small>By {row.pause.by}</small></span></p>}
            {last && !row.pause && <p className="state"><Icon name="check" size={20} /><span><b>{last.tone} reminder on {last.at}</b><small>{plural(row.past.length, 'reminder')} so far, last by {last.by}{row.rest_until && `. Back on the list ${longDay(row.rest_until)}`}</small></span></p>}
            {row.maybe.count > 0 && (
                <Link href={waitingFor} className="state maybe-link">
                    <Icon name="review" size={20} />
                    <span><b>{row.sen > 0 ? `${rm(row.maybe.sen)} more may already be paid` : 'They may already have paid'}</b><small>{row.maybe.in === 'pending' ? 'The payment waits for approval' : 'A payment waits in Review'}</small></span>
                    <Icon name="next" size={18} />
                </Link>
            )}

            {row.sen > 0 && (
                <div className="acts">
                    {row.pause
                        ? <button onClick={() => router.post('/reminders/resume', { customer: row.customer }, { preserveScroll: true, preserveState: true })}>End pause</button>
                        : <button className={row.tab === 'now' ? 'primary' : undefined} onClick={onWrite}>{row.tab === 'now' ? 'Write reminder' : 'Remind again'}</button>}
                    <button className="text" onClick={onPause} aria-label={`${row.pause ? 'Change the pause for' : 'Pause'} ${row.customer}`}>{row.pause ? 'Change date' : 'Pause'}</button>
                </div>
            )}
        </li>
    );
}

function Search({ tab, q }: { tab: Tab; q: string }) {
    const [text, setText] = useState(q);
    const sent = useRef(q);
    useEffect(() => { if (q !== sent.current) { sent.current = q; setText(q); } }, [q]);
    useEffect(() => {
        const next = text.trim();
        if (next === sent.current) return;
        const timer = setTimeout(() => { sent.current = next; router.get(url(tab, next), {}, { preserveState: true, preserveScroll: true, replace: true }); }, 300);
        return () => clearTimeout(timer);
    }, [text]);

    return (
        <label className="search only">
            <span className="sr">Search customers</span>
            <Icon name="search" size={20} />
            <input type="search" enterKeyHint="search" maxLength={100} placeholder="Customer name" value={text} onChange={(e) => setText(e.target.value)} />
            {text && <button type="button" className="icon" aria-label="Clear search" onClick={() => setText('')}><Icon name="close" size={18} /></button>}
        </label>
    );
}

const inDays = (n: number) => {
    const d = new Date();
    d.setDate(d.getDate() + n);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

function Pause({ row, max, onClose }: { row: Debt; max: number; onClose: () => void }) {
    const [until, setUntil] = useState(row.pause?.until ?? inDays(7));
    const [note, setNote] = useState(row.pause?.note ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <Modal title="Pause reminders" onClose={onClose} footer={<button className="primary" form="pause" disabled={busy}>Pause until {until ? longDay(until) : 'a date'}</button>}>
            <form id="pause" className="stack" onSubmit={(e) => { e.preventDefault(); router.post('/reminders/pause', { customer: row.customer, until, note }, { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose, onError: setErrors }); }}>
                <p className="big-name">{row.customer}</p>
                <div className="quick" role="group" aria-label="Pause for">
                    {([[3, '3 days'], [7, '1 week'], [14, '2 weeks'], [30, '30 days']] as const).map(([n, label]) => <button key={n} type="button" aria-pressed={until === inDays(n)} onClick={() => setUntil(inDays(n))}>{label}</button>)}
                </div>
                <label className="field">Until<input type="date" required min={inDays(1)} max={inDays(max)} value={until} onChange={(e) => setUntil(e.target.value)} />{errors.until && <span className="problem" role="alert">{errors.until}</span>}</label>
                <label className="field">Why, if you want to say<input maxLength={200} placeholder="Promised to pay on Friday" value={note} onChange={(e) => setNote(e.target.value)} />{errors.note && <span className="problem" role="alert">{errors.note}</span>}</label>
                <p className="hint">The customer comes back to the list on that day if anything is still unpaid.</p>
            </form>
        </Modal>
    );
}
