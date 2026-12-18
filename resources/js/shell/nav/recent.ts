import type { ShellNavEntry } from '@/shell/navigation';

/**
 * "Recent": everything the user owns, most recently changed first. It is
 * the search without words, ordered by the server (/search?sort=newest),
 * so the filters of the search apply to it as well.
 */
const entry: ShellNavEntry = {
    key: 'recent',
    labelKey: 'search.recent',
    icon: 'schedule',
    href: '/search?sort=newest',
    order: 150,
    // Highlighted for the plain list only: once words are typed or a
    // filter is chosen it has become a search.
    match: (url: URL) => {
        if (url.pathname !== '/search') {
            return false;
        }

        const params = url.searchParams;

        return (
            params.get('sort') === 'newest' &&
            ['q', 'type', 'date', 'from', 'to', 'size', 'starred'].every(
                (name) => (params.get(name) ?? '') === '',
            )
        );
    },
};

export default entry;
