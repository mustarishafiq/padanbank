const paths = {
    home: 'M4 19V9m5.300 10V5m5.400 14v-7M20 19V8',
    review: 'M9 7a5 5 0 1 0 0 10m6-10a5 5 0 1 1 0 10M8 12h8',
    upload: 'M12 15V4m0 0L7.500 8.500M12 4l4.500 4.500M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3',
    names: 'M9 11a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7Zm-6 9a6 6 0 0 1 12 0M16 5h5m-5 4h5m-3 4h3',
    history: 'M4 12a8 8 0 1 0 2.500-5.800L4 8.500M4 4v4.500h4.500M12 8v4.500l3 1.800',
    out: 'M14 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4M10 8l-4 4 4 4m-4-4h9',
    close: 'M6 6l12 12M18 6 6 18',
    back: 'M14.500 6l-6 6 6 6',
    next: 'M9.500 6l6 6-6 6',
    check: 'M5 12.500l4.500 4.500L19 7.500',
    file: 'M7 3h7l4 4v14H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm7 0v4h4M9.500 12h5m-5 4h5',
    download: 'M12 4v11m0 0 4.500-4.500M12 15l-4.500-4.500M4 20h16',
    link: 'M10 14a4 4 0 0 0 5.700 0l2.600-2.600a4 4 0 0 0-5.700-5.700L11.500 6.800M14 10a4 4 0 0 0-5.700 0l-2.600 2.600a4 4 0 0 0 5.700 5.700l1.100-1.100',
    undo: 'M8 5 4 9l4 4M4 9h10a5 5 0 0 1 0 10h-3',
    search: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14Zm5-2 4.500 4.500',
    down: 'M6 9.500l6 6 6-6',
    aside: 'M4 6h16M4 6v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6l-2-2H6L4 6Zm8 4v6m0 0 2.500-2.500M12 16l-2.500-2.500',
    coin: 'M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm-3-8h6',
    approve: 'M12 3 5 6v5.500c0 4.200 2.900 7.400 7 9 4.100-1.600 7-4.800 7-9V6l-7-3Zm-3 9 2.200 2.200L15.500 10',
    wait: 'M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm0-12.500V12l3 2',
    team: 'M9 11a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7Zm-6 9a6 6 0 0 1 12 0M15.500 4.300a3.500 3.500 0 0 1 0 6.400M17.500 14.500A6 6 0 0 1 21 20',
    key: 'M8 19a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm2.900-6.900L19 4m-3.500 3.500L18 10',
    more: 'M5 12h.01M12 12h.01M19 12h.01',
    target: 'M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm0-4.500a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7ZM12 2v3m0 14v3M2 12h3m14 0h3',
    parts: 'M4 20V14h4v6m2 0V9h4v11m2 0V4h4v16M3 20h18',
    plug: 'M9 3v5m6-5v5M6 8h12v3a6 6 0 0 1-12 0V8Zm6 9v4',
    copy: 'M9 9V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-4M5 9h9a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1Z',
    columns: 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1Zm-1 5h16M9.500 4v16m5-16v16',
    sliders: 'M4 7h8m5 0h3M4 17h3m5 0h8M14.500 9.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5Zm-5 10a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5Z',
    swap: 'M8 10l4-4 4 4m-8 4 4 4 4-4',
    bell: 'M6 16.500V11a6 6 0 0 1 12 0v5.500l1.500 1.500h-15L6 16.500ZM10 21h4M12 5V3',
    chat: 'M4 20l1.300-4A8 8 0 1 1 8.200 19L4 20Zm5-9h6m-6 3h4',
    mail: 'M4 6h16v12H4V6Zm0 1 8 6 8-6',
    shop: 'M4 10v9a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-9M3 9l2-5h14l2 5a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0Zm7 11v-5h4v5',
} as const;

export type IconName = keyof typeof paths;

export default function Icon({ name, size = 22 }: { name: IconName; size?: number }) {
    return (
        <svg viewBox="0 0 24 24" width={size} height={size} fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
            <path d={paths[name]} />
        </svg>
    );
}
