import { useState, type PointerEvent } from 'react';
import { day, rm, rmShort } from '../money';
import ChartCard from './ChartCard';
import Tip from './Tip';
import useSize, { ticks } from './useSize';

export type CollectionPoint = { date: string; billed: number; paid: number };

const TOP = 14, BOTTOM = 28, LEFT = 62, RIGHT = 10;
const time = (iso: string) => Date.parse(`${iso}T00:00:00Z`);

export default function Collection({ points }: { points: CollectionPoint[] }) {
    const [ref, { width, height: H }] = useSize<HTMLDivElement>();
    const [at, setAt] = useState<number | null>(null);
    const last = points[points.length - 1];
    const steps = ticks(last?.billed ?? 0);
    const start = points.length ? time(points[0].date) : 0;
    const span = Math.max(1, last ? time(last.date) - start : 1);
    const x = (iso: string) => LEFT + ((time(iso) - start) / span) * Math.max(0, width - LEFT - RIGHT);
    const y = (sen: number) => H - BOTTOM - (sen / steps[steps.length - 1]) * (H - TOP - BOTTOM);
    // Tangga, bukan garis condong: jumlah hanya berubah pada hari ada invois atau bayaran.
    const stairs = (key: 'billed' | 'paid') => points.map((p, i) => (i ? `H${x(p.date)}V${y(p[key])}` : `M${x(p.date)} ${y(p[key])}`)).join('');
    const back = [...points].reverse().map((p, i, all) => `${i ? '' : `L${x(p.date)} ${y(p.paid)}`}${all[i + 1] ? `V${y(all[i + 1].paid)}` : ''}${all[i + 1] ? `H${x(all[i + 1].date)}` : ''}`);
    const gap = points.length ? `${stairs('billed')}${back.join('')}Z` : '';
    const focus = at === null ? null : points[at];

    const find = (e: PointerEvent<SVGSVGElement>) => {
        const px = e.clientX - e.currentTarget.getBoundingClientRect().left;
        let best = 0;
        points.forEach((p, i) => { if (Math.abs(x(p.date) - px) < Math.abs(x(points[best].date) - px)) best = i; });
        setAt(best);
    };
    const marks = points.length ? [0, 1 / 3, 2 / 3, 1].map((f) => new Date(start + span * f).toISOString().slice(0, 10)) : [];

    return (
        <ChartCard
            className="wide"
            title="Kutipan invois"
            note="Jumlah terkumpul. Ruang antara dua garis ialah duit yang belum dikutip"
            head={['Tarikh', 'Dibilkan', 'Dah dibayar', 'Belum dikutip']}
            rows={points.map((p) => [day(p.date), rm(p.billed), rm(p.paid), rm(p.billed - p.paid)])}
            legend={<ul className="legend"><li className="billed"><i className="key" />Dibilkan</li><li className="sah"><i className="key" />Dah dibayar</li></ul>}
        >
            <div ref={ref} className="plot">
                <svg width={width} height={H} role="group" tabIndex={0} aria-label="Carta kutipan. Guna anak panah kiri dan kanan untuk baca setiap tarikh."
                    onPointerMove={find} onPointerDown={find} onPointerLeave={() => setAt(null)} onBlur={() => setAt(null)} onFocus={() => setAt((n) => n ?? points.length - 1)}
                    onKeyDown={(e) => {
                        const move = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
                        if (move) { e.preventDefault(); setAt((n) => Math.min(points.length - 1, Math.max(0, (n ?? points.length - 1) + move))); }
                    }}>
                    {steps.map((s) => (
                        <g key={s}>
                            <line className="grid" x1={LEFT} x2={width} y1={y(s)} y2={y(s)} />
                            <text className="tick" x={LEFT - 8} y={y(s) + 4} textAnchor="end">{rmShort(s)}</text>
                        </g>
                    ))}
                    {marks.map((m, i) => <text key={i} className="tick" x={x(m)} y={H - 8} textAnchor={i === 0 ? 'start' : i === marks.length - 1 ? 'end' : 'middle'}>{day(m)}</text>)}
                    {width > 0 && last && (
                        <>
                            <path className="gap" d={gap} />
                            <path className="stroke billed" pathLength={1} d={stairs('billed')} />
                            <path className="stroke sah" pathLength={1} d={stairs('paid')} />
                            {(['billed', 'paid'] as const).map((k) => <circle key={k} className={`end ${k === 'paid' ? 'sah' : k}`} r={5} cx={x((focus ?? last).date)} cy={y((focus ?? last)[k])} />)}
                            {focus && <line className="cross" x1={x(focus.date)} x2={x(focus.date)} y1={TOP} y2={H - BOTTOM} />}
                        </>
                    )}
                </svg>
                {focus && (
                    <Tip x={x(focus.date)} width={width}>
                        <span>{day(focus.date)}</span>
                        <strong>{rm(focus.billed - focus.paid)}</strong><span>belum dikutip</span>
                        <div className="billed"><i className="key" /><b>{rm(focus.billed)}</b> dibilkan</div>
                        <div className="sah"><i className="key" /><b>{rm(focus.paid)}</b> dibayar</div>
                    </Tip>
                )}
            </div>
        </ChartCard>
    );
}
