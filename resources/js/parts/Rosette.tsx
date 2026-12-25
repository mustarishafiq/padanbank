import { useMemo } from 'react';

/** A guilloche rosette, the spinning pattern often engraved on banknotes. */
export default function Rosette() {
    const paths = useMemo(() => Array.from({ length: 30 }, (_, i) => {
        const phase = (i / 30) * Math.PI * 2;
        let d = '';
        for (let s = 0; s <= 240; s++) {
            const a = (s / 240) * Math.PI * 2;
            const r = 128 + 46 * Math.sin(7 * a + phase) + 18 * Math.cos(14 * a - phase * 2);
            d += `${s ? 'L' : 'M'}${(200 + r * Math.cos(a)).toFixed(1)} ${(200 + r * Math.sin(a)).toFixed(1)}`;
        }
        return `${d}Z`;
    }), []);

    return (
        <svg className="rosette" viewBox="0 0 400 400" aria-hidden="true">
            {paths.map((d, i) => <path key={i} d={d} pathLength={1} className={['gold', 'mint', 'sky'][i % 3]} style={{ animationDelay: `${i * 35}ms` }} />)}
        </svg>
    );
}
