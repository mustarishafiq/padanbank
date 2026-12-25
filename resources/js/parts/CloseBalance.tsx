import { rm } from '../money';

/** Tawaran menutup kekurangan kecil, contohnya caj bank RM1. */
export default function CloseBalance({ sen, checked, onChange }: { sen: number; checked: boolean; onChange: (checked: boolean) => void }) {
    return (
        <label className="close-balance">
            <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span><b>Tutup baki {rm(sen)}</b><small>Invois terus selesai. Sesuai untuk caj bank atau pembundaran.</small></span>
        </label>
    );
}
