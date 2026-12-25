import { Head, useForm, usePoll } from '@inertiajs/react';
import { plural } from '../money';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import Icon from '../parts/Icon';

type Import = {
    id: number; kind: 'bank' | 'invoice'; filename: string; status: string; progress: number; added: number; duplicates: number;
    skipped: number; failure: string | null; errors: { row: number | null; message: string }[]; by: string; at: string;
};

export default function Imports({ imports }: { imports: Import[] }) {
    const working = imports.some((i) => ['queued', 'reading', 'matching'].includes(i.status));
    const { start, stop } = usePoll(700, { only: ['imports'] }, { autoStart: false });
    useEffect(() => { working ? start() : stop(); return stop; }, [working]);

    return (
        <>
            <Head title="Upload" />
            <div className="heading"><h1>Upload</h1></div>
            <p className="lead">Start with invoices, then the bank statement. You can upload the same file again, and rows already here are skipped.</p>
            <div className="uploads">
                <Upload kind="invoice" title="Invoice list" columns="Invoice No, Customer, Date, Amount" />
                <Upload kind="bank" title="Bank statement" columns="Date, Description, Credit" />
            </div>

            {imports.length > 0 && <h2 className="sub">Recent files</h2>}
            <ul className="imports">
                <AnimatePresence initial={false}>
                    {imports.map((i) => (
                        <motion.li key={i.id} initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: 'auto' }}>
                            <div className="import">
                                <span className={`badge ${i.status}`}><Icon name={i.status === 'done' ? 'check' : i.status === 'failed' ? 'close' : 'file'} size={20} /></span>
                                <div>
                                    <b>{i.filename}</b>
                                    <small>{i.kind === 'bank' ? 'Bank statement' : 'Invoices'}, {i.by}, {i.at}</small>
                                    {i.status === 'done' && <p>{plural(i.added, 'new row')}{i.duplicates > 0 && `, ${i.duplicates} already here`}{i.skipped > 0 && `, ${i.skipped} money out skipped`}</p>}
                                    {i.status === 'failed' && <p className="problem">{i.failure}</p>}
                                    {!['done', 'failed'].includes(i.status) && (
                                        <div className="progress" role="progressbar" aria-valuenow={i.progress} aria-valuemin={0} aria-valuemax={100} aria-label={i.filename}>
                                            <span>{{ queued: 'Waiting in line', reading: 'Reading the file', matching: 'Finding matches' }[i.status]}</span>
                                            <div className="meter"><i style={{ width: `${Math.max(4, i.progress)}%` }} /></div>
                                        </div>
                                    )}
                                    {i.errors.length > 0 && (
                                        <details>
                                            <summary>{plural(i.errors.length, 'row')} not added</summary>
                                            <ul>{i.errors.map((e, n) => <li key={n}>{e.row && `Row ${e.row}: `}{e.message}</li>)}</ul>
                                        </details>
                                    )}
                                </div>
                            </div>
                        </motion.li>
                    ))}
                </AnimatePresence>
            </ul>
        </>
    );
}

function Upload({ kind, title, columns }: { kind: 'bank' | 'invoice'; title: string; columns: string }) {
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    const form = useForm<{ kind: string; file: File | null }>({ kind, file: null });
    const choose = (file?: File) => { if (file) { form.clearErrors(); form.setData('file', file); } };

    return (
        <form
            className={`upload ${over ? 'over' : ''}`}
            onDragOver={(e) => { e.preventDefault(); setOver(true); }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => { e.preventDefault(); setOver(false); choose(e.dataTransfer.files[0]); }}
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/upload', { preserveScroll: true, onSuccess: () => { form.setData('file', null); if (input.current) input.current.value = ''; } });
            }}
        >
            <span className="badge"><Icon name={kind === 'bank' ? 'upload' : 'file'} /></span>
            <h2>{title}</h2>
            <p>{columns}</p>
            <label className="button pick">
                <span>{form.data.file?.name ?? 'Choose a CSV file'}</span>
                <input ref={input} type="file" accept=".csv,text/csv" onChange={(e) => choose(e.target.files?.[0])} />
            </label>
            {form.errors.file && <p className="problem" role="alert">{form.errors.file}</p>}
            <button className="primary" disabled={!form.data.file || form.processing}>Upload</button>
        </form>
    );
}
