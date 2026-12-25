import { Link } from '@inertiajs/react';
import { useMemo } from 'react';
import CountUp from '../parts/CountUp';
import { rmShort } from '../money';
import { shown, type Status } from '../types';
import useSize from './useSize';

const LINES = 72;
const STEPS = 36;

type Props = { flow: Record<Status, { count: number; sen: number }> };

/** Bahagi garis ikut jumlah duit. Status yang ada duit sentiasa dapat sekurang-kurangnya satu garis. */
function share(flow: Props['flow'], statuses: ReturnType<typeof shown>) {
    const total = statuses.reduce((sum, s) => sum + flow[s.key].sen, 0);
    const counts = statuses.map(({ key }) => (flow[key].sen === 0 ? 0 : Math.max(1, Math.round((flow[key].sen / total) * LINES))));
    if (total > 0) counts[counts.indexOf(Math.max(...counts))] += LINES - counts.reduce((a, b) => a + b, 0);
    return counts;
}

/**
 * Duit masuk mengalir ke setiap status, dilukis sebagai berkas garis halus yang berpintal seperti ukiran pada wang kertas.
 * Bilangan garis = bahagian duit. Jumlah garis tetap 72, jadi bila data berubah setiap garis meluncur ke tempat baru.
 */
export default function Flow({ flow }: Props) {
    const [ref, { width, height }] = useSize<HTMLDivElement>();
    const down = width > 0 && innerWidth < 640; // telefon: label di bawah, jadi duit mengalir ke bawah

    const waiting = flow.tunggu.count > 0;
    const statuses = useMemo(() => shown(() => waiting), [waiting]);

    const lines = useMemo(() => {
        if (!width || !height) return [];
        const across = down ? width : height;
        const along = down ? height : width;
        const counts = share(flow, statuses);
        const slot = across / statuses.length;
        const out: { d: string; key: Status; first: boolean }[] = [];
        let n = 0;

        counts.forEach((count, s) => {
            const spread = Math.min(slot * 0.62, (count / LINES) * across * 0.7);
            for (let j = 0; j < count; j++, n++) {
                const t = count === 1 ? 0.5 : j / (count - 1);
                const from = across * (0.14 + 0.72 * (n / (LINES - 1)));
                const to = slot * (s + 0.5) + (t - 0.5) * spread;
                let d = '';
                for (let i = 0; i <= STEPS; i++) {
                    const u = i / STEPS;
                    const ease = u * u * (3 - 2 * u);
                    const twist = Math.sin(2 * Math.PI * (u * 1.25 + t)) * Math.sin(Math.PI * u) * (spread * 0.42 + 3);
                    const a = (from + (to - from) * ease + twist).toFixed(1);
                    const b = (u * along).toFixed(1);
                    d += `${i ? 'L' : 'M'}${down ? `${a} ${b}` : `${b} ${a}`}`;
                }
                out.push({ d, key: statuses[s].key, first: j === Math.floor(count / 2) || j === Math.floor(count / 5) });
            }
        });
        return out;
    }, [flow, statuses, width, height, down]);

    return (
        <div className="flow" style={{ '--n': statuses.length } as React.CSSProperties}>
            <div ref={ref} className="flow-art" aria-hidden="true">
                <svg width={width} height={height}>
                    {lines.map((l, i) => (
                        <path key={i} className={`thread ${l.key}`} pathLength={1} d={l.d} style={{ d: `path("${l.d}")`, animationDelay: `${i * 9}ms` } as React.CSSProperties} />
                    ))}
                    {lines.map((l, i) => l.first && (
                        <path key={`s${i}`} className={`spark ${l.key}`} pathLength={1} d={l.d} style={{ animationDelay: `${1.1 + ((i * 0.37) % 2.6)}s` }} />
                    ))}
                </svg>
            </div>
            <ul>
                {statuses.map(({ key, label }) => (
                    <li key={key}>
                        <Link href={key === 'tunggu' ? '/kelulusan' : `/semakan?tab=${key}`} className={key}>
                            <span className="label"><i className="dot" />{label}</span>
                            <strong><CountUp value={flow[key].sen} format={rmShort} /></strong>
                            <span className="count">{flow[key].count} bayaran</span>
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}
