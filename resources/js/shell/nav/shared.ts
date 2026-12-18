import type { ShellNavEntry } from '@/shell/navigation';

/**
 * "Shared with me": the files and folders other accounts of this server
 * shared with the user (people sharing). The folders open in the normal
 * files listing, under /files/{id}.
 */
const entry: ShellNavEntry = {
    key: 'shared-with-me',
    labelKey: 'sharedWithMe.title',
    icon: 'folder_shared',
    href: '/shared',
    order: 350,
};

export default entry;
