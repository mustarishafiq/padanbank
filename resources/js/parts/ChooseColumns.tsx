import { router, usePage } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { day, plural, rm } from '../money';
import Icon from './Icon';
import Modal from './Modal';

export type Waiting = { id: number; kind: 'bank' | 'invoice'; filename: string; question: string | null };
type Columns = Record<string, number[]>;
type Choice = { sheet: number; header: number; columns?: Columns; month_first?: boolean };
type Read = { date: string; amount_sen: number; description?: string; reference?: string; number?: string; customer?: string };
type Preview = {
    sheets: string[]; sheet: number; headers: Record<string, string>; header: number; names: string[]; sample: string[][];
    columns: Columns; month_first: boolean; partial: boolean; pdf: boolean;
    read: { rows: Read[]; in: number; out: number; sen: number; bad: number; errors: { row: number; place?: string; message: string }[]; proof: { rows: number; proved: number; wrong: string[]; wrong_count: number } | null; from: string | null; to: string | null } | null;
};
type Field = { key: string; label: string; none?: string };

const fields: Record<Waiting['kind'], Field[]> = {
    bank: [
        { key: 'date', label: 'Date' }, { key: 'description', label: 'Description' }, { key: 'amount', label: 'Credit or amount' },
        { key: 'direction', label: 'In or out', none: 'No such column' }, { key: 'reference', label: 'Reference', none: 'Not in this file' },
    ],
    invoice: [{ key: 'number', label: 'Invoice No' }, { key: 'customer', label: 'Customer' }, { key: 'date', label: 'Date' }, { key: 'amount', label: 'Amount' }],
};
const letter = (c: number): string => (c < 26 ? '' : letter(Math.floor(c / 26) - 1)) + String.fromCharCode(65 + (c % 26));

/** Asked once for each kind of file. Every change is read by the server at once, so the result is seen before anything is saved. */
export default function ChooseColumns({ file, onClose }: { file: Waiting; onClose: () => void }) {
    const { errors } = usePage().props;
    const [choice, setChoice] = useState<Choice | null>(null);
    const [view, setView] = useState<Preview | null>(null);
    const [failed, setFailed] = useState<string | null>(null);
    const [name, setName] = useState(file.filename.replace(/\.\w+$/, '').replace(/[\d_-]+/g, ' ').trim().slice(0, 60));
    const [busy, setBusy] = useState(false);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        const abort = new AbortController();
        setLoading(true);
        const timer = setTimeout(async () => {
            try {
                const query = new URLSearchParams();
                if (choice) {
                    query.set('sheet', String(choice.sheet));
                    if (choice.header) query.set('header', String(choice.header)); // 0 = find it
                    if (choice.columns) {
                        query.set('month_first', choice.month_first ? '1' : '0');
                        Object.entries(choice.columns).forEach(([key, list]) => list.forEach((c) => query.append(`columns[${key}][]`, String(c))));
                    }
                }
                const response = await fetch(`/upload/${file.id}/columns?${query}`, { signal: abort.signal, headers: { Accept: 'application/json' } });
                const data = await response.json();
                if (!response.ok) throw new Error([409, 422].includes(response.status) ? data.message : '');
                setView(data);
                setFailed(null);
                setLoading(false);
            } catch (e) {
                if (abort.signal.aborted) return;
                setFailed((e as Error).message || 'The file could not be loaded. Check your connection, then close this and try again.');
                setLoading(false);
            }
        }, choice ? 120 : 0);
        return () => { clearTimeout(timer); abort.abort(); };
    }, [choice, file.id]);

    const list = fields[file.kind];
    const columns = choice?.columns ?? view?.columns ?? {};
    const monthFirst = choice?.month_first ?? view?.month_first ?? false;
    const change = (next: Partial<Choice>) => view && setChoice({ sheet: view.sheet, header: view.header, columns, month_first: monthFirst, ...next });
    /** A column has one job only: choosing it here takes it away from where it was. */
    const pick = (key: string, at: number, column: number | null) => {
        const next = Object.fromEntries(Object.entries(columns).map(([k, v]) => [k, v.filter((c) => c !== column)]));
        const mine = [...(columns[key] ?? [])];
        column === null ? mine.splice(at, 1) : mine.splice(at, 1, column);
        next[key] = mine.filter((c, i) => mine.indexOf(c) === i);
        change({ columns: next });
    };
    const job = (c: number) => list.find((f) => columns[f.key]?.includes(c));
    const title = (c: number) => view?.names[c] || `Column ${letter(c)}`;
    const missing = list.filter((f) => !f.none && !columns[f.key]?.length);
    const read = view?.read;
    const ready = !loading && !failed && missing.length === 0 && !!read && read.in > 0;

    const send = (path: string, data = {}) => router.post(`/upload/${file.id}/${path}`, data, {
        preserveScroll: true, onStart: () => setBusy(true), onSuccess: onClose, onFinish: () => setBusy(false),
    });

    return (
        <Modal
            title="Match the columns"
            onClose={onClose}
            footer={
                <>
                    <button className="text drop" disabled={busy} onClick={() => send('discard')}>Delete file</button>
                    <button className="primary" disabled={busy || !ready || !name.trim()} onClick={() => send('columns', { sheet: view!.sheet, header: view!.header, columns, month_first: monthFirst, name: name.trim() })}>Save and read</button>
                </>
            }
        >
            <p className="lead-in"><b>{file.filename}</b> {file.question} Your answer is remembered for the next file like this.</p>
            {failed && <p className="problem" role="alert">{failed}</p>}
            {!view && !failed && <div className="grid-wait" aria-label="Loading the file" />}
            {view && (
                <>
                    {!view.pdf && (view.sheets.length > 1 || Object.keys(view.headers).length > 1) && (
                        <div className="where">
                            {view.sheets.length > 1 && (
                                <label className="field">Sheet
                                    <span className="select"><select value={view.sheet} onChange={(e) => setChoice({ sheet: Number(e.target.value), header: 0 })}>
                                        {view.sheets.map((s, i) => <option key={i} value={i}>{s}</option>)}
                                    </select><Icon name="down" size={16} /></span>
                                </label>
                            )}
                            <label className="field">Row with the column names
                                <span className="select"><select value={view.header} onChange={(e) => setChoice({ sheet: view.sheet, header: Number(e.target.value) })}>
                                    {Object.entries(view.headers).map(([n, text]) => <option key={n} value={n}>{n}: {text.slice(0, 70)}</option>)}
                                </select><Icon name="down" size={16} /></span>
                            </label>
                        </div>
                    )}

                    <div className="grid" tabIndex={0} role="region" aria-label="First rows of the file">
                        <table>
                            <thead>
                                <tr className="jobs" aria-hidden="true">
                                    {view.names.map((_, c) => {
                                        const f = job(c);
                                        return <td key={c}>{f && <span key={f.key} className={`job ${f.key}`}>{f.label}</span>}</td>;
                                    })}
                                </tr>
                                <tr>{view.names.map((_, c) => <th key={c} scope="col" className={job(c)?.key}>{title(c)}</th>)}</tr>
                            </thead>
                            <tbody>
                                {view.sample.map((row, n) => <tr key={n}>{view.names.map((_, c) => <td key={c} className={job(c)?.key}>{row[c]}</td>)}</tr>)}
                            </tbody>
                        </table>
                    </div>

                    <div className="jobs-form">
                        {list.map((f) => {
                            const mine = columns[f.key] ?? [];
                            const slots = f.key === 'description' && mine.length > 0 && mine.length < 3 ? [...mine, null] : mine.length ? mine : [null];
                            return (
                                <fieldset key={f.key} className={f.key}>
                                    <legend><i />{f.label}</legend>
                                    {slots.map((c, at) => (
                                        <span className="select" key={at}>
                                            <select aria-label={at ? `${f.label}, column ${at + 1}` : f.label} value={c ?? ''} onChange={(e) => pick(f.key, at, e.target.value === '' ? null : Number(e.target.value))}>
                                                <option value="">{at ? 'Join another column' : f.none ?? 'Choose a column'}</option>
                                                {view.names.map((_, i) => <option key={i} value={i}>{title(i)}</option>)}
                                            </select>
                                            <Icon name="down" size={16} />
                                        </span>
                                    ))}
                                </fieldset>
                            );
                        })}
                        <fieldset className="order">
                            <legend>Dates are written</legend>
                            <div className="chips">
                                <button type="button" aria-pressed={!monthFirst} onClick={() => change({ month_first: false })}>Day first</button>
                                <button type="button" aria-pressed={monthFirst} onClick={() => change({ month_first: true })}>Month first</button>
                            </div>
                        </fieldset>
                    </div>

                    <section className={`result ${loading ? 'loading' : ''}`} aria-live="polite">
                        {missing.length > 0 ? <p>Choose a column for {missing.map((f) => f.label).join(', ')} to see the result.</p> : read && (
                            <>
                                <h3>{file.kind === 'bank' ? 'Money in' : 'Invoices'}{view.partial && ', first 300 rows'}</h3>
                                <p className="total">{rm(read.sen)}</p>
                                <div className="share" aria-hidden="true">
                                    <i className="in" style={{ flexGrow: read.in }} /><i className="out" style={{ flexGrow: read.out }} /><i className="bad" style={{ flexGrow: read.bad }} />
                                </div>
                                <p className="counts">
                                    <span className="in">{plural(read.in, file.kind === 'bank' ? 'payment' : 'invoice')}</span>
                                    {read.out > 0 && <span className="out">{read.out} money out, skipped</span>}
                                    {read.bad > 0 && <span className="bad">{plural(read.bad, 'row')} not readable</span>}
                                </p>
                                {read.from && <p>From {day(read.from)} {read.from.slice(0, 4)} to {day(read.to!)} {read.to!.slice(0, 4)}</p>}
                                <ul>
                                    <AnimatePresence initial={false} mode="popLayout">
                                        {read.rows.map((r, i) => (
                                            <motion.li key={`${i}-${r.date}-${r.amount_sen}-${r.description ?? r.number}`} initial={{ opacity: 0, x: 12 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0 }}>
                                                <span>{r.description ?? r.customer}<small>{day(r.date)}{(r.reference ?? r.number) && `, ${r.reference ?? r.number}`}</small></span>
                                                <b>{rm(r.amount_sen)}</b>
                                            </motion.li>
                                        ))}
                                    </AnimatePresence>
                                </ul>
                                {read.proof && (read.proof.wrong_count === 0
                                    ? read.proof.proved > 0 && <p className="right"><Icon name="check" size={16} />The running balance agrees with {read.proof.proved} of {plural(read.proof.rows, 'payment')}, in and out.</p>
                                    : <p className="wrong">The running balance does not agree at {plural(read.proof.wrong_count, 'payment')}, first at {read.proof.wrong[0]}. Check that Credit or amount is the money in column.</p>)}
                                {read.errors.map((e) => <p key={e.row} className="wrong">{e.place ?? `Row ${e.row}`}: {e.message}</p>)}
                                {file.kind === 'bank' && read.out === 0 && read.in > 0 && <p className="wrong">No money out was found. If this file also lists money out, check the Credit or amount and In or out columns.</p>}
                            </>
                        )}
                    </section>
                    <label className="field note">Name for this format<input maxLength={60} value={name} onChange={(e) => setName(e.target.value)} /></label>
                    {Object.values(errors).map((e) => <p key={String(e)} className="problem" role="alert">{String(e)}</p>)}
                </>
            )}
        </Modal>
    );
}
