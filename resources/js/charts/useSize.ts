import { useCallback, useState } from 'react';

/** Ref berbentuk fungsi: carta boleh tiada pada mulanya (tiada data), atau hilang dan muncul semula (paparan jadual). */
export default function useSize<T extends HTMLElement>() {
    const [size, setSize] = useState({ width: 0, height: 0 });
    const ref = useCallback((element: T) => {
        const watch = new ResizeObserver(([e]) => setSize({ width: Math.round(e.contentRect.width), height: Math.round(e.contentRect.height) }));
        watch.observe(element);
        return () => watch.disconnect();
    }, []);
    return [ref, size] as const;
}

/** Skala bermula sifar dengan 3-5 langkah bulat. */
export function ticks(max: number) {
    if (max <= 0) return [0, 100];
    const rough = max / 4;
    const power = 10 ** Math.floor(Math.log10(rough));
    const step = [1, 2, 2.5, 5, 10].map((n) => n * power).find((n) => n >= rough)!;
    return Array.from({ length: Math.ceil(max / step) + 1 }, (_, i) => i * step);
}
