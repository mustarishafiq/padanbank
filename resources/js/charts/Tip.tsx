import type { ReactNode } from 'react';

/** Tooltip HTML di sisi yang lebih lapang, supaya tak menutup data yang ditunjuk. */
export default function Tip({ x, width, children }: { x: number; width: number; children: ReactNode }) {
    const half = 100;
    const beside = x > width / 2 ? x - half - 20 : x + half + 20;
    return <div className="tip" style={{ left: Math.min(Math.max(beside, half), Math.max(half, width - half)) }}>{children}</div>;
}
