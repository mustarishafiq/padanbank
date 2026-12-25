import { Head } from '@inertiajs/react';
import Icon, { type IconName } from '../parts/Icon';
import Pager from '../parts/Pager';
import type { Page } from '../types';

type Log = { id: number; action: string; summary: string; by: string; day: string; time: string };

const icons: Record<string, [IconName, string]> = { sahkan: ['check', 'sah'], tolak: ['close', 'merah'], batal: ['undo', 'kuning'], 'padan manual': ['link', 'hijau'], asingkan: ['aside', 'asing'], kembalikan: ['undo', 'kuning'], mohon: ['wait', 'tunggu'], lulus: ['approve', 'sah'], pulangkan: ['undo', 'merah'], 'tarik balik': ['undo', 'kuning'], pengguna: ['team', 'asing'], 'had kelulusan': ['approve', 'asing'], 'tutup baki': ['coin', 'hijau'], api: ['plug', 'hijau'], sambungan: ['plug', 'asing'], syarikat: ['shop', 'asing'] };

export default function History({ logs }: { logs: Page<Log> }) {
    const days = [...new Set(logs.data.map((l) => l.day))];

    return (
        <>
            <Head title="Sejarah" />
            <div className="heading"><h1>Sejarah</h1></div>
            {logs.data.length === 0 && <p className="none">Belum ada keputusan dibuat.</p>}
            {days.map((d) => (
                <section key={d} className="day">
                    <h2 className="sub">{d}</h2>
                    <ol className="timeline">
                        {logs.data.filter((l) => l.day === d).map((l) => {
                            const [icon, tone] = icons[l.action] ?? ['file', 'sah'];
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
