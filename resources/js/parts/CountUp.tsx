import { animate, useReducedMotion } from 'motion/react';
import { useEffect, useRef } from 'react';

/** Nombor berlari dari nilai lama ke nilai baru. Pembaca skrin terus dapat nilai akhir. */
export default function CountUp({ value, format }: { value: number; format: (n: number) => string }) {
    const ref = useRef<HTMLSpanElement>(null);
    const from = useRef(0);
    const still = useReducedMotion();

    useEffect(() => {
        const show = (n: number) => { from.current = n; if (ref.current) ref.current.textContent = format(Math.round(n)); };
        if (still) { show(value); return; }
        const run = animate(from.current, value, { duration: 1.1, ease: [0.16, 1, 0.3, 1], onUpdate: show });
        return () => run.stop();
    }, [value, still]);

    return <><span ref={ref} aria-hidden="true">{format(0)}</span><span className="sr">{format(value)}</span></>;
}
