import { Link } from '@inertiajs/react';
import type { Page } from '../types';
import Icon from './Icon';

export default function Pager({ page }: { page: Page<unknown> }) {
    if (page.last_page < 2) return null;

    return (
        <nav className="pager" aria-label="Pages">
            {page.prev_page_url ? <Link className="icon" aria-label="Previous page" href={page.prev_page_url}><Icon name="back" /></Link> : <i />}
            <span>{page.current_page} of {page.last_page}</span>
            {page.next_page_url ? <Link className="icon" aria-label="Next page" href={page.next_page_url}><Icon name="next" /></Link> : <i />}
        </nav>
    );
}
