import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { month as monthName } from '../money';
import type { Filter, Tab } from '../types';
import Icon from './Icon';

/** The Review address with the current filter. Default values are left out to keep links short. */
export const reviewUrl = (tab: Tab, filter: Filter) => {
    const query = new URLSearchParams({ tab });
    if (filter.q) query.set('q', filter.q);
    if (filter.month) query.set('month', filter.month);
    if (filter.sort === 'amount') query.set('sort', 'amount');
    return `/review?${query}`;
};

export default function FilterBar({ tab, filter, months }: { tab: Tab; filter: Filter; months: string[] }) {
    const [text, setText] = useState(filter.q);
    const sent = useRef(filter.q);
    const go = (change: Partial<Filter>) => router.get(reviewUrl(tab, { ...filter, q: text.trim(), ...change }), {}, { preserveState: true, preserveScroll: true, replace: true });

    // The filter was cleared elsewhere, for example by the button in an empty list.
    useEffect(() => {
        if (filter.q !== sent.current) { sent.current = filter.q; setText(filter.q); }
    }, [filter.q]);

    useEffect(() => {
        const q = text.trim();
        if (q === sent.current) return;
        const timer = setTimeout(() => { sent.current = q; go({ q }); }, 300);
        return () => clearTimeout(timer);
    }, [text]);

    return (
        <div className="filters" role="search">
            <label className="search">
                <span className="sr">Search payments</span>
                <Icon name="search" size={20} />
                <input type="search" enterKeyHint="search" maxLength={100} placeholder="Name, invoice or amount" value={text} onChange={(e) => setText(e.target.value)} />
                {text && <button type="button" className="icon" aria-label="Clear search" onClick={() => setText('')}><Icon name="close" size={18} /></button>}
            </label>
            <label className="select">
                <span className="sr">Month</span>
                <select value={filter.month} onChange={(e) => go({ month: e.target.value })}>
                    <option value="">All months</option>
                    {months.map((m) => <option key={m} value={m}>{monthName(m)}</option>)}
                </select>
                <Icon name="down" size={18} />
            </label>
            <label className="select">
                <span className="sr">Sort</span>
                <select value={filter.sort} onChange={(e) => go({ sort: e.target.value as Filter['sort'] })}>
                    <option value="date">By date</option>
                    <option value="amount">By amount</option>
                </select>
                <Icon name="down" size={18} />
            </label>
        </div>
    );
}
