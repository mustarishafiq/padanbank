import { Head, Link, usePoll } from '@inertiajs/react';
import { AnimatePresence } from 'motion/react';
import { useState } from 'react';
import { rm, rmWhole } from '../money';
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
            <Head title="Kelulusan" />
            <section className="hero queue">
                <Rosette />
                <div className="hero-text">
                    <h1>Menunggu kelulusan</h1>
                    <p className="figure"><CountUp value={total.sen} format={rmWhole} /></p>
                    <p>{total.count === 0 ? 'Tiada bayaran yang menunggu.' : `${total.count} bayaran.`} Setiap bayaran {rm(approval_limit)} ke atas disahkan oleh dua orang.</p>
                </div>
            </section>

            {rows.data.length === 0 ? (
                <div className="none">
                    <p>Bila seseorang mengesahkan bayaran besar, ia akan muncul di sini untuk orang kedua.</p>
                    <Link href="/semakan?tab=hijau" className="button">Ke Semakan</Link>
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
