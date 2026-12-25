import { Head } from '@inertiajs/react';
import { useState } from 'react';
import ChartCard from '../charts/ChartCard';
import Compare, { type Outcome, type Way } from '../charts/Compare';
import Dots from '../charts/Dots';
import CountUp from '../parts/CountUp';

type World = 'biasa' | 'kotor' | 'yuran';
type Memory = 'baru' | 'ingat';
type Tally = { accepted: number; rejected: number };
type Props = {
    report: { floor: number; examples: number; trees: number; importance: Record<string, number>; results: Record<World, Record<Memory, Record<Way, Outcome>>> };
    live: { rules: Tally; model: Tally };
};

const worlds: { key: World; label: string; about: string }[] = [
    { key: 'biasa', label: 'Data biasa', about: 'Serupa dengan data latihan.' },
    { key: 'kotor', label: 'Banyak silap', about: 'Tiga kali lebih banyak nama terpotong, silap taip dan bayaran dua kali. Model tak pernah berlatih dengan data begini.' },
    { key: 'yuran', label: 'Yuran tetap', about: 'Setiap pelanggan bayar jumlah yang sama setiap kali, jadi jumlah tak lagi membantu. Model tak pernah berlatih dengan data begini.' },
];

const clues: Record<string, string> = {
    lead_txn: 'Jarak markah dengan invois lain', lead_bill: 'Jarak markah dengan bayaran lain', over: 'Bayaran melebihi invois',
    short: 'Bayaran kurang', days: 'Hari selepas invois', early: 'Dibayar sebelum invois', exact: 'Jumlah tepat', close: 'Jumlah hampir sama',
    several: 'Beberapa invois sekali', name: 'Nama serupa', remembered: 'Nama pernah disahkan', choices: 'Bilangan calon lain',
    ref_full: 'Nombor invois penuh', ref_loose: 'Sebahagian nombor invois', ref_other: 'Sebut invois lain',
};

export default function Accuracy({ report, live }: Props) {
    const [world, setWorld] = useState<World>('biasa');
    const [memory, setMemory] = useState<Memory>('baru');
    const results = report.results[world][memory];
    const { added_right: right, added_wrong: wrong } = results.gabungan;
    const missed = results.peraturan.payable - results.peraturan.auto_right - results.peraturan.review_right;
    const top = Object.entries(report.importance).slice(0, 6);
    const most = top[0][1] - 1;

    return (
        <>
            <Head title="Ketepatan" />
            <div className="heading"><h1>Ketepatan</h1></div>
            <p className="lead">Peraturan menentukan apa yang pasti. Model machine learning hanya mencadang untuk bayaran yang peraturan terlepas, dan manusia menyemak setiap satu.</p>

            <div className="switches">
                <div className="chips" role="group" aria-label="Jenis data">
                    {worlds.map((w) => <button key={w.key} aria-pressed={world === w.key} onClick={() => setWorld(w.key)}>{w.label}</button>)}
                </div>
                <div className="chips" role="group" aria-label="Kamus nama">
                    <button aria-pressed={memory === 'baru'} onClick={() => setMemory('baru')}>Bulan pertama</button>
                    <button aria-pressed={memory === 'ingat'} onClick={() => setMemory('ingat')}>Selepas sebulan</button>
                </div>
            </div>

            <section className="hero found">
                <div className="hero-text">
                    <h2>Padanan tambahan daripada model</h2>
                    <p className="figure"><CountUp value={right} format={(v) => `+${v}`} /></p>
                    <p>{right + wrong < 10
                        ? 'Model hampir tak mencadang apa-apa di sini. Bila jumlah tak lagi membezakan invois, ia memilih untuk diam.'
                        : `Peraturan terlepas ${missed} bayaran. Model jumpa ${right} daripadanya, dan silap ${wrong} kali.`}</p>
                </div>
                <Dots right={right} wrong={wrong} />
            </section>
            <p className="about">{worlds.find((w) => w.key === world)!.about}</p>

            <div className="charts">
                <Compare results={results} />
                <ChartCard title="Petunjuk paling penting" note="Berapa kali ganda model jadi lebih teruk kalau petunjuk itu dirosakkan" head={['Petunjuk', 'Kali ganda']} rows={Object.entries(report.importance).map(([k, v]) => [clues[k], v.toFixed(2)])} className="wide">
                    <ul className="bars">
                        {top.map(([key, value], i) => (
                            <li key={key}>
                                <span className="bar-name">{clues[key]}</span>
                                <span className="bar-line"><span className="bar shade3" style={{ width: `calc((100% - 4rem) * ${(value - 1) / most})`, transitionDelay: `${i * 70}ms` }} /><b>{value.toFixed(1)}x</b></span>
                            </li>
                        ))}
                    </ul>
                </ChartCard>
                <section className="card live">
                    <header><div><h2>Keputusan sebenar kau</h2><p>Berapa banyak cadangan yang diterima dalam sistem ini</p></div></header>
                    <Accepted label="Peraturan" tally={live.rules} />
                    <Accepted label="Model" tally={live.model} />
                    <p className="hint">Kalau "Pilih lain" digunakan, cadangan asal tak dikira di sini.</p>
                </section>
            </div>
            <p className="by">{report.trees} pokok keputusan kecil, dilatih dengan {report.examples.toLocaleString('en-MY')} contoh rekaan. Data sebenar akan berbeza.</p>
        </>
    );
}

function Accepted({ label, tally: { accepted, rejected } }: { label: string; tally: Tally }) {
    const total = accepted + rejected;
    const rate = total ? Math.round((accepted / total) * 100) : 0;
    return (
        <div className="accepted">
            <p><b>{label}</b><strong>{total ? `${rate}%` : 'Belum ada'}</strong></p>
            <div className="meter"><i style={{ width: `${rate}%` }} /></div>
            <small>{total ? `${accepted} diterima, ${rejected} ditolak` : 'Sahkan atau tolak satu cadangan untuk mula mengira'}</small>
        </div>
    );
}
