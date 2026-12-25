import type { CSSProperties } from 'react';
import ChartCard from './ChartCard';

export type Outcome = { total: number; payable: number; auto_right: number; auto_wrong: number; review_right: number; review_wrong: number; none: number; added_right: number; added_wrong: number };
export type Way = 'combined' | 'rules' | 'relaxed' | 'trees' | 'logistic';

const ways: { key: Way; label: string; detail: string }[] = [
    { key: 'combined', label: 'Rules + model', detail: 'In use now' },
    { key: 'rules', label: 'Rules only', detail: '80 point limit' },
    { key: 'relaxed', label: 'Relaxed rules', detail: 'Limit set as low as possible' },
    { key: 'trees', label: 'Decision trees only', detail: 'Without rules' },
    { key: 'logistic', label: 'Logistic regression only', detail: 'Without rules' },
];

/** Stripes always mean wrong, so the meaning does not depend on colour. */
const parts = [
    { key: 'auto_right', label: 'Certain, and right', look: 'certain' },
    { key: 'auto_wrong', label: 'Certain, but wrong', look: 'unmatched wrong' },
    { key: 'review_right', label: 'To review, and right', look: 'review' },
    { key: 'review_wrong', label: 'To review, but wrong', look: 'review wrong' },
    { key: 'none', label: 'No suggestion', look: 'nothing' },
] as const;

const n = (value: number) => value.toLocaleString('en-MY');

/** Five ways, the same payments. Each bar is every test payment. */
export default function Compare({ results }: { results: Record<Way, Outcome> }) {
    return (
        <ChartCard
            className="full"
            title="Five ways, the same payments"
            note={`${n(results.rules.total)} test payments with known answers`}
            head={['Method', ...parts.map((p) => p.label)]}
            rows={ways.map((w) => [w.label, ...parts.map((p) => n(results[w.key][p.key]))])}
            legend={<ul className="legend">{parts.map((p) => <li key={p.key}><i className={`key ${p.look}`} />{p.label}</li>)}</ul>}
        >
            <ul className="compare">
                {ways.map((w, i) => {
                    const r = results[w.key];
                    return (
                        <li key={w.key} className={w.key === 'combined' ? 'used' : undefined}>
                            <p className="way"><b>{w.label}</b><small>{w.detail}</small></p>
                            <div className="split" aria-hidden="true" style={{ '--wait': `${i * 80}ms` } as CSSProperties}>
                                {parts.map((p) => <i key={p.key} className={p.look} title={`${p.label}: ${n(r[p.key])}`} style={{ flexGrow: r[p.key], minWidth: r[p.key] ? 2 : 0, marginLeft: r[p.key] || p.key === 'auto_right' ? undefined : 0 }} />)}
                            </div>
                            <p className={r.auto_wrong > 0 ? 'verdict bad' : 'verdict'}><b>{n(r.auto_wrong)}</b> certain but wrong</p>
                        </li>
                    );
                })}
            </ul>
        </ChartCard>
    );
}
