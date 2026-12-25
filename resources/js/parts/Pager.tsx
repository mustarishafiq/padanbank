import { Link } from '@inertiajs/react';
import type { Page } from '../types';
import Icon from './Icon';

export default function Pager({ page }: { page: Page<unknown> }) {
    if (page.last_page < 2) return null;

    return (
        <nav className="pager" aria-label="Halaman">
            {page.prev_page_url ? <Link className="icon" aria-label="Halaman sebelumnya" href={page.prev_page_url}><Icon name="back" /></Link> : <i />}
            <span>{page.current_page} daripada {page.last_page}</span>
            {page.next_page_url ? <Link className="icon" aria-label="Halaman seterusnya" href={page.next_page_url}><Icon name="next" /></Link> : <i />}
        </nav>
    );
}
