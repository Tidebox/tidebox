import type { ShellNavEntry } from '@/shell/navigation';

/**
 * "Duplicates": groups of identical files and the space their extra copies
 * take (pages/files/Duplicates.vue). Between Sharing and Trash, where the
 * other housekeeping views are.
 */
const entry: ShellNavEntry = {
    key: 'duplicates',
    labelKey: 'duplicates.nav',
    icon: 'difference',
    href: '/duplicates',
    order: 450,
};

export default entry;
