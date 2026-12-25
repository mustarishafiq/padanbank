import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { month as monthName } from '../money';
import type { Filter, Tab } from '../types';
import Icon from './Icon';

/** Alamat Semakan dengan tapisan semasa. Nilai lalai tak dimasukkan supaya pautan kekal pendek. */
export const reviewUrl = (tab: Tab, filter: Filter) => {
    const query = new URLSearchParams({ tab });
    if (filter.q) query.set('q', filter.q);
    if (filter.bulan) query.set('bulan', filter.bulan);
    if (filter.susun === 'jumlah') query.set('susun', 'jumlah');
    return `/semakan?${query}`;
};

export default function FilterBar({ tab, filter, months }: { tab: Tab; filter: Filter; months: string[] }) {
    const [text, setText] = useState(filter.q);
    const sent = useRef(filter.q);
    const go = (change: Partial<Filter>) => router.get(reviewUrl(tab, { ...filter, q: text.trim(), ...change }), {}, { preserveState: true, preserveScroll: true, replace: true });

    // Tapisan dibersihkan dari tempat lain, contohnya butang dalam senarai kosong.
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
                <span className="sr">Cari bayaran</span>
                <Icon name="search" size={20} />
                <input type="search" enterKeyHint="search" maxLength={100} placeholder="Nama, invois atau jumlah" value={text} onChange={(e) => setText(e.target.value)} />
                {text && <button type="button" className="icon" aria-label="Kosongkan carian" onClick={() => setText('')}><Icon name="close" size={18} /></button>}
            </label>
            <label className="select">
                <span className="sr">Bulan</span>
                <select value={filter.bulan} onChange={(e) => go({ bulan: e.target.value })}>
                    <option value="">Semua bulan</option>
                    {months.map((m) => <option key={m} value={m}>{monthName(m)}</option>)}
                </select>
                <Icon name="down" size={18} />
            </label>
            <label className="select">
                <span className="sr">Susunan</span>
                <select value={filter.susun} onChange={(e) => go({ susun: e.target.value as Filter['susun'] })}>
                    <option value="tarikh">Ikut tarikh</option>
                    <option value="jumlah">Ikut jumlah</option>
                </select>
                <Icon name="down" size={18} />
            </label>
        </div>
    );
}
