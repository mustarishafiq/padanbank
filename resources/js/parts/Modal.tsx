import { useEffect, useId, useRef, type PointerEvent, type ReactNode } from 'react';
import Icon from './Icon';

type Props = { title: string; onClose: () => void; onBack?: () => void; children: ReactNode; footer?: ReactNode; /** Bertukar isi dalam panel yang dah terbuka: tak perlu meluncur masuk semula. */ still?: boolean };

/**
 * Satu komponen, tiga bentuk (diatur oleh CSS):
 * komputer = popup di tengah, tablet (termasuk melintang) = panel dari kanan, telefon = panel dari bawah yang boleh diseret turun.
 * <dialog> asli menguruskan fokus, Esc dan latar yang tak boleh disentuh.
 */
export default function Modal({ title, onClose, onBack, children, footer, still }: Props) {
    const ref = useRef<HTMLDialogElement>(null);
    const id = useId();
    const drag = useRef<{ y: number; at: number } | null>(null);

    useEffect(() => {
        const dialog = ref.current!;
        dialog.showModal();
        document.documentElement.classList.add('locked');
        return () => {
            dialog.close();
            document.documentElement.classList.remove('locked');
        };
    }, []);

    const leave = () => {
        const dialog = ref.current!;
        if (dialog.dataset.leaving) return;
        dialog.dataset.leaving = 'true';
        const moving = dialog.getAnimations().filter((a) => a.playState === 'running');
        Promise.allSettled(moving.map((a) => a.finished)).then(onClose);
    };

    const start = (e: PointerEvent<HTMLElement>) => {
        if (!matchMedia('(max-width: 39.99rem)').matches || (e.target as Element).closest('button')) return;
        drag.current = { y: e.clientY, at: e.timeStamp };
        e.currentTarget.setPointerCapture(e.pointerId);
    };
    const move = (e: PointerEvent) => {
        if (drag.current) ref.current!.style.translate = `0 ${Math.max(0, e.clientY - drag.current.y)}px`;
    };
    const end = (e: PointerEvent) => {
        if (!drag.current) return;
        const far = e.clientY - drag.current.y;
        const fast = far / Math.max(1, e.timeStamp - drag.current.at) > 0.6;
        drag.current = null;
        if (e.type === 'pointerup' && (far > 130 || (far > 30 && fast))) leave();
        else ref.current!.style.translate = '';
    };

    return (
        <dialog
            ref={ref}
            className={still ? 'modal still' : 'modal'}
            aria-labelledby={id}
            onCancel={(e) => { e.preventDefault(); leave(); }}
            onPointerDown={(e) => e.target === ref.current && leave()}
        >
            <div className="modal-body">
                <header onPointerDown={start} onPointerMove={move} onPointerUp={end} onPointerCancel={end}>
                    {onBack && <button className="icon" aria-label="Kembali" onClick={onBack}><Icon name="back" /></button>}
                    <h2 id={id}>{title}</h2>
                    <button className="icon" aria-label="Tutup" onClick={leave}><Icon name="close" /></button>
                </header>
                <div className="modal-scroll">{children}</div>
                {footer && <footer>{footer}</footer>}
            </div>
        </dialog>
    );
}
