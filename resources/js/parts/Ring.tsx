import Icon from './Icon';

/** The score as an arc. A tick once confirmed, half when one of two people has agreed, a dashed line when there is no candidate.
 * Model suggestions show no number: the model is slightly overconfident, so its estimate is not shown as a score. */
export default function Ring({ score, state, size = 52, model = false }: { score: number | null; state: string; size?: number; model?: boolean }) {
    return (
        <span className={`ring ${state} ${model ? 'model' : ''}`} style={{ width: size, height: size }}>
            <svg viewBox="0 0 52 52" aria-hidden="true">
                <circle cx="26" cy="26" r="22" className="track" />
                {(score !== null || state === 'pending') && state !== 'unmatched' && <circle cx="26" cy="26" r="22" className="arc" pathLength={100} style={{ strokeDashoffset: 100 - (state === 'confirmed' ? 100 : state === 'pending' ? 50 : score!) }} />}
            </svg>
            {state === 'confirmed' || state === 'aside' ? <Icon name={state === 'confirmed' ? 'check' : 'aside'} size={size * 0.44} /> : <b>{state === 'pending' ? '1/2' : model ? 'ML' : (score ?? '?')}</b>}
        </span>
    );
}
