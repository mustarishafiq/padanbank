import { Head, Link, router, usePoll } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { plural, rm } from '../money';
import FilterBar, { reviewUrl } from '../parts/FilterBar';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import Pager from '../parts/Pager';
import PairItem from '../parts/PairItem';
import PairModal from '../parts/PairModal';
import Rosette from '../parts/Rosette';
import { glide } from '../parts/Shell';
import { statuses, type Filter, type Page, type Row, type Tab } from '../types';

type Props = { large: number; splits: number; in_split: number; split_rule: boolean; waiting: number; approval_limit: number; tab: Tab; filter: Filter; months: string[]; counts: Record<Tab, { count: number; sen: number }>; working: boolean; rows: Page<Row> };

const order = ['certain', 'review', 'unmatched', 'confirmed'] as const;
const tabs: { key: Tab; label: string }[] = [...order.map((key) => ({ key, label: statuses.find((s) => s.key === key)!.label })), { key: 'aside', label: 'Set aside' }];
const empty: Record<Tab, string> = {
    certain: 'No certain matches are waiting.',
    review: 'Nothing needs review.',
    unmatched: 'Every payment has a possible invoice.',
    confirmed: 'No matches confirmed yet.',
    aside: 'No payments set aside yet. Open a payment and choose "Not for an invoice".',
};

export default function Review({ large, splits, in_split, split_rule, waiting, approval_limit, tab, filter, months, counts, working, rows }: Props) {
    const [open, setOpen] = useState<Row | null>(null);
    const [bulk, setBulk] = useState(false);
    const [busy, setBusy] = useState(false);
    const total = order.reduce((sum, key) => sum + counts[key].count, 0);

    const filtered = filter.q !== '' || filter.month !== '';

    // Someone else may be reviewing the same list, and the engine runs in the background.
    const { start, stop } = usePoll(working ? 1500 : 5000, { only: ['counts', 'rows', 'working', 'large', 'waiting', 'splits', 'in_split', 'split_rule', 'to_approve', 'to_check'] }, { autoStart: false });
    useEffect(() => { start(); return stop; }, [working]);

    return (
        <>
            <Head title="Review" />
            <div className="heading">
                <h1>Review</h1>
                <a href="/export" className="button"><Icon name="download" size={20} />Excel</a>
            </div>

            <div className="done" role="img" aria-label={`${counts.confirmed.count} of ${total} payments confirmed`}>
                {(['confirmed', 'certain', 'review', 'unmatched'] as const).map((key) => counts[key].count > 0 && <i key={key} className={key} style={{ flexGrow: counts[key].count }} />)}
            </div>

            {waiting > 0 && <Link href="/approvals" className="notice"><Icon name="wait" /><span>{plural(waiting, 'payment')} waiting for approval</span><Icon name="next" size={18} /></Link>}
            {splits > 0 && <Link href="/approvals" className="notice warn"><Icon name="parts" /><span>{plural(splits, 'possible split payment')}</span><Icon name="next" size={18} /></Link>}
            {months.length > 0 && <FilterBar tab={tab} filter={filter} months={months} />}

            <nav className="tabs" aria-label="Match status">
                {tabs.map(({ key, label }) => (
                    <Link key={key} href={reviewUrl(key, filter)} preserveScroll preserveState className={key} aria-current={tab === key ? 'page' : undefined}>
                        {tab === key && <motion.span layoutId="tab" className="here" transition={glide} />}
                        <b>{counts[key].count}</b>
                        <span><i className="dot" />{label}</span>
                    </Link>
                ))}
            </nav>

            {tab === 'certain' && counts.certain.count > 0 && (
                <div className="bulk">
                    <p>Exact amount, strong clues and no close rival.</p>
                    <button className="primary" onClick={() => setBulk(true)}>Confirm {filtered ? '' : 'all '}{counts.certain.count}</button>
                </div>
            )}

            {rows.data.length === 0 ? (
                <div className="none">
                    <Rosette />
                    <p>{months.length === 0 ? 'No bank statement yet.' : filtered ? 'No payments here match the filter.' : empty[tab]}</p>
                    {months.length === 0 && <Link href="/upload" className="button primary">Upload files</Link>}
                    {filtered && <Link href={reviewUrl(tab, { ...filter, q: '', month: '' })} preserveState className="button">Clear filter</Link>}
                </div>
            ) : (
                <ul className="pairs" key={`${reviewUrl(tab, filter)}-${rows.current_page}`}>
                    <AnimatePresence initial={false}>
                        {rows.data.map((row) => <PairItem key={row.id} row={row} onOpen={() => setOpen(row)} />)}
                    </AnimatePresence>
                </ul>
            )}
            <Pager page={rows} />

            {open && <PairModal row={open} onClose={() => setOpen(null)} />}
            {bulk && (
                <Modal
                    title={`Confirm ${plural(counts.certain.count, 'match', 'matches')}?`}
                    onClose={() => setBulk(false)}
                    footer={<button className="primary" disabled={busy} onClick={() => router.post('/matches/confirm-all', { q: filter.q, month: filter.month }, { onStart: () => setBusy(true), onSuccess: () => setBulk(false), onFinish: () => setBusy(false) })}>Confirm {plural(counts.certain.count, 'match', 'matches')}</button>}
                >
                    <p className="big">{rm(counts.certain.sen)}</p>
                    {filtered && <p className="callout">Only the {counts.certain.count} in your current filter.</p>}
                    {large > 0 && <p className="callout">{large} of these {large === 1 ? 'is' : 'are'} {rm(approval_limit)} or more, so {large === 1 ? 'it goes' : 'they go'} for approval.</p>}
                    {in_split > 0 && <p className="callout">{in_split} of these {in_split === 1 ? 'is' : 'are'} part of a possible split payment{split_rule ? `, so ${in_split === 1 ? 'it goes' : 'they go'} for approval.` : '. The warning stays until a supervisor checks it.'}</p>}
                    <p>Their invoices are marked as paid, and each payer's name is remembered. You can still undo any of them in the Confirmed tab.</p>
                </Modal>
            )}
        </>
    );
}
