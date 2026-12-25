import { Head, Link, usePoll } from '@inertiajs/react';
import { AnimatePresence } from 'motion/react';
import { useState } from 'react';
import { plural, rm, rmWhole } from '../money';
import CountUp from '../parts/CountUp';
import Pager from '../parts/Pager';
import PairItem from '../parts/PairItem';
import PairModal from '../parts/PairModal';
import Rosette from '../parts/Rosette';
import SplitModal from '../parts/SplitModal';
import Steps from '../parts/Steps';
import type { Page, Row, Split } from '../types';

type Props = { total: { count: number; sen: number }; approval_limit: number; split_rule: boolean; split_count: number; splits: Split[]; rows: Page<Row> };

export default function Approvals({ total, approval_limit, split_rule, split_count, splits, rows }: Props) {
    const [open, setOpen] = useState<Row | null>(null);
    const [split, setSplit] = useState<Split | null>(null);
    usePoll(5000, { only: ['total', 'rows', 'split_count', 'splits', 'split_rule', 'to_approve', 'to_check'] });

    return (
        <>
            <Head title="Approvals" />
            <section className="hero queue">
                <Rosette />
                <div className="hero-text">
                    <h1>Waiting for approval</h1>
                    <p className="figure"><CountUp value={total.sen} format={rmWhole} /></p>
                    <p>{total.count === 0 ? 'No payments are waiting.' : `${plural(total.count, 'payment')}.`} Every payment of {rm(approval_limit)} or more{split_rule && ', and every part of a possible split payment,'} is confirmed by two people.</p>
                </div>
            </section>

            {splits.length > 0 && (
                <section>
                    <h2 className="sub">Possible split payments</h2>
                    <p className="lead">One payer, several payments under the limit, and a total above it. {split_rule ? 'Each part needs a second person, until a supervisor checks them all here.' : 'Often there is a good reason, so nothing is blocked.'}</p>
                    <ul className="splits">
                        {splits.map((s) => (
                            <li key={s.id}>
                                <button className="cover" onClick={() => setSplit(s)} aria-label={`Open the possible split payment from ${s.payer}, ${rm(s.total_sen)}`} />
                                <p className="title">{s.payer}</p>
                                <p className="big">{rm(s.total_sen)}</p>
                                <p className="meta">{plural(s.payments.length, 'payment')} in {plural(s.days, 'day')}</p>
                                <Steps split={s} />
                            </li>
                        ))}
                    </ul>
                    {split_count > splits.length && <p className="hint">Showing the {splits.length} largest of {split_count}.</p>}
                </section>
            )}

            {splits.length > 0 && rows.data.length > 0 && <h2 className="sub">{split_rule ? 'Requests' : 'Large payments'}</h2>}
            {rows.data.length === 0 ? (splits.length === 0 &&
                <div className="none">
                    <p>When someone confirms a payment that needs two people, it appears here for a second person.</p>
                    <Link href="/review?tab=certain" className="button">Go to Review</Link>
                </div>
            ) : (
                <ul className="pairs" key={rows.current_page}>
                    <AnimatePresence initial={false}>
                        {rows.data.map((row) => <PairItem key={row.id} row={row} onOpen={() => setOpen(row)} />)}
                    </AnimatePresence>
                </ul>
            )}
            <Pager page={rows} />
            {split && <SplitModal split={split} onClose={() => setSplit(null)} />}
            {open && <PairModal row={open} onClose={() => setOpen(null)} />}
        </>
    );
}
