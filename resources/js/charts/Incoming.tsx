import { useState } from 'react';
import { day, month, rm, rmShort } from '../money';
import { shown, type Status } from '../types';
import ChartCard from './ChartCard';
import Tip from './Tip';
import useSize, { ticks } from './useSize';

export type IncomingData = { unit: 'week' | 'month'; rows: ({ start: string } & Record<Status, number>)[] };

const TOP = 14, BOTTOM = 28, LEFT = 62;

export default function Incoming({ data }: { data: IncomingData }) {
    const [ref, { width, height: H }] = useSize<HTMLDivElement>();
    const [at, setAt] = useState<number | null>(null);
    const name = (start: string) => (data.unit === 'week' ? day(start) : month(start));
    const statuses = shown((key) => data.rows.some((r) => r[key] > 0));
    const total = (r: IncomingData['rows'][number]) => statuses.reduce((sum, s) => sum + r[s.key], 0);
    const steps = ticks(Math.max(0, ...data.rows.map(total)));
    const y = (sen: number) => H - BOTTOM - (sen / steps[steps.length - 1]) * (H - TOP - BOTTOM);
    const band = (width - LEFT) / Math.max(1, data.rows.length);
    const bar = Math.min(24, band * 0.62);
    const every = Math.ceil(52 / Math.max(1, band)); // label tarikh tak bertindih
    const focus = at === null ? null : data.rows[at];

    return (
        <ChartCard
            className="wide"
            title="Duit masuk"
            note={data.unit === 'week' ? 'Setiap minggu, ikut status semasa' : 'Setiap bulan, ikut status semasa'}
            head={[data.unit === 'week' ? 'Minggu bermula' : 'Bulan', ...statuses.map((s) => s.label), 'Jumlah']}
            rows={data.rows.map((r) => [name(r.start), ...statuses.map((s) => rm(r[s.key])), rm(total(r))])}
            legend={<ul className="legend">{statuses.map((s) => <li key={s.key} className={s.key}><i className="dot" />{s.label}</li>)}</ul>}
        >
            <div ref={ref} className="plot" onPointerLeave={() => setAt(null)}>
                <svg width={width} height={H} role="group" aria-label="Carta duit masuk">
                    {steps.map((s) => (
                        <g key={s}>
                            <line className="grid" x1={LEFT} x2={width} y1={y(s)} y2={y(s)} />
                            <text className="tick" x={LEFT - 8} y={y(s) + 4} textAnchor="end">{rmShort(s)}</text>
                        </g>
                    ))}
                    {width > 0 && data.rows.map((r, i) => {
                        const x = LEFT + band * (i + 0.5);
                        const parts = statuses.filter((s) => r[s.key] > 0);
                        let base = 0;
                        return (
                            <g key={r.start} tabIndex={0} role="img" aria-label={`${name(r.start)}: ${rm(total(r))}`} className={`column ${at !== null && at !== i ? 'dim' : ''}`}
                                onPointerEnter={() => setAt(i)} onPointerDown={() => setAt(i)} onFocus={() => setAt(i)} onBlur={() => setAt(null)}>
                                <rect x={x - band / 2} y={0} width={band} height={H} fill="transparent" />
                                <g className="grow" style={{ transformOrigin: `0 ${y(0)}px`, transitionDelay: `${i * 45}ms` }}>
                                    {parts.map((s, n) => {
                                        const bottom = y(base) - (n ? 2 : 0); // jarak 2px antara warna
                                        base += r[s.key];
                                        const top = Math.min(y(base), bottom - 1);
                                        const round = n === parts.length - 1 ? Math.min(4, bottom - top) : 0;
                                        return <path key={s.key} className={`fill ${s.key}`} d={`M${x - bar / 2} ${bottom}V${top + round}q0 ${-round} ${round} ${-round}h${bar - round * 2}q${round} 0 ${round} ${round}V${bottom}Z`} />;
                                    })}
                                </g>
                                {i % every === 0 && <text className="tick" x={x + 24 > width ? width : x} y={H - 8} textAnchor={x + 24 > width ? 'end' : 'middle'}>{data.unit === 'week' ? name(r.start) : name(r.start).slice(0, 3)}</text>}
                            </g>
                        );
                    })}
                </svg>
                {focus && at !== null && (
                    <Tip x={LEFT + band * (at + 0.5)} width={width}>
                        <span>{data.unit === 'week' ? `Minggu ${name(focus.start)}` : name(focus.start)}</span>
                        <strong>{rm(total(focus))}</strong>
                        {statuses.filter((s) => focus[s.key] > 0).map((s) => <div key={s.key} className={s.key}><i className="key" /><b>{rm(focus[s.key])}</b> {s.label}</div>)}
                    </Tip>
                )}
            </div>
        </ChartCard>
    );
}
