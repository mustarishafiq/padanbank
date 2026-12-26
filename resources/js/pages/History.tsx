import { Head } from '@inertiajs/react';
import Icon, { type IconName } from '../parts/Icon';
import Pager from '../parts/Pager';
import type { Page } from '../types';

type Log = { id: number; action: string; summary: string; by: string; day: string; time: string };

const icons: Record<string, [IconName, string]> = { confirm: ['check', 'confirmed'], reject: ['close', 'unmatched'], undo: ['undo', 'review'], 'match': ['link', 'certain'], 'set aside': ['aside', 'aside'], restore: ['undo', 'review'], request: ['wait', 'pending'], approve: ['approve', 'confirmed'], 'send back': ['undo', 'unmatched'], 'withdraw': ['undo', 'review'], people: ['team', 'aside'], 'limit': ['approve', 'aside'], settings: ['sliders', 'aside'], 'close balance': ['coin', 'certain'], api: ['plug', 'certain'], integrations: ['plug', 'aside'], company: ['shop', 'aside'], 'check split': ['parts', 'review'], format: ['columns', 'certain'], remind: ['bell', 'review'], pause: ['wait', 'aside'], contact: ['names', 'aside'] };

export default function History({ logs }: { logs: Page<Log> }) {
    const days = [...new Set(logs.data.map((l) => l.day))];

    return (
        <>
            <Head title="History" />
            <div className="heading"><h1>History</h1></div>
            {logs.data.length === 0 && <p className="none">No decisions yet.</p>}
            {days.map((d) => (
                <section key={d} className="day">
                    <h2 className="sub">{d}</h2>
                    <ol className="timeline">
                        {logs.data.filter((l) => l.day === d).map((l) => {
                            const [icon, tone] = icons[l.action] ?? ['file', 'confirmed'];
                            return (
                                <li key={l.id}>
                                    <span className={`badge ${tone}`}><Icon name={icon} size={18} /></span>
                                    <p>{l.summary}</p>
                                    <small>{l.by}, {l.time}</small>
                                </li>
                            );
                        })}
                    </ol>
                </section>
            ))}
            <Pager page={logs} />
        </>
    );
}
