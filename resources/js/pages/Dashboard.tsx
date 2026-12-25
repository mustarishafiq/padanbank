import { Head, Link, usePage, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import Bars from '../charts/Bars';
import Collection, { type CollectionPoint } from '../charts/Collection';
import Flow from '../charts/Flow';
import Incoming, { type IncomingData } from '../charts/Incoming';
import { day, month as monthName, rm, rmWhole } from '../money';
import CountUp from '../parts/CountUp';
import Icon from '../parts/Icon';
import Rosette from '../parts/Rosette';
import { statuses, type Shared, type Status } from '../types';

type Props = {
    months: string[];
    month: string | null;
    working: boolean;
    flow: Record<Status, { count: number; sen: number }>;
    incoming: IncomingData;
    collection: CollectionPoint[];
    aging: { as_of: string | null; buckets: { label: string; sen: number }[] };
    aside: { count: number; sen: number };
    debtors: { customer: string; sen: number; count: number }[];
    invoices: { billed: number; paid: number; balance: number; open: number; days_to_pay: number | null };
};

export default function Dashboard({ months, month, working, flow, incoming, collection, aging, debtors, invoices, aside }: Props) {
    const { start, stop } = usePoll(working ? 1500 : 10000, { except: ['months', 'month', 'flash'] }, { autoStart: false });
    useEffect(() => { start(); return stop; }, [working]);
    const { to_approve } = usePage<Shared>().props;

    if (months.length === 0) {
        return (
            <section className="hero welcome">
                <Head title="Ringkasan" />
                <Rosette />
                <div className="hero-text">
                    <h1>{working ? 'Fail sedang diproses' : 'Mula dengan dua fail'}</h1>
                    <p>{working ? 'Ringkasan akan muncul di sini sebaik sahaja siap.' : 'Muat naik senarai invois dan penyata bank. PadanBank akan cari siapa yang dah bayar.'}</p>
                    <Link href="/muat-naik" className="button gold">Muat naik fail</Link>
                </div>
            </section>
        );
    }

    const total = statuses.reduce((sum, s) => sum + flow[s.key].sen, 0);
    const rate = invoices.billed ? Math.round((invoices.paid / invoices.billed) * 100) : 0;
    const next: [string, string] | null = to_approve ? ['/kelulusan', `Semak ${to_approve} permohonan`] : flow.hijau.count ? ['/semakan?tab=hijau', `Sahkan ${flow.hijau.count} yang pasti`] : flow.kuning.count ? ['/semakan?tab=kuning', `Semak ${flow.kuning.count} bayaran`] : null;

    return (
        <>
            <Head title="Ringkasan" />
            {months.length > 1 && (
                <nav className="chips" aria-label="Tempoh">
                    <Link href="/" preserveScroll preserveState aria-current={month === null ? 'true' : undefined}>Semua</Link>
                    {months.map((m) => <Link key={m} href={`/?bulan=${m}`} preserveScroll preserveState aria-current={month === m ? 'true' : undefined}>{monthName(m)}</Link>)}
                </nav>
            )}

            <section className="hero">
                <div className="hero-text">
                    <h1>Duit masuk</h1>
                    <p className="figure"><CountUp value={total} format={rmWhole} /></p>
                    <p>{total === 0 ? 'Tiada bayaran dalam tempoh ini.' : flow.sah.sen === total ? 'Semuanya dah disahkan.' : `${rm(total - flow.sah.sen)} masih menunggu keputusan.`}</p>
                    {next && <Link href={next[0]} className="button gold">{next[1]}</Link>}
                </div>
                <Flow flow={flow} />
            </section>

            <dl className="stats">
                <div>
                    <dt>Invois dah dikutip</dt>
                    <dd><CountUp value={rate} format={(n) => `${n}%`} /></dd>
                    <div className="meter"><i style={{ width: `${rate}%` }} /></div>
                </div>
                <div>
                    <dt>Belum dikutip</dt>
                    <dd><CountUp value={invoices.balance} format={rmWhole} /></dd>
                    <p>{invoices.open} invois masih terbuka</p>
                </div>
                <div>
                    <dt>Purata masa bayar</dt>
                    <dd>{invoices.days_to_pay === null ? 'Belum ada' : <CountUp value={invoices.days_to_pay} format={(n) => `${n} hari`} />}</dd>
                    <p>{invoices.days_to_pay === null ? 'Sahkan padanan untuk mula mengira' : 'Dari tarikh invois hingga bayaran'}</p>
                </div>
                <div>
                    <dt>Bukan bayaran invois</dt>
                    <dd><CountUp value={aside.sen} format={rmWhole} /></dd>
                    <p>{aside.count === 0 ? 'Tiada yang diasingkan' : <Link href="/semakan?tab=asing">{aside.count} diasingkan</Link>}</p>
                </div>
            </dl>

            <div className="charts">
                <Incoming data={incoming} />
                <Bars title="Umur baki invois" note={aging.as_of ? `Setakat ${day(aging.as_of)}, tarikh terakhir dalam data` : ''} name="Umur" bars={aging.buckets.map((b, i) => ({ ...b, shade: i + 1 }))} />
                <Collection points={collection} />
                <Bars title="Baki tertinggi" note="Pelanggan yang paling banyak belum bayar" name="Pelanggan" bars={debtors.map((d) => ({ label: d.customer, sen: d.sen, detail: `${d.count} invois` }))} />
            </div>

            <a href="/export" className="button wide-button"><Icon name="download" size={20} />Muat turun Excel</a>
        </>
    );
}
