import type { CSSProperties } from 'react';
import ChartCard from './ChartCard';

export type Outcome = { total: number; payable: number; auto_right: number; auto_wrong: number; review_right: number; review_wrong: number; none: number; added_right: number; added_wrong: number };
export type Way = 'gabungan' | 'peraturan' | 'longgar' | 'pokok' | 'logistik';

const ways: { key: Way; label: string; detail: string }[] = [
    { key: 'gabungan', label: 'Peraturan + model', detail: 'Dipakai sekarang' },
    { key: 'peraturan', label: 'Peraturan sahaja', detail: 'Had 80 markah' },
    { key: 'longgar', label: 'Peraturan longgar', detail: 'Had dilaras serendah mungkin' },
    { key: 'pokok', label: 'Pokok keputusan sahaja', detail: 'Tanpa peraturan' },
    { key: 'logistik', label: 'Regresi logistik sahaja', detail: 'Tanpa peraturan' },
];

/** Corak berjalur sentiasa bermaksud salah, jadi maknanya tak bergantung pada warna. */
const parts = [
    { key: 'auto_right', label: 'Pasti, dan betul', look: 'hijau' },
    { key: 'auto_wrong', label: 'Pasti, tapi salah', look: 'merah wrong' },
    { key: 'review_right', label: 'Perlu semak, dan betul', look: 'kuning' },
    { key: 'review_wrong', label: 'Perlu semak, tapi salah', look: 'kuning wrong' },
    { key: 'none', label: 'Tiada cadangan', look: 'nothing' },
] as const;

const n = (value: number) => value.toLocaleString('en-MY');

/** Lima cara, bayaran yang sama. Setiap bar ialah semua bayaran ujian. */
export default function Compare({ results }: { results: Record<Way, Outcome> }) {
    return (
        <ChartCard
            className="full"
            title="Lima cara, bayaran yang sama"
            note={`${n(results.peraturan.total)} bayaran ujian yang jawapannya diketahui`}
            head={['Cara', ...parts.map((p) => p.label)]}
            rows={ways.map((w) => [w.label, ...parts.map((p) => n(results[w.key][p.key]))])}
            legend={<ul className="legend">{parts.map((p) => <li key={p.key}><i className={`key ${p.look}`} />{p.label}</li>)}</ul>}
        >
            <ul className="compare">
                {ways.map((w, i) => {
                    const r = results[w.key];
                    return (
                        <li key={w.key} className={w.key === 'gabungan' ? 'used' : undefined}>
                            <p className="way"><b>{w.label}</b><small>{w.detail}</small></p>
                            <div className="split" aria-hidden="true" style={{ '--wait': `${i * 80}ms` } as CSSProperties}>
                                {parts.map((p) => <i key={p.key} className={p.look} title={`${p.label}: ${n(r[p.key])}`} style={{ flexGrow: r[p.key], minWidth: r[p.key] ? 2 : 0, marginLeft: r[p.key] || p.key === 'auto_right' ? undefined : 0 }} />)}
                            </div>
                            <p className={r.auto_wrong > 0 ? 'verdict bad' : 'verdict'}><b>{n(r.auto_wrong)}</b> salah tapi pasti</p>
                        </li>
                    );
                })}
            </ul>
        </ChartCard>
    );
}
