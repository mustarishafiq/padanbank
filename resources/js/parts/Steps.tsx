import { day, rm, rmShort } from '../money';
import type { Split } from '../types';

const iso = (dmy: string) => dmy.split('/').reverse().join('-');

/** Each payment stands on the ones before it, so the eye sees where the total passes the approval limit. */
export default function Steps({ split }: { split: Split }) {
    const top = Math.max(split.total_sen, split.limit_sen) * 1.04;
    const share = (sen: number) => `${(sen / top) * 100}%`;
    const days = split.payments.length <= 4 ? split.payments : [split.payments[0], split.payments.at(-1)!];
    let below = 0;

    return (
        <div className="climb" role="img" aria-label={`${split.payments.length} payments add up to ${rm(split.total_sen)}. The approval limit is ${rm(split.limit_sen)}.`}>
            <p className="climb-key"><i />Limit {rmShort(split.limit_sen)}</p>
            <div className="climb-plot">
                {split.payments.map((p, i) => {
                    const from = below;
                    below += p.amount_sen;
                    // The part of this payment above the limit.
                    const over = Math.min(p.amount_sen, Math.max(0, below - split.limit_sen));
                    return (
                        <div key={p.id}>
                            <i style={{ bottom: share(from), height: share(p.amount_sen), animationDelay: `${150 + i * 130}ms`, background: `linear-gradient(to top, var(--petrol) ${100 - (over / p.amount_sen) * 100}%, var(--unmatched) 0)` }} />
                        </div>
                    );
                })}
                <span className="climb-limit" style={{ bottom: share(split.limit_sen) }} />
            </div>
            <div className={days.length === split.payments.length ? 'climb-days' : 'climb-days ends'}>{days.map((p) => <small key={p.id}>{day(iso(p.date))}</small>)}</div>
        </div>
    );
}
