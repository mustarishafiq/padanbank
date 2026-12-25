import '@fontsource-variable/mona-sans/wdth.css';
import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';
import { MotionConfig } from 'motion/react';
import type { ComponentType, ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import Shell from './parts/Shell';

type Screen = ComponentType & { layout?: (page: ReactNode) => ReactNode };
const pages = import.meta.glob<{ default: Screen }>('./pages/*.tsx', { eager: true });

createInertiaApp({
    title: (title) => (title ? `${title} | PadanBank` : 'PadanBank'),
    resolve: (name) => {
        const page = pages[`./pages/${name}.tsx`];
        // Shell kekal terpasang antara halaman, jadi penanda menu boleh meluncur dan bukan melompat.
        if (name !== 'Login') page.default.layout ??= (content) => <Shell>{content}</Shell>;
        return page;
    },
    setup: ({ el, App, props }) => createRoot(el!).render(<MotionConfig reducedMotion="user"><App {...props} /></MotionConfig>),
    progress: { color: '#ffc85c' },
});
