import { Head, Link, usePoll } from '@inertiajs/react';
import { AnimatePresence } from 'motion/react';
import { useState } from 'react';
import { plural, rm, rmWhole } from '../money';
import CountUp from '../parts/CountUp';
import Pager from '../parts/Pager';
import PairItem from '../parts/PairItem';
import PairModal from '../parts/PairModal';
import Rosette from '../parts/Rosette';
import type { Page, Row } from '../types';

type Props = { total: { count: number; sen: number }; approval_limit: number; rows: Page<Row> };

export default function Approvals({ total, approval_limit, rows }: Props) {
    const [open, setOpen] = useState<Row | null>(null);
    usePoll(5000, { only: ['total', 'rows', 'to_approve'] });

    return (
        <>
            <Head title="Approvals" />
            <section className="hero queue">
                <Rosette />
                <div className="hero-text">
                    <h1>Waiting for approval</h1>
                    <p className="figure"><CountUp value={total.sen} format={rmWhole} /></p>
                    <p>{total.count === 0 ? 'No payments are waiting.' : `${plural(total.count, 'payment')}.`} Every payment of {rm(approval_limit)} or more is confirmed by two people.</p>
                </div>
            </section>

            {rows.data.length === 0 ? (
                <div className="none">
                    <p>When someone confirms a large payment, it appears here for a second person.</p>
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
            {open && <PairModal row={open} onClose={() => setOpen(null)} />}
        </>
    );
}
