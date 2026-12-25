import Icon from './Icon';

/** Markah sebagai lengkung. Tanda semak bila disahkan, separuh bila seorang daripada dua dah setuju, garis putus bila tiada calon.
 * Cadangan model tiada nombor: anggarannya sedikit terlalu yakin, jadi ia tak ditunjukkan sebagai markah. */
export default function Ring({ score, state, size = 52, model = false }: { score: number | null; state: string; size?: number; model?: boolean }) {
    return (
        <span className={`ring ${state} ${model ? 'model' : ''}`} style={{ width: size, height: size }}>
            <svg viewBox="0 0 52 52" aria-hidden="true">
                <circle cx="26" cy="26" r="22" className="track" />
                {(score !== null || state === 'tunggu') && state !== 'merah' && <circle cx="26" cy="26" r="22" className="arc" pathLength={100} style={{ strokeDashoffset: 100 - (state === 'sah' ? 100 : state === 'tunggu' ? 50 : score!) }} />}
            </svg>
            {state === 'sah' || state === 'asing' ? <Icon name={state === 'sah' ? 'check' : 'aside'} size={size * 0.44} /> : <b>{state === 'tunggu' ? '1/2' : model ? 'ML' : (score ?? '?')}</b>}
        </span>
    );
}
