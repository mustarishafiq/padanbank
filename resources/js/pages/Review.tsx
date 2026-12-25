import { Head, Link, router, usePoll } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { rm } from '../money';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import Pager from '../parts/Pager';
import PairItem from '../parts/PairItem';
import PairModal from '../parts/PairModal';
import { statuses, type Page, type Row, type Tab } from '../types';

type Props = { tab: Tab; counts: Record<Tab, { count: number; sen: number }>; working: boolean; rows: Page<Row> };

const order: Tab[] = ['hijau', 'kuning', 'merah', 'sah'];
const tabs = order.map((key) => statuses.find((s) => s.key === key)!);
const empty: Record<Tab, string> = {
    hijau: 'Tiada padanan pasti yang menunggu.',
    kuning: 'Tiada apa yang perlu disemak.',
    merah: 'Semua duit masuk ada calon invois.',
    sah: 'Belum ada padanan yang disahkan.',
};

export default function Review({ tab, counts, working, rows }: Props) {
    const [open, setOpen] = useState<Row | null>(null);
    const [bulk, setBulk] = useState(false);
    const [busy, setBusy] = useState(false);
    const total = order.reduce((sum, key) => sum + counts[key].count, 0);

    // Orang lain mungkin sedang menyemak senarai yang sama, dan enjin berjalan di belakang tabir.
    const { start, stop } = usePoll(working ? 1500 : 5000, { only: ['counts', 'rows', 'working'] }, { autoStart: false });
    useEffect(() => { start(); return stop; }, [working]);

    return (
        <>
            <Head title="Semakan" />
            <div className="heading">
                <h1>Semakan</h1>
                <a href="/export" className="button"><Icon name="download" size={20} />Excel</a>
            </div>

            <div className="done" role="img" aria-label={`${counts.sah.count} daripada ${total} bayaran dah disahkan`}>
                {(['sah', 'hijau', 'kuning', 'merah'] as Tab[]).map((key) => counts[key].count > 0 && <i key={key} className={key} style={{ flexGrow: counts[key].count }} />)}
            </div>

            <nav className="tabs" aria-label="Status padanan">
                {tabs.map(({ key, label }) => (
                    <Link key={key} href={`/semakan?tab=${key}`} preserveScroll preserveState className={key} aria-current={tab === key ? 'page' : undefined}>
                        {tab === key && <motion.span layoutId="tab" className="here" transition={{ type: 'spring', stiffness: 420, damping: 36 }} />}
                        <b>{counts[key].count}</b>
                        <span><i className="dot" />{label}</span>
                    </Link>
                ))}
            </nav>

            {tab === 'hijau' && counts.hijau.count > 0 && (
                <div className="bulk">
                    <p>Jumlah tepat, petunjuk kuat dan tiada calon lain yang hampir.</p>
                    <button className="primary" onClick={() => setBulk(true)}>Sahkan semua {counts.hijau.count}</button>
                </div>
            )}

            {rows.data.length === 0 ? <p className="none">{total === 0 ? 'Belum ada penyata bank. Muat naik fail untuk mula.' : empty[tab]}</p> : (
                <ul className="pairs" key={`${tab}-${rows.current_page}`}>
                    <AnimatePresence initial={false}>
                        {rows.data.map((row) => <PairItem key={row.id} row={row} onOpen={() => setOpen(row)} />)}
                    </AnimatePresence>
                </ul>
            )}
            <Pager page={rows} />

            {open && <PairModal row={open} onClose={() => setOpen(null)} />}
            {bulk && (
                <Modal
                    title={`Sahkan ${counts.hijau.count} padanan?`}
                    onClose={() => setBulk(false)}
                    footer={<button className="primary" disabled={busy} onClick={() => router.post('/padanan/sahkan-hijau', {}, { onStart: () => setBusy(true), onSuccess: () => setBulk(false), onFinish: () => setBusy(false) })}>Sahkan {counts.hijau.count} padanan</button>}
                >
                    <p className="big">{rm(counts.hijau.sen)}</p>
                    <p>Invois berkaitan akan ditanda dah dibayar, dan nama setiap pembayar akan diingati. Setiap satu masih boleh dibatalkan dalam tab Disahkan.</p>
                </Modal>
            )}
        </>
    );
}
