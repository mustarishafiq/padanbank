import { Head, router, useForm, usePoll } from '@inertiajs/react';
import { plural } from '../money';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import ChooseColumns from '../parts/ChooseColumns';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import { glide } from '../parts/Shell';

type Import = {
    id: number; kind: 'bank' | 'invoice'; filename: string; status: string; progress: number; added: number; duplicates: number;
    skipped: number; failure: string | null; errors: { row: number | null; sheet?: string | null; place?: string; message: string }[]; by: string; at: string;
    mine: boolean; format: string | null; note: string | null; question: string | null;
    /** PDF statements: payments that agree with the running balance. */
    proof: { rows: number; proved: number; wrong: string[] } | null;
};
type Format = { id: number; kind: 'bank' | 'invoice'; name: string; uses: number; columns: { field: string; names: string }[] };

const labels: Record<string, string> = { date: 'Date', description: 'Description', amount: 'Amount', direction: 'In or out', reference: 'Reference', number: 'Invoice No', customer: 'Customer' };

export default function Imports({ imports, formats }: { imports: Import[]; formats: Format[] }) {
    const working = imports.some((i) => ['queued', 'reading', 'matching'].includes(i.status));
    const { start, stop } = usePoll(700, { only: ['imports', 'formats'] }, { autoStart: false });
    useEffect(() => { working ? start() : stop(); return stop; }, [working]);
    const [open, setOpen] = useState<number | null>(null);
    const [forget, setForget] = useState<Format | null>(null);
    // Ask at once when a file this person just uploaded turns out to need an answer. Older ones wait in the list.
    const seen = useRef(new Set(imports.filter((i) => i.status === 'columns').map((i) => i.id)));
    useEffect(() => {
        const asking = imports.find((i) => i.mine && i.status === 'columns' && !seen.current.has(i.id));
        if (asking && open === null) { seen.current.add(asking.id); setOpen(asking.id); }
    }, [imports, open]);
    const file = imports.find((i) => i.id === open && i.status === 'columns');

    return (
        <>
            <Head title="Upload" />
            <div className="heading"><h1>Upload</h1></div>
            <p className="lead">Start with invoices, then the bank statement. You can upload the same file again, and rows already here are skipped.</p>
            <div className="uploads">
                <Upload kind="invoice" title="Invoice list" columns="Invoice No, Customer, Date, Amount" />
                <Upload kind="bank" title="Bank statement" columns="Date, Description, Credit" />
            </div>

            {formats.length > 0 && (
                <>
                    <h2 className="sub">Saved formats</h2>
                    <ul className="formats">
                        {formats.map((f) => (
                            <li key={f.id}>
                                <span className={`badge ${f.kind === 'bank' ? '' : 'confirmed'}`}><Icon name="columns" size={20} /></span>
                                <div>
                                    <b>{f.name}</b>
                                    <small>{f.kind === 'bank' ? 'Bank statement' : 'Invoices'}, {f.uses ? `read ${plural(f.uses, 'time')}` : 'not used yet'}</small>
                                    <dl>{f.columns.map((c) => <div key={c.field} className={c.field}><dt>{labels[c.field]}</dt><dd>{c.names}</dd></div>)}</dl>
                                </div>
                                <button className="icon" aria-label={`Remove ${f.name}`} onClick={() => setForget(f)}><Icon name="close" size={18} /></button>
                            </li>
                        ))}
                    </ul>
                </>
            )}

            {imports.length > 0 && <h2 className="sub">Recent files</h2>}
            <ul className="imports">
                <AnimatePresence initial={false}>
                    {imports.map((i) => (
                        <motion.li key={i.id} initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: 'auto' }}>
                            <div className="import">
                                <span className={`badge ${i.status}`}><Icon name={i.status === 'done' ? 'check' : i.status === 'failed' ? 'close' : i.status === 'columns' ? 'columns' : 'file'} size={20} /></span>
                                <div>
                                    <b>{i.filename}</b>
                                    <small>{i.kind === 'bank' ? 'Bank statement' : 'Invoices'}, {i.by}, {i.at}{i.format && `, read as ${i.format}`}</small>
                                    {i.status === 'done' && <p>{plural(i.added, 'new row')}{i.duplicates > 0 && `, ${i.duplicates} already here`}{i.skipped > 0 && `, ${i.skipped} money out skipped`}</p>}
                                    {i.status === 'done' && i.proof && (i.proof.wrong.length === 0
                                        ? <p className="proof"><Icon name="check" size={16} />The running balance agrees with {i.proof.proved === i.proof.rows ? `all ${plural(i.proof.rows, 'payment')}` : `${i.proof.proved} of ${plural(i.proof.rows, 'payment')}`}, in and out</p>
                                        : <p className="file-note">The running balance does not agree at {i.proof.wrong.slice(0, 3).join('; ')}{i.proof.wrong.length > 3 && ' and other places'}. Check these against the statement.</p>)}
                                    {i.note && <p className="file-note">{i.note}</p>}
                                    {i.status === 'columns' && <div className="ask"><p>{i.question} Nothing is added until you choose the columns.</p><button className="primary" onClick={() => setOpen(i.id)}>Choose columns</button></div>}
                                    {i.status === 'failed' && <p className="problem">{i.failure}</p>}
                                    {!['done', 'failed', 'columns'].includes(i.status) && (
                                        <div className="progress" role="progressbar" aria-valuenow={i.progress} aria-valuemin={0} aria-valuemax={100} aria-label={i.filename}>
                                            <span>{{ queued: 'Waiting in line', reading: 'Reading the file', matching: 'Finding matches' }[i.status]}</span>
                                            <div className="meter"><i style={{ width: `${Math.max(4, i.progress)}%` }} /></div>
                                        </div>
                                    )}
                                    {i.errors.length > 0 && (
                                        <details>
                                            <summary>{plural(i.errors.length, 'row')} not added</summary>
                                            <ul>{i.errors.map((e, n) => <li key={n}>{e.place ? `${e.place}: ` : <>{e.sheet && `Sheet ${e.sheet}, `}{e.row && `${e.sheet ? 'row' : 'Row'} ${e.row}: `}</>}{e.message}</li>)}</ul>
                                        </details>
                                    )}
                                </div>
                            </div>
                        </motion.li>
                    ))}
                </AnimatePresence>
            </ul>
            {file && <ChooseColumns key={file.id} file={file} onClose={() => setOpen(null)} />}
            {forget && (
                <Modal title="Remove this format?" onClose={() => setForget(null)} footer={<button className="danger" onClick={() => router.post(`/formats/${forget.id}/forget`, {}, { preserveScroll: true, onSuccess: () => setForget(null) })}>Remove format</button>}>
                    <p className="big-name">{forget.name}</p>
                    <p>You will be asked about the columns again the next time a file like this is uploaded. If you then choose other columns, rows that were already added can be added again.</p>
                </Modal>
            )}
        </>
    );
}

function Upload({ kind, title, columns }: { kind: 'bank' | 'invoice'; title: string; columns: string }) {
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    const form = useForm<{ kind: string; file: File | null; ask: boolean; password: string }>({ kind, file: null, ask: false, password: '' });
    const [locked, setLocked] = useState(false);
    const choose = (file?: File) => { if (file) { form.clearErrors(); setLocked(false); form.setData((d) => ({ ...d, file, password: '' })); } };
    const secret = useRef<HTMLInputElement>(null);
    useEffect(() => { if (locked) secret.current?.focus(); }, [locked]);

    return (
        <form
            className={`upload ${over ? 'over' : ''}`}
            onDragOver={(e) => { e.preventDefault(); setOver(true); }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => { e.preventDefault(); setOver(false); choose(e.dataTransfer.files[0]); }}
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/upload', { preserveScroll: true, onError: (e) => { if (e.password) setLocked(true); }, onSuccess: () => { setLocked(false); form.setData((d) => ({ ...d, file: null, ask: false, password: '' })); if (input.current) input.current.value = ''; } });
            }}
        >
            <span className="badge"><Icon name={kind === 'bank' ? 'upload' : 'file'} /></span>
            <h2>{title}</h2>
            <p>{columns}. Other column names work too: you are asked once.</p>
            <label className="button pick">
                <span>{form.data.file?.name ?? (kind === 'bank' ? 'Choose CSV, Excel or PDF' : 'Choose CSV or Excel')}</span>
                <input ref={input} type="file" accept={`.csv,.txt,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet${kind === 'bank' ? ',.pdf,application/pdf' : ''}`} onChange={(e) => choose(e.target.files?.[0])} />
            </label>
            {form.data.file && <label className="tickbox"><input type="checkbox" checked={form.data.ask} onChange={(e) => form.setData('ask', e.target.checked)} />Let me choose the columns</label>}
            <AnimatePresence initial={false}>
                {locked && (
                    <motion.div className="unlock" initial={{ height: 0, opacity: 0 }} animate={{ height: 'auto', opacity: 1 }} exit={{ height: 0, opacity: 0 }} transition={glide}>
                        <label className="field"><span className="with-icon"><Icon name="key" size={18} />PDF password</span>
                            <input ref={secret} type="password" autoComplete="off" maxLength={128} value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} aria-invalid={!!form.errors.password} />
                        </label>
                        {form.errors.password && <p className="problem" role="alert">{form.errors.password}</p>}
                        <p className="hint">Used once to open the file, then forgotten.</p>
                    </motion.div>
                )}
            </AnimatePresence>
            {form.errors.file && <p className="problem" role="alert">{form.errors.file}</p>}
            <button className="primary" disabled={!form.data.file || form.processing || (locked && !form.data.password)}>{form.processing ? 'Reading' : 'Upload'}</button>
        </form>
    );
}
