import { rm, rmShort } from '../money';
import ChartCard from './ChartCard';

type Bar = { label: string; sen: number; detail?: string; shade?: number };

/** Horizontal bars with the value at the end. Exact values are in the table. */
export default function Bars({ title, note, name, bars }: { title: string; note: string; name: string; bars: Bar[] }) {
    const max = Math.max(1, ...bars.map((b) => b.sen));
    return (
        <ChartCard title={title} note={note} head={[name, 'Balance']} rows={bars.some((b) => b.sen > 0) ? bars.map((b) => [b.label, rm(b.sen)]) : []}>
            <ul className="bars">
                {bars.map((b, i) => (
                    <li key={b.label} title={`${b.label}: ${rm(b.sen)}`}>
                        <span className="bar-name">{b.label}{b.detail && <small>{b.detail}</small>}</span>
                        <span className="bar-line">
                            <span className={`bar shade${b.shade ?? 3}`} style={{ width: `calc((100% - 5rem) * ${b.sen / max})`, marginRight: b.sen ? 0 : '-0.5rem', transitionDelay: `${i * 70}ms` }} />
                            <b>{rmShort(b.sen)}</b>
                        </span>
                    </li>
                ))}
            </ul>
        </ChartCard>
    );
}
