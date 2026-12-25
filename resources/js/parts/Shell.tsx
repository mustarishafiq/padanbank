import { Link, router, usePage } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState, type ReactNode } from 'react';
import type { Shared } from '../types';
import Icon, { type IconName } from './Icon';
import Modal from './Modal';

type Item = { href: string; label: string; icon: IconName; more?: boolean };

const items: Item[] = [
    { href: '/', label: 'Ringkasan', icon: 'home' },
    { href: '/semakan', label: 'Semakan', icon: 'review' },
    { href: '/kelulusan', label: 'Kelulusan', icon: 'approve' },
    { href: '/muat-naik', label: 'Muat naik', icon: 'upload' },
    { href: '/kamus-nama', label: 'Nama', icon: 'names', more: true },
    { href: '/ketepatan', label: 'Ketepatan', icon: 'target', more: true },
    { href: '/sejarah', label: 'Sejarah', icon: 'history', more: true },
];
const admin: Item[] = [
    { href: '/pengguna', label: 'Pengguna', icon: 'team', more: true },
    { href: '/sambungan', label: 'Sambungan', icon: 'plug', more: true },
];
const spring = { type: 'spring', stiffness: 420, damping: 36 } as const;

/** Telefon: bar bawah, dan yang jarang diguna dalam panel "Lagi". Tablet: rel ikon. Desktop: menu penuh. */
export default function Shell({ children }: { children: ReactNode }) {
    const { url, props } = usePage<Shared>();
    const [account, setAccount] = useState(false);
    const path = url.split('?')[0];
    const user = props.user!;
    const company = props.company!;
    const links = user.is_admin ? [...items, ...admin] : items;
    // Penanda berkongsi satu layoutId, jadi hanya satu boleh wujud. Dua akan saling memudarkan.
    const phone = matchMedia('(max-width: 39.99rem)').matches;
    const inMore = path === '/kata-laluan' || links.some((l) => l.more && l.href === path);

    // Server menolak kerja daripada tab yang masih menunjukkan syarikat lain.
    useEffect(() => router.on('before', (e) => { e.detail.visit.headers['X-Company'] = String(company.id); }), [company.id]);

    return (
        <div className="shell">
            <header className="side">
                <Link href="/" className="brand"><img src="/favicon.svg" alt="" width="34" height="34" /><span>PadanBank</span></Link>
                <Link href="/syarikat" className="company" aria-current={path === '/syarikat' ? 'page' : undefined} aria-label={`Syarikat: ${company.name}. Tukar`}>
                    <span className="tile" aria-hidden="true">{company.name[0]}</span>
                    <b>{company.name}</b>
                    <Icon name="swap" size={18} />
                </Link>
                <nav aria-label="Utama">
                    {links.map(({ href, label, icon, more }) => (
                        <Link key={href} href={href} className={more ? 'more' : undefined} aria-current={path === href ? 'page' : undefined}>
                            {path === href && !(phone && more) && <motion.span layoutId="nav" className="here" transition={spring} />}
                            <Icon name={icon} />
                            <span>{label}</span>
                            {href === '/kelulusan' && props.to_approve > 0 && <b className="badge-count"><span className="sr">menunggu: </span>{props.to_approve > 99 ? '99+' : props.to_approve}</b>}
                        </Link>
                    ))}
                    <button className="phone-more" aria-haspopup="dialog" aria-current={inMore ? 'page' : undefined} onClick={() => setAccount(true)}>
                        {inMore && phone && <motion.span layoutId="nav" className="here" transition={spring} />}
                        <Icon name="more" /><span>Lagi</span>
                    </button>
                </nav>
                <button className="who" aria-haspopup="dialog" aria-label={`Akaun ${user.name}, ${user.role}`} onClick={() => setAccount(true)}>
                    <span className="face" aria-hidden="true">{user.name[0]}</span>
                    <span className="name"><b>{user.name}</b><small>{user.role}</small></span>
                </button>
            </header>
            <main>{children}</main>
            <Toast flash={props.flash} />
            {account && (
                <Modal title="Akaun" onClose={() => setAccount(false)}>
                    <div className="person"><span className="face" aria-hidden="true">{user.name[0]}</span><p><b>{user.name}</b><small>{user.role}</small></p></div>
                    <ul className="menu">
                        {links.filter((l) => l.more).map((l) => <li key={l.href} className="phone-only"><Link href={l.href} onClick={() => setAccount(false)}><Icon name={l.icon} />{l.label}</Link></li>)}
                        <li><Link href="/kata-laluan" onClick={() => setAccount(false)}><Icon name="key" />Tukar kata laluan</Link></li>
                        <li><button onClick={() => router.post('/keluar')}><Icon name="out" />Log keluar</button></li>
                    </ul>
                </Modal>
            )}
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
