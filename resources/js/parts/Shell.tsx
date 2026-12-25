import { Link, router, usePage } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState, type ReactNode } from 'react';
import type { Shared } from '../types';
import Icon, { type IconName } from './Icon';

const links: [string, string, IconName][] = [
    ['/', 'Ringkasan', 'home'],
    ['/semakan', 'Semakan', 'review'],
    ['/muat-naik', 'Muat naik', 'upload'],
    ['/kamus-nama', 'Nama', 'names'],
    ['/sejarah', 'Sejarah', 'history'],
];

/** Telefon: bar bawah. Tablet: rel ikon. Desktop: menu penuh. Markup sama, CSS yang susun. */
export default function Shell({ children }: { children: ReactNode }) {
    const { url, props } = usePage<Shared>();
    const path = url.split('?')[0];

    return (
        <div className="shell">
            <header className="side">
                <Link href="/" className="brand"><img src="/favicon.svg" alt="" width="34" height="34" /><span>PadanBank</span></Link>
                <nav aria-label="Utama">
                    {links.map(([href, label, icon]) => (
                        <Link key={href} href={href} aria-current={path === href ? 'page' : undefined}>
                            {path === href && <motion.span layoutId="nav" className="here" transition={{ type: 'spring', stiffness: 420, damping: 36 }} />}
                            <Icon name={icon} />
                            <span>{label}</span>
                        </Link>
                    ))}
                </nav>
                <div className="who">
                    <span className="face" aria-hidden="true">{props.user?.name[0]}</span>
                    <span className="name">{props.user?.name}</span>
                    <button className="icon" aria-label="Log keluar" title="Log keluar" onClick={() => router.post('/keluar')}><Icon name="out" size={20} /></button>
                </div>
            </header>
            <main>{children}</main>
            <Toast flash={props.flash} />
        </div>
    );
}

function Toast({ flash }: { flash: Shared['flash'] }) {
    const [shown, setShown] = useState(flash);
    useEffect(() => {
        if (!flash) return;
        setShown(flash);
        const timer = setTimeout(() => setShown(null), flash.problem ? 9000 : 4500);
        return () => clearTimeout(timer);
    }, [flash?.id]);

    return (
        <div className="toasts" role="status">
            <AnimatePresence>
                {shown && (
                    <motion.div
                        key={shown.id}
                        className={`toast ${shown.problem ? 'bad' : ''}`}
                        initial={{ y: 40, opacity: 0, scale: 0.94 }}
                        animate={{ y: 0, opacity: 1, scale: 1 }}
                        exit={{ y: 24, opacity: 0 }}
                        transition={{ type: 'spring', stiffness: 380, damping: 30 }}
                    >
                        <Icon name={shown.problem ? 'close' : 'check'} size={20} />
                        <span>{shown.problem ?? shown.notice}</span>
                        <button className="icon" aria-label="Tutup mesej" onClick={() => setShown(null)}><Icon name="close" size={18} /></button>
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}
