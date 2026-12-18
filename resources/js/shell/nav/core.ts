import type { ShellNavEntry } from '@/shell/navigation';

/**
 * The built-in sidebar entries. Orders leave room for entries that other
 * files in this folder add between them.
 */
const entries: ShellNavEntry[] = [
    {
        key: 'files',
        labelKey: 'nav.files',
        icon: 'folder_open',
        href: '/files',
        order: 100,
    },
    {
        key: 'photos',
        labelKey: 'nav.photos',
        icon: 'image',
        href: '/photos',
        order: 200,
    },
    {
        key: 'starred',
        labelKey: 'nav.starred',
        icon: 'star',
        href: '/starred',
        order: 300,
    },
    {
        key: 'sharing',
        labelKey: 'nav.sharing',
        icon: 'share',
        href: '/sharing',
        order: 400,
    },
    {
        key: 'trash',
        labelKey: 'nav.trash',
        icon: 'delete',
        href: '/trash',
        order: 500,
    },
    {
        key: 'settings',
        labelKey: 'nav.settings',
        icon: 'settings',
        href: '/settings/profile',
        order: 900,
        // Every settings page, not only the profile one.
        match: '/settings',
    },
];

export default entries;
