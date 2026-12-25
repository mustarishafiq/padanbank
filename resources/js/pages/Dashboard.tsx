import { Head, Link, usePage, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import Bars from '../charts/Bars';
import Collection, { type CollectionPoint } from '../charts/Collection';
import Flow from '../charts/Flow';
import Incoming, { type IncomingData } from '../charts/Incoming';
import { day, month as monthName, plural, rm, rmWhole } from '../money';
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
    const { to_approve, to_check } = usePage<Shared>().props;

    if (months.length === 0) {
        return (
            <section className="hero welcome">
                <Head title="Dashboard" />
                <Rosette />
                <div className="hero-text">
                    <h1>{working ? 'Processing your files' : 'Start with two files'}</h1>
                    <p>{working ? 'The dashboard appears here as soon as they are ready.' : 'Upload your invoice list and bank statement. PadanBank finds out who has paid.'}</p>
                    <Link href="/upload" className="button gold">Upload files</Link>
                </div>
            </section>
        );
    }

    const total = statuses.reduce((sum, s) => sum + flow[s.key].sen, 0);
    const rate = invoices.billed ? Math.round((invoices.paid / invoices.billed) * 100) : 0;
    const next: [string, string] | null = to_approve ? ['/approvals', `Review ${plural(to_approve, 'request')}`] : to_check ? ['/approvals', `Check ${plural(to_check, 'split payment')}`] : flow.certain.count ? ['/review?tab=certain', `Confirm ${flow.certain.count} certain`] : flow.review.count ? ['/review?tab=review', `Review ${plural(flow.review.count, 'payment')}`] : null;

    return (
        <>
            <Head title="Dashboard" />
            {months.length > 1 && (
                <nav className="chips" aria-label="Period">
                    <Link href="/" preserveScroll preserveState aria-current={month === null ? 'true' : undefined}>All</Link>
                    {months.map((m) => <Link key={m} href={`/?month=${m}`} preserveScroll preserveState aria-current={month === m ? 'true' : undefined}>{monthName(m)}</Link>)}
                </nav>
            )}

            <section className="hero">
                <div className="hero-text">
                    <h1>Money in</h1>
                    <p className="figure"><CountUp value={total} format={rmWhole} /></p>
                    <p>{total === 0 ? 'No payments in this period.' : flow.confirmed.sen === total ? 'Everything is confirmed.' : `${rm(total - flow.confirmed.sen)} still needs a decision.`}</p>
                    {next && <Link href={next[0]} className="button gold">{next[1]}</Link>}
                </div>
                <Flow flow={flow} />
            </section>

            <dl className="stats">
                <div>
                    <dt>Invoices collected</dt>
                    <dd><CountUp value={rate} format={(n) => `${n}%`} /></dd>
                    <div className="meter"><i style={{ width: `${rate}%` }} /></div>
                </div>
                <div>
                    <dt>Not collected</dt>
                    <dd><CountUp value={invoices.balance} format={rmWhole} /></dd>
                    <p>{plural(invoices.open, 'open invoice')}</p>
                </div>
                <div>
                    <dt>Average time to pay</dt>
                    <dd>{invoices.days_to_pay === null ? 'None yet' : <CountUp value={invoices.days_to_pay} format={(n) => `${plural(n, 'day')}`} />}</dd>
                    <p>{invoices.days_to_pay === null ? 'Confirm a match to start counting' : 'From invoice date to payment'}</p>
                </div>
                <div>
                    <dt>Not for an invoice</dt>
                    <dd><CountUp value={aside.sen} format={rmWhole} /></dd>
                    <p>{aside.count === 0 ? 'Nothing set aside' : <Link href="/review?tab=aside">{aside.count} set aside</Link>}</p>
                </div>
            </dl>

            <div className="charts">
                <Incoming data={incoming} />
                <Bars title="Age of unpaid invoices" note={aging.as_of ? `As of ${day(aging.as_of)}, the last date in the data` : ''} name="Age" bars={aging.buckets.map((b, i) => ({ ...b, shade: i + 1 }))} />
                <Collection points={collection} />
                <Bars title="Highest balances" note="Customers who owe the most" name="Customer" bars={debtors.map((d) => ({ label: d.customer, sen: d.sen, detail: plural(d.count, 'invoice') }))} />
            </div>

            <a href="/export" className="button wide-button"><Icon name="download" size={20} />Download Excel</a>
        </>
    );
}
