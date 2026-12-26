import { Link, router, usePage } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState, type ReactNode } from 'react';
import type { Shared } from '../types';
import Icon, { type IconName } from './Icon';
import Modal from './Modal';

type Item = { href: string; label: string; icon: IconName; more?: boolean };

const items: Item[] = [
    { href: '/', label: 'Dashboard', icon: 'home' },
    { href: '/review', label: 'Review', icon: 'review' },
    { href: '/approvals', label: 'Approvals', icon: 'approve' },
    { href: '/upload', label: 'Upload', icon: 'upload' },
    { href: '/reminders', label: 'Reminders', icon: 'bell', more: true },
    { href: '/names', label: 'Names', icon: 'names', more: true },
    { href: '/accuracy', label: 'Accuracy', icon: 'target', more: true },
    { href: '/history', label: 'History', icon: 'history', more: true },
];
const admin: Item[] = [
    { href: '/people', label: 'People', icon: 'team', more: true },
    { href: '/integrations', label: 'Integrations', icon: 'plug', more: true },
    { href: '/settings', label: 'Settings', icon: 'sliders', more: true },
];
/** Not a spring: motion 15.0.3 can crash the page when a spring between two places is interrupted. */
export const glide = { type: 'tween', duration: 0.4, ease: [0.16, 1, 0.3, 1] } as const;

/** Phone: a bottom bar, with less used pages in the "More" panel. Tablet: an icon rail. Desktop: the full menu. */
export default function Shell({ children }: { children: ReactNode }) {
    const { url, props } = usePage<Shared>();
    const [account, setAccount] = useState(false);
    const path = url.split('?')[0];
    const user = props.user!;
    const company = props.company!;
    const waiting = props.to_approve + props.to_check;
    const links = user.is_admin ? [...items, ...admin] : items;
    // Markers share one layoutId, so only one may exist. Two would fade each other out.
    const phone = matchMedia('(max-width: 39.99rem)').matches;
    const inMore = path === '/password' || links.some((l) => l.more && l.href === path);

    // The server refuses work from a tab that still shows another company.
    useEffect(() => router.on('before', (e) => { e.detail.visit.headers['X-Company'] = String(company.id); }), [company.id]);

    return (
        <div className="shell">
            <header className="side">
                <Link href="/" className="brand"><img src="/favicon.svg" alt="" width="34" height="34" /><span>PadanBank</span></Link>
                <Link href="/companies" className="company" aria-current={path === '/companies' ? 'page' : undefined} aria-label={`Company: ${company.name}. Change`}>
                    <span className="tile" aria-hidden="true">{company.name[0]}</span>
                    <b>{company.name}</b>
                    <Icon name="swap" size={18} />
                </Link>
                <nav aria-label="Main">
                    {links.map(({ href, label, icon, more }) => (
                        <Link key={href} href={href} className={more ? 'more' : undefined} aria-current={path === href ? 'page' : undefined}>
                            {path === href && !(phone && more) && <motion.span layoutId="nav" className="here" transition={glide} />}
                            <Icon name={icon} />
                            <span>{label}</span>
                            {href === '/approvals' && waiting > 0 && <b className="badge-count"><span className="sr">waiting: </span>{waiting > 99 ? '99+' : waiting}</b>}
                        </Link>
                    ))}
                    <button className="phone-more" aria-haspopup="dialog" aria-current={inMore ? 'page' : undefined} onClick={() => setAccount(true)}>
                        {inMore && phone && <motion.span layoutId="nav" className="here" transition={glide} />}
                        <Icon name="more" /><span>More</span>
                    </button>
                </nav>
                <button className="who" aria-haspopup="dialog" aria-label={`Account ${user.name}, ${user.role}`} onClick={() => setAccount(true)}>
                    <span className="face" aria-hidden="true">{user.name[0]}</span>
                    <span className="name"><b>{user.name}</b><small>{user.role}</small></span>
                </button>
            </header>
            <main>{children}</main>
            <Toast flash={props.flash} />
            {account && (
                <Modal title="Account" onClose={() => setAccount(false)}>
                    <div className="person"><span className="face" aria-hidden="true">{user.name[0]}</span><p><b>{user.name}</b><small>{user.role}</small></p></div>
                    <ul className="menu">
                        {links.filter((l) => l.more).map((l) => <li key={l.href} className="phone-only"><Link href={l.href} onClick={() => setAccount(false)}><Icon name={l.icon} />{l.label}</Link></li>)}
                        <li><Link href="/password" onClick={() => setAccount(false)}><Icon name="key" />Change password</Link></li>
                        <li><button onClick={() => router.post('/logout')}><Icon name="out" />Sign out</button></li>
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
                        <button className="icon" aria-label="Close message" onClick={() => setShown(null)}><Icon name="close" size={18} /></button>
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}
