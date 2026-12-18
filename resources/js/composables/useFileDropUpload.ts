import { onMounted, onUnmounted, ref } from 'vue';
import type { Ref } from 'vue';
import { toast } from 'vue-sonner';
import type { UploadEntry } from '@/composables/useUpload';
import { i18n } from '@/i18n';
import {
    collectDropped,
    foldersToEnsure,
    withoutOsJunk,
} from '@/lib/dropEntries';
import type { CollectedDrop } from '@/lib/dropEntries';

/** What a drop carried, folders read down to their files. */
export interface DroppedItems {
    /** Every file, with its folder path for files inside dropped folders. */
    entries: UploadEntry[];
    /** Dropped folders (and folders inside them) that hold nothing. */
    emptyFolders: string[];
    /** Files or folders the browser would not let us read. */
    unreadable: number;
    /** OS files left out (.DS_Store, Thumbs.db, desktop.ini). */
    skipped: number;
}

export interface FileDropOptions {
    /**
     * Whether a drop uploads right now: the folder listing, with no dialog
     * in front of it. Asked again on every event.
     */
    enabled: () => boolean;
    /** The folder a drop goes to, read at the moment of the drop. */
    target: () => string | null;
    /**
     * Called with what was dropped and the folder it was dropped on (read
     * when the drop happened: reading folders takes a moment, and the
     * user may have moved on meanwhile).
     */
    onDrop: (dropped: DroppedItems, target: string | null) => void;
}

export interface FileDropUpload {
    /** True while files are dragged over the window and a drop would upload. */
    active: Readonly<Ref<boolean>>;
}

/** A drag that carries files from the desktop (not text, links or items). */
function carriesFiles(event: DragEvent): boolean {
    const types = event.dataTransfer?.types;

    return !!types && Array.from(types).includes('Files');
}

/** Reading a dropped folder that takes longer than this shows a notice. */
const READING_NOTICE_AFTER = 400;

/**
 * Upload by dropping files anywhere on the window.
 *
 * - `active` (the "Drop to upload" overlay) is set only while the drag
 *   carries files and `enabled()` is true, so dragging text, a link or a
 *   listing item never shows it, nor does any drag over the starred and
 *   search views.
 * - A file dropped while uploads are not possible is swallowed instead of
 *   being opened by the browser, which would replace the app.
 * - Dropped folders are uploaded with their structure (lib/dropEntries):
 *   every file keeps its folder path, and folders that end up with no
 *   file in them (empty ones, or ones that only held OS files) are
 *   reported so they can be made by path.
 * - OS files (.DS_Store, Thumbs.db, desktop.ini) are left out, with a
 *   notice saying how many.
 * - Re-dropping a folder that was uploaded before merges into it: taken
 *   names follow the choice made in the conflict dialog, and files that
 *   did not change are reported as unchanged.
 */
export function useFileDropUpload(options: FileDropOptions): FileDropUpload {
    const active = ref(false);
    // dragenter / dragleave fire for every element the pointer crosses.
    let depth = 0;

    function reset() {
        depth = 0;
        active.value = false;
    }

    function onDragEnter(event: DragEvent) {
        if (!carriesFiles(event)) {
            return;
        }

        depth++;
        active.value = options.enabled();
    }

    function onDragOver(event: DragEvent) {
        if (!carriesFiles(event)) {
            return;
        }

        const enabled = options.enabled();

        // Always claim the event: an unclaimed file drop navigates away.
        event.preventDefault();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = enabled ? 'copy' : 'none';
        }

        active.value = enabled;
    }

    function onDragLeave(event: DragEvent) {
        if (!carriesFiles(event)) {
            return;
        }

        depth = Math.max(0, depth - 1);

        // The second test catches the pointer leaving the window when the
        // enter / leave pairs got out of step.
        const outside =
            event.relatedTarget === null &&
            (event.clientX <= 0 ||
                event.clientY <= 0 ||
                event.clientX >= window.innerWidth ||
                event.clientY >= window.innerHeight);

        if (depth === 0 || outside) {
            reset();
        }
    }

    function onDrop(event: DragEvent) {
        if (!carriesFiles(event)) {
            return;
        }

        event.preventDefault();
        reset();

        if (!options.enabled() || !event.dataTransfer) {
            return;
        }

        const target = options.target();
        // The item list is only readable during this event: collectDropped
        // takes the entries now and reads the folders afterwards.
        const collecting = collectDropped(event.dataTransfer);

        void finish(collecting, target);
    }

    async function finish(
        collecting: Promise<CollectedDrop>,
        target: string | null,
    ): Promise<void> {
        // A folder of thousands of files takes a moment to read.
        let notice: string | number | null = null;
        const timer = window.setTimeout(() => {
            notice = toast.loading(i18n.global.t('folderUpload.reading'));
        }, READING_NOTICE_AFTER);

        let collected: CollectedDrop;

        try {
            collected = await collecting;
        } catch {
            toast.error(i18n.global.t('folderUpload.readFailed'));

            return;
        } finally {
            window.clearTimeout(timer);

            if (notice !== null) {
                toast.dismiss(notice);
            }
        }

        const { kept, skipped } = withoutOsJunk(collected.sources);
        const dropped: DroppedItems = {
            entries: kept.map(({ file, relativePath }) => ({
                file,
                relativePath,
            })),
            emptyFolders: foldersToEnsure(collected.dirs, kept),
            unreadable: collected.unreadable,
            skipped,
        };

        if (skipped > 0) {
            toast.info(i18n.global.t('folderUpload.junkSkipped', skipped));
        }

        if (
            dropped.entries.length ||
            dropped.emptyFolders.length ||
            dropped.unreadable
        ) {
            options.onDrop(dropped, target);
        }
    }

    onMounted(() => {
        window.addEventListener('dragenter', onDragEnter);
        window.addEventListener('dragover', onDragOver);
        window.addEventListener('dragleave', onDragLeave);
        window.addEventListener('drop', onDrop);
        window.addEventListener('dragend', reset);
    });

    onUnmounted(() => {
        window.removeEventListener('dragenter', onDragEnter);
        window.removeEventListener('dragover', onDragOver);
        window.removeEventListener('dragleave', onDragLeave);
        window.removeEventListener('drop', onDrop);
        window.removeEventListener('dragend', reset);
    });

    return { active };
}
