import { rm } from '../money';

/** Offers to close a small shortfall, such as an RM1 bank fee. */
export default function CloseBalance({ sen, checked, onChange }: { sen: number; checked: boolean; onChange: (checked: boolean) => void }) {
    return (
        <label className="close-balance">
            <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span><b>Close the balance of {rm(sen)}</b><small>The invoice is settled. Right for bank fees or rounding.</small></span>
        </label>
    );
}
