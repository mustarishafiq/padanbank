import { animate, useReducedMotion } from 'motion/react';
import { useEffect, useRef } from 'react';

/** The number runs from the old value to the new one. Screen readers get the final value straight away. */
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

    // The final value holds the width from the start, so the layout beside it does not move while the number runs.
    return (
        <span className="count-up">
            <span ref={ref} aria-hidden="true">{format(0)}</span>
            <span className="hold">{format(value)}</span>
        </span>
    );
}
