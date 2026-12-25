/** Satu titik bagi setiap cadangan tambahan model. Titik kosong ialah yang salah. */
export default function Dots({ right, wrong }: { right: number; wrong: number }) {
    return (
        <ul className="dots" key={`${right}-${wrong}`} role="img" aria-label={`${right} cadangan betul dan ${wrong} salah`}>
            {Array.from({ length: right + wrong }, (_, i) => <li key={i} className={i < right ? undefined : 'miss'} style={{ animationDelay: `${i * 3}ms` }} />)}
        </ul>
    );
}
