import { Head } from '@inertiajs/react';
import { plural } from '../money';
import { useState } from 'react';
import ChartCard from '../charts/ChartCard';
import Compare, { type Outcome, type Way } from '../charts/Compare';
import Dots from '../charts/Dots';
import CountUp from '../parts/CountUp';

type World = 'normal' | 'messy' | 'fees';
type Memory = 'first' | 'later';
type Tally = { accepted: number; rejected: number };
type Props = {
    report: { floor: number; examples: number; trees: number; importance: Record<string, number>; results: Record<World, Record<Memory, Record<Way, Outcome>>> };
    live: { rules: Tally; model: Tally };
};

const worlds: { key: World; label: string; about: string }[] = [
    { key: 'normal', label: 'Normal data', about: 'Similar to the training data.' },
    { key: 'messy', label: 'Many mistakes', about: 'Three times more cut-off names, typing mistakes and double payments. The model never trained on data like this.' },
    { key: 'fees', label: 'Fixed fees', about: 'Each customer pays the same amount every time, so the amount no longer helps. The model never trained on data like this.' },
];

const clues: Record<string, string> = {
    lead_txn: 'Lead over other invoices', lead_bill: 'Lead over other payments', over: 'Paid more than the invoice',
    short: 'Paid too little', days: 'Days after the invoice', early: 'Paid before the invoice', exact: 'Exact amount', close: 'Nearly the same amount',
    several: 'Several invoices at once', name: 'Similar name', remembered: 'Name confirmed before', choices: 'Number of other candidates',
    ref_full: 'Full invoice number', ref_loose: 'Part of an invoice number', ref_other: 'Mentions another invoice',
};

export default function Accuracy({ report, live }: Props) {
    const [world, setWorld] = useState<World>('normal');
    const [memory, setMemory] = useState<Memory>('first');
    const results = report.results[world][memory];
    const { added_right: right, added_wrong: wrong } = results.combined;
    const missed = results.rules.payable - results.rules.auto_right - results.rules.review_right;
    const top = Object.entries(report.importance).slice(0, 6);
    const most = top[0][1] - 1;

    return (
        <>
            <Head title="Accuracy" />
            <div className="heading"><h1>Accuracy</h1></div>
            <p className="lead">Rules decide what is certain. The machine learning model only suggests matches for payments the rules missed, and a person checks each one.</p>

            <div className="switches">
                <div className="chips" role="group" aria-label="Type of data">
                    {worlds.map((w) => <button key={w.key} aria-pressed={world === w.key} onClick={() => setWorld(w.key)}>{w.label}</button>)}
                </div>
                <div className="chips" role="group" aria-label="Learned names">
                    <button aria-pressed={memory === 'first'} onClick={() => setMemory('first')}>First month</button>
                    <button aria-pressed={memory === 'later'} onClick={() => setMemory('later')}>After a month</button>
                </div>
            </div>

            <section className="hero found">
                <div className="hero-text">
                    <h2>Extra matches from the model</h2>
                    <p className="figure"><CountUp value={right} format={(v) => `+${v}`} /></p>
                    <p>{right + wrong < 10
                        ? 'The model suggests almost nothing here. When amounts cannot tell invoices apart, it stays silent.'
                        : `The rules missed ${plural(missed, 'payment')}. The model found ${right} of them, and was wrong ${plural(wrong, 'time')}.`}</p>
                </div>
                <Dots right={right} wrong={wrong} />
            </section>
            <p className="about">{worlds.find((w) => w.key === world)!.about}</p>

            <div className="charts">
                <Compare results={results} />
                <ChartCard title="Most important clues" note="How many times worse the model gets when a clue is scrambled" head={['Clue', 'Times worse']} rows={Object.entries(report.importance).map(([k, v]) => [clues[k], v.toFixed(2)])} className="wide">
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
                    <header><div><h2>Your real results</h2><p>How many suggestions were accepted in this system</p></div></header>
                    <Accepted label="Rules" tally={live.rules} />
                    <Accepted label="Model" tally={live.model} />
                    <p className="hint">If "Choose another" is used, the original suggestion is not counted here.</p>
                </section>
            </div>
            <p className="by">{report.trees} small decision trees, trained on {report.examples.toLocaleString('en-MY')} invented examples. Real data will differ.</p>
        </>
    );
}

function Accepted({ label, tally: { accepted, rejected } }: { label: string; tally: Tally }) {
    const total = accepted + rejected;
    const rate = total ? Math.round((accepted / total) * 100) : 0;
    return (
        <div className="accepted">
            <p><b>{label}</b><strong>{total ? `${rate}%` : 'None yet'}</strong></p>
            <div className="meter"><i style={{ width: `${rate}%` }} /></div>
            <small>{total ? `${accepted} accepted, ${rejected} rejected` : 'Confirm or reject a suggestion to start counting'}</small>
        </div>
    );
}
