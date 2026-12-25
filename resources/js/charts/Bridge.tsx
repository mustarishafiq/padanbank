import { useMemo } from 'react';
import useSize from './useSize';

const LINES = 34;
const STEPS = 40;

/**
 * Data comes in from the left, meets at PadanBank, then goes out to the right. Same line style as the money flow on the Dashboard.
 * A side that is not connected yet stays faded and still.
 */
export default function Bridge({ inbound, outbound }: { inbound: boolean; outbound: boolean }) {
    const [ref, { width, height }] = useSize<HTMLDivElement>();
    const lines = useMemo(() => {
        if (!width || !height) return [];
        const half = width / 2;
        const knot = Math.min(20, height * 0.12);
        return [0, 1].flatMap((side) => Array.from({ length: LINES }, (_, j) => {
            const t = j / (LINES - 1) - 0.5;
            let d = '';
            for (let i = 0; i <= STEPS; i++) {
                const u = i / STEPS;
                const open = side ? u : 1 - u; // 1 at the edges, 0 in the middle
                const ease = open * open * (3 - 2 * open);
                const twist = Math.sin(Math.PI * (open * 2.4 + t * 2)) * Math.sin(Math.PI * open) * height * 0.13;
                d += `${i ? 'L' : 'M'}${(half * side + u * half).toFixed(1)} ${(height / 2 + t * (knot + (height * 0.88 - knot) * ease) + twist).toFixed(1)}`;
            }
            return { d, side, spark: j % 8 === 3 };
        }));
    }, [width, height]);

    return (
        <div ref={ref} className="bridge-art" aria-hidden="true">
            <svg width={width} height={height}>
                {lines.map((l, i) => <path key={i} className={`thread ${l.side ? 'review' : 'certain'} ${(l.side ? outbound : inbound) ? '' : 'idle'}`} pathLength={1} d={l.d} style={{ animationDelay: `${l.side * 500 + (i % LINES) * 10}ms` }} />)}
                {lines.map((l, i) => l.spark && (l.side ? outbound : inbound) && <path key={`s${i}`} className="spark" pathLength={1} d={l.d} style={{ animationDelay: `${l.side * 1.6 + (i % LINES) * 0.13 + 1.2}s` }} />)}
            </svg>
            <img src="/favicon.svg" alt="" width="56" height="56" />
        </div>
    );
}
