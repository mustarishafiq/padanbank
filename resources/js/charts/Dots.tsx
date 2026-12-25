/** One dot for each extra suggestion from the model. Hollow dots are the wrong ones. */
export default function Dots({ right, wrong }: { right: number; wrong: number }) {
    return (
        <ul className="dots" key={`${right}-${wrong}`} role="img" aria-label={`${right} right suggestions and ${wrong} wrong`}>
            {Array.from({ length: right + wrong }, (_, i) => <li key={i} className={i < right ? undefined : 'miss'} style={{ animationDelay: `${i * 3}ms` }} />)}
        </ul>
    );
}
