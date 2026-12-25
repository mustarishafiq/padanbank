import { Head } from '@inertiajs/react';
import Pager from '../parts/Pager';
import type { Page } from '../types';

type Props = { most: number; aliases: Page<{ id: number; payer_key: string; customer: string; times: number }> };

/** Kamus simpan nama dalam huruf besar supaya padanan tak bergantung pada ejaan huruf. */
const proper = (name: string) => name.toLowerCase().replace(/(^|\s)\S/g, (c) => c.toUpperCase()).replace(/\bPlt\b/g, 'PLT');

export default function Aliases({ most, aliases }: Props) {
    return (
        <>
            <Head title="Kamus nama" />
            <div className="heading"><h1>Kamus nama</h1></div>
            <p className="lead">Setiap pengesahan menghubungkan nama dalam penyata bank dengan pelanggan. Bayaran seterusnya daripada nama itu dapat markah lebih tinggi.</p>
            {aliases.data.length === 0 ? <p className="none">Kamus masih kosong. Sahkan satu padanan untuk mula.</p> : (
                <ul className="names">
                    {aliases.data.map((a, i) => (
                        <li key={a.id}>
                            <span className="payer">{a.payer_key}</span>
                            <span className="wire" aria-hidden="true"><i style={{ height: `${2 + (a.times / most) * 8}px`, animationDelay: `${Math.min(i, 20) * 40}ms` }} /></span>
                            <span className="customer">{proper(a.customer)}</span>
                            <small>{a.times} kali</small>
                        </li>
                    ))}
                </ul>
            )}
            <Pager page={aliases} />
        </>
    );
}
