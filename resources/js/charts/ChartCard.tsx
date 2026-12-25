import { useInView } from 'motion/react';
import { useRef, useState, type ReactNode } from 'react';

type Props = { title: string; note: string; className?: string; head: string[]; rows: (string | number)[][]; legend?: ReactNode; children: ReactNode };

/** Setiap carta ada jadual di belakangnya, supaya tiada nilai yang hanya boleh dibaca dengan hover. */
export default function ChartCard({ title, note, className = '', head, rows, legend, children }: Props) {
    const [table, setTable] = useState(false);
    const ref = useRef<HTMLElement>(null);
    const seen = useInView(ref, { once: true, amount: 0.25 });

    return (
        <section ref={ref} className={`card ${className} ${seen ? 'seen' : ''}`}>
            <header>
                <div><h2>{title}</h2><p>{note}</p></div>
                {rows.length > 0 && <button className="text" aria-pressed={table} onClick={() => setTable(!table)}>{table ? 'Carta' : 'Jadual'}</button>}
            </header>
            {rows.length === 0 ? <p className="none">Tiada data untuk tempoh ini.</p> : table ? (
                <div className="scroll">
                    <table>
                        <thead><tr>{head.map((h) => <th key={h}>{h}</th>)}</tr></thead>
                        <tbody>{rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j}>{c}</td>)}</tr>)}</tbody>
                    </table>
                </div>
            ) : <>{legend}{children}</>}
        </section>
    );
}
