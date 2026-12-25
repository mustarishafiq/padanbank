import { Head } from '@inertiajs/react';
import { plural } from '../money';
import Pager from '../parts/Pager';
import type { Page } from '../types';

type Props = { most: number; aliases: Page<{ id: number; payer_key: string; customer: string; times: number }> };

/** Names are stored in capitals so matching does not depend on letter case. */
const proper = (name: string) => name.toLowerCase().replace(/(^|\s)\S/g, (c) => c.toUpperCase()).replace(/\bPlt\b/g, 'PLT');

export default function Aliases({ most, aliases }: Props) {
    return (
        <>
            <Head title="Learned names" />
            <div className="heading"><h1>Learned names</h1></div>
            <p className="lead">Each confirmation links a name on the bank statement to a customer. The next payment from that name scores higher.</p>
            {aliases.data.length === 0 ? <p className="none">No names yet. Confirm a match to start.</p> : (
                <ul className="names">
                    {aliases.data.map((a, i) => (
                        <li key={a.id}>
                            <span className="payer">{a.payer_key}</span>
                            <span className="wire" aria-hidden="true"><i style={{ height: `${2 + (a.times / most) * 8}px`, animationDelay: `${Math.min(i, 20) * 40}ms` }} /></span>
                            <span className="customer">{proper(a.customer)}</span>
                            <small>{plural(a.times, 'time')}</small>
                        </li>
                    ))}
                </ul>
            )}
            <Pager page={aliases} />
        </>
    );
}
