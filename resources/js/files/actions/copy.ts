import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import {
    copyErrorText,
    copyItems,
    copySummaryText,
} from '@/composables/useFileTransfer';
import type { CopySummary, TransferError } from '@/composables/useFileTransfer';
import type { ActionTarget, FileActionDef } from '@/files/registry';
import { i18n } from '@/i18n';
import { isOwn } from '@/lib/files';

/**
 * "Copy to…" (pick a folder in the move/copy dialog) and "Duplicate" (a
 * copy next to the original, named "name (2)"), for one item and for the
 * selection, in every listing: files, starred and search results.
 */

// Read through the instance on every call: the locale can change.
const t = (key: string, count?: number): string =>
    count === undefined ? i18n.global.t(key) : i18n.global.t(key, count);

let duplicating = false;

/** The folder an item is in: what a duplicate is copied into. */
function parentOf(
    item: ActionTarget['item'],
    target: ActionTarget,
): string | null {
    if (item.parent_id !== undefined) {
        return item.parent_id;
    }

    return target.folder?.id ?? null;
}

function emptySummary(): Omit<CopySummary, 'ids'> {
    return {
        copied: 0,
        renamed: 0,
        replaced: 0,
        merged: 0,
        skipped: 0,
        files: 0,
        folders: 0,
        bytes: 0,
        skipped_names: [],
    };
}

/**
 * Copy every item into its own folder. Items of the search and starred
 * views can come from several folders: one request per folder.
 */
async function duplicate(target: ActionTarget): Promise<void> {
    if (duplicating || !target.items.length) {
        return;
    }

    duplicating = true;

    const groups = new Map<string | null, string[]>();

    for (const item of target.items) {
        const parent = parentOf(item, target);
        const ids = groups.get(parent) ?? [];

        ids.push(item.id);
        groups.set(parent, ids);
    }

    const toastId = toast.loading(t('copy.duplicating'));
    const total = emptySummary();
    let queued = false;
    let error: TransferError | null = null;

    for (const [parent, ids] of groups) {
        const outcome = await copyItems(ids, parent, {
            onConflict: 'keep_both',
        });

        if (outcome.status === 'done') {
            total.copied += outcome.summary.copied;
            total.renamed += outcome.summary.renamed;
            total.skipped += outcome.summary.skipped;
            total.files += outcome.summary.files;
            total.folders += outcome.summary.folders;
            total.bytes += outcome.summary.bytes;
        } else if (outcome.status === 'queued') {
            queued = true;
        } else if (outcome.status === 'error') {
            error = outcome;

            break;
        }
    }

    duplicating = false;

    if (error) {
        toast.error(copyErrorText(error), { id: toastId });
    } else if (queued && total.copied === 0) {
        toast.info(t('copy.queued'), { id: toastId });
    } else {
        toast.success(
            total.copied > 0
                ? t('copy.summary.duplicated', total.copied)
                : copySummaryText(total),
            {
                id: toastId,
                description: queued ? t('copy.queued') : undefined,
            },
        );
    }

    if (total.copied > 0 || error?.code === 'source_invalid') {
        target.files.selection.clear();
        router.reload({ only: ['items', 'storage'] });
    }
}

const actions: FileActionDef[] = [
    {
        key: 'copy',
        icon: 'file_copy',
        labelKey: 'copy.copyTo',
        group: 'organize',
        order: 35,
        placement: ['item', 'bulk'],
        run: ({ items, ui }) =>
            ui.open('move-copy', {
                ids: items.map((item) => item.id),
                mode: 'copy',
            }),
    },
    {
        key: 'duplicate',
        icon: 'content_copy',
        labelKey: 'copy.duplicate',
        group: 'organize',
        order: 36,
        placement: ['item', 'bulk'],
        // A copy lands beside the original: in a shared folder that takes
        // "Can edit".
        visible: ({ items, view, files }) =>
            items.every(isOwn) || (view === 'files' && files.canWrite.value),
        run: (target) => duplicate(target),
    },
];

export default actions;
