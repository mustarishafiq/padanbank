import { useState } from 'react';
import Icon from './Icon';

/** Text that must be copied exactly. If the clipboard is blocked, the text is selected so it can be copied by hand. */
export default function Copy({ text, label }: { text: string; label: string }) {
    const [state, setState] = useState<'idle' | 'done' | 'manual'>('idle');
    const copy = async (button: HTMLElement) => {
        try {
            await navigator.clipboard.writeText(text);
            setState('done');
        } catch {
            getSelection()?.selectAllChildren(button.parentElement!.querySelector('pre')!);
            setState('manual');
        }
        setTimeout(() => setState('idle'), 2500);
    };

    return (
        <div className="code">
            <pre tabIndex={0} aria-label={label}>{text}</pre>
            <button type="button" onClick={(e) => copy(e.currentTarget)}>
                <Icon name={state === 'done' ? 'check' : 'copy'} size={18} />
                <span aria-live="polite">{{ idle: 'Copy', done: 'Copied', manual: 'Selected, copy it now' }[state]}</span>
            </button>
        </div>
    );
}
