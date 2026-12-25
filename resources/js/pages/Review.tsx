import { Head, Link, router, usePoll } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { rm } from '../money';
import FilterBar, { reviewUrl } from '../parts/FilterBar';
import Icon from '../parts/Icon';
import Modal from '../parts/Modal';
import Pager from '../parts/Pager';
import PairItem from '../parts/PairItem';
import PairModal from '../parts/PairModal';
import Rosette from '../parts/Rosette';
import { statuses, type Filter, type Page, type Row, type Tab } from '../types';

type Props = { large: number; waiting: number; approval_limit: number; tab: Tab; filter: Filter; months: string[]; counts: Record<Tab, { count: number; sen: number }>; working: boolean; rows: Page<Row> };

const order = ['hijau', 'kuning', 'merah', 'sah'] as const;
const tabs: { key: Tab; label: string }[] = [...order.map((key) => ({ key, label: statuses.find((s) => s.key === key)!.label })), { key: 'asing', label: 'Diasingkan' }];
const empty: Record<Tab, string> = {
    hijau: 'Tiada padanan pasti yang menunggu.',
    kuning: 'Tiada apa yang perlu disemak.',
    merah: 'Semua duit masuk ada calon invois.',
    sah: 'Belum ada padanan yang disahkan.',
    asing: 'Belum ada bayaran yang diasingkan. Buka satu bayaran dan pilih "Bukan bayaran invois".',
};

export default function Review({ large, waiting, approval_limit, tab, filter, months, counts, working, rows }: Props) {
    const [open, setOpen] = useState<Row | null>(null);
    const [bulk, setBulk] = useState(false);
    const [busy, setBusy] = useState(false);
    const total = order.reduce((sum, key) => sum + counts[key].count, 0);

    const filtered = filter.q !== '' || filter.bulan !== '';

    // Orang lain mungkin sedang menyemak senarai yang sama, dan enjin berjalan di belakang tabir.
    const { start, stop } = usePoll(working ? 1500 : 5000, { only: ['counts', 'rows', 'working', 'large', 'waiting', 'to_approve'] }, { autoStart: false });
    useEffect(() => { start(); return stop; }, [working]);

    return (
        <>
            <Head title="Semakan" />
            <div className="heading">
                <h1>Semakan</h1>
                <a href="/export" className="button"><Icon name="download" size={20} />Excel</a>
            </div>

            <div className="done" role="img" aria-label={`${counts.sah.count} daripada ${total} bayaran dah disahkan`}>
                {(['sah', 'hijau', 'kuning', 'merah'] as const).map((key) => counts[key].count > 0 && <i key={key} className={key} style={{ flexGrow: counts[key].count }} />)}
            </div>

            {waiting > 0 && <Link href="/kelulusan" className="notice"><Icon name="wait" /><span>{waiting} bayaran besar menunggu kelulusan</span><Icon name="next" size={18} /></Link>}
            {months.length > 0 && <FilterBar tab={tab} filter={filter} months={months} />}

            <nav className="tabs" aria-label="Status padanan">
                {tabs.map(({ key, label }) => (
                    <Link key={key} href={reviewUrl(key, filter)} preserveScroll preserveState className={key} aria-current={tab === key ? 'page' : undefined}>
                        {tab === key && <motion.span layoutId="tab" className="here" transition={{ type: 'spring', stiffness: 420, damping: 36 }} />}
                        <b>{counts[key].count}</b>
                        <span><i className="dot" />{label}</span>
                    </Link>
                ))}
            </nav>

            {tab === 'hijau' && counts.hijau.count > 0 && (
                <div className="bulk">
                    <p>Jumlah tepat, petunjuk kuat dan tiada calon lain yang hampir.</p>
                    <button className="primary" onClick={() => setBulk(true)}>Sahkan {filtered ? '' : 'semua '}{counts.hijau.count}</button>
                </div>
            )}

            {rows.data.length === 0 ? (
                <div className="none">
                    <Rosette />
                    <p>{months.length === 0 ? 'Belum ada penyata bank.' : filtered ? 'Tiada bayaran di sini yang sepadan dengan tapisan.' : empty[tab]}</p>
                    {months.length === 0 && <Link href="/muat-naik" className="button primary">Muat naik fail</Link>}
                    {filtered && <Link href={reviewUrl(tab, { ...filter, q: '', bulan: '' })} preserveState className="button">Buang tapisan</Link>}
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
                    title={`Sahkan ${counts.hijau.count} padanan?`}
                    onClose={() => setBulk(false)}
                    footer={<button className="primary" disabled={busy} onClick={() => router.post('/padanan/sahkan-hijau', { q: filter.q, bulan: filter.bulan }, { onStart: () => setBusy(true), onSuccess: () => setBulk(false), onFinish: () => setBusy(false) })}>Sahkan {counts.hijau.count} padanan</button>}
                >
                    <p className="big">{rm(counts.hijau.sen)}</p>
                    {filtered && <p className="callout">Hanya {counts.hijau.count} yang sepadan dengan tapisan semasa.</p>}
                    {large > 0 && <p className="callout">{large} daripadanya {rm(approval_limit)} ke atas, jadi akan dihantar untuk kelulusan.</p>}
                    <p>Invois berkaitan akan ditanda dah dibayar, dan nama setiap pembayar akan diingati. Setiap satu masih boleh dibatalkan dalam tab Disahkan.</p>
                </Modal>
            )}
        </>
    );
}
