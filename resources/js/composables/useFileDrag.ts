import { router, usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref, shallowRef } from 'vue';
import { toast } from 'vue-sonner';
import type { DropTarget, FileContext } from '@/components/files/context';
import {
    announceCopy,
    announceMove,
    copyErrorText,
    copyItems,
    moveItems,
    transferErrorText,
} from '@/composables/useFileTransfer';
import { i18n } from '@/i18n';
import { canDo } from '@/lib/files';
import type { Breadcrumb, FileItem } from '@/lib/files';

/**
 * Moving (and, with Ctrl or Alt held, copying) items by dragging them onto
 * a folder of the listing or onto a breadcrumb entry. Desktop only: on a
 * touch screen nothing is draggable and the move/copy dialog is the way.
 *
 * - dragstart puts the ids being dragged (the whole selection when the
 *   dragged item is part of it) under DRAG_TYPE. During dragover only the
 *   types of a drag can be read, never its data: the custom type is what
 *   tells a listing drag apart from files dragged in from the desktop,
 *   which keep going to the "Drop to upload" handler.
 * - A folder reacts only when it is not one of the dragged items; the
 *   breadcrumb entry of the folder on screen is not a link and never
 *   reacts. The highlight is the data-drop-over attribute.
 * - A drop moves (or copies) at once. When names are taken there, nothing
 *   is changed and the move/copy dialog opens on its conflict step.
 *
 * Installed by files/behaviors/drag-move.ts through files.registerDrag().
 */

/** MIME type of a drag that started on items of the listing. */
export const DRAG_TYPE = 'application/x-tidebox-items';

interface ActiveDrag {
    ids: string[];
    /** The folder the items were dragged from (null = the root). */
    from: string | null;
}

// Read through the instance on every call: the locale can change.
const t = (key: string, named: Record<string, unknown> = {}, n?: number) =>
    n === undefined ? i18n.global.t(key, named) : i18n.global.t(key, named, n);

function targetKey(target: DropTarget): string {
    return `${target.kind}:${target.id ?? 'root'}`;
}

function carriesItems(event: DragEvent): boolean {
    const types = event.dataTransfer?.types;

    return !!types && Array.from(types).includes(DRAG_TYPE);
}

/** Ctrl (Windows, Linux) or Alt / Option (macOS) asks for a copy. */
function wantsCopy(event: DragEvent): boolean {
    return event.ctrlKey || event.altKey;
}

function themeColor(name: string, fallback: string): string {
    const value = getComputedStyle(document.documentElement)
        .getPropertyValue(name)
        .trim();

    return value || fallback;
}

/**
 * A small "3 items" label as the drag image of a multi-item drag, so it
 * is clear that the whole selection moves and not only the card under
 * the pointer. The element only has to exist while setDragImage() runs.
 */
function setCountImage(event: DragEvent, count: number): void {
    const transfer = event.dataTransfer;

    if (!transfer || typeof transfer.setDragImage !== 'function') {
        return;
    }

    const label = document.createElement('div');

    label.textContent = t('transfer.drag.count', { n: count }, count);
    label.setAttribute('aria-hidden', 'true');
    Object.assign(label.style, {
        position: 'fixed',
        top: '-1000px',
        left: '-1000px',
        padding: '6px 12px',
        borderRadius: '9999px',
        font: '600 13px system-ui, sans-serif',
        color: themeColor('--color-on-primary', '#ffffff'),
        background: themeColor('--color-primary', '#1a56db'),
        boxShadow: '0 4px 12px rgba(0, 0, 0, 0.25)',
        whiteSpace: 'nowrap',
        pointerEvents: 'none',
    });
    document.body.appendChild(label);
    transfer.setDragImage(label, -12, -12);
    window.setTimeout(() => label.remove(), 0);
}

export function useFileDrag(files: FileContext): void {
    const page = usePage();

    /**
     * The drag in progress, started in this page. Plain state: changing
     * the page while dragstart runs can cancel the drag in Chrome, so the
     * look of the dragged items follows a tick later (draggingIds).
     */
    let active: ActiveDrag | null = null;
    const draggingIds = shallowRef<ReadonlySet<string>>(new Set());
    let styleTimer: number | undefined;
    /** Key of the drop target under the pointer. */
    const overKey = ref<string | null>(null);
    /** A drop is being carried out; new drops wait for it. */
    const pending = ref(false);

    // Desktop only: a fine pointer that can hover. A touch screen with a
    // mouse attached counts as a desktop.
    const finePointer = ref(false);
    let pointerQuery: MediaQueryList | null = null;

    function onPointerChange() {
        finePointer.value = pointerQuery?.matches ?? false;
    }

    function reset() {
        window.clearTimeout(styleTimer);
        active = null;
        overKey.value = null;

        if (draggingIds.value.size) {
            draggingIds.value = new Set();
        }
    }

    /** The ids a drag of this item takes along, in listing order. */
    function draggedIds(item: FileItem): string[] {
        const selected = files.selection.selected.value;

        if (selected.size > 1 && selected.has(item.id)) {
            return files.selectedItems.value.map((entry) => entry.id);
        }

        return [item.id];
    }

    function onDragStart(event: DragEvent, item: FileItem) {
        const transfer = event.dataTransfer;

        if (!transfer || files.renamingId.value) {
            event.preventDefault();

            return;
        }

        const ids = draggedIds(item);

        files.closeContext();
        transfer.effectAllowed = 'copyMove';
        // Only the custom type: plain text or a URL would let the browser
        // drop the drag into a text field or open it as a link.
        transfer.setData(DRAG_TYPE, JSON.stringify(ids));

        if (ids.length > 1) {
            setCountImage(event, ids.length);
        }

        active = { ids, from: files.folder.value?.id ?? null };

        window.clearTimeout(styleTimer);
        styleTimer = window.setTimeout(() => {
            if (active) {
                draggingIds.value = new Set(active.ids);
            }
        }, 0);
    }

    /** Whether a drag over this target may end in a drop on it. */
    function accepts(target: DropTarget): boolean {
        const drag = active;

        if (!drag || pending.value || !files.isFilesView.value) {
            return false;
        }

        if (target.id !== null && drag.ids.includes(target.id)) {
            return false;
        }

        // In a folder someone shared, items move only within it: never to
        // "Shared with me" or the user's own files.
        if (files.folder.value?.can && target.id === null) {
            return false;
        }

        // The folder the items are in already: nothing to do there.
        return target.id !== drag.from;
    }

    function onDragOver(event: DragEvent, target: DropTarget) {
        if (!carriesItems(event) || !accepts(target)) {
            return;
        }

        // Claiming the event is what allows the drop.
        event.preventDefault();
        event.stopPropagation();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = wantsCopy(event) ? 'copy' : 'move';
        }

        overKey.value = targetKey(target);
    }

    function onDragLeave(event: DragEvent, target: DropTarget) {
        const key = targetKey(target);

        if (overKey.value !== key) {
            return;
        }

        // Leaving for an element inside the target is not leaving it.
        const element = event.currentTarget;
        const next = event.relatedTarget;

        if (
            element instanceof Node &&
            next instanceof Node &&
            element.contains(next)
        ) {
            return;
        }

        overKey.value = null;
    }

    /** The name of a drop target, for the dialog's conflict step. */
    function targetName(target: DropTarget): string {
        if (target.id === null) {
            return t('files.myFiles');
        }

        if (target.kind === 'folder') {
            const folder = files.items.value.find(
                (item) => item.id === target.id,
            );

            if (folder) {
                return folder.name;
            }
        }

        const crumbs = (page.props.breadcrumbs ?? []) as Breadcrumb[];

        return crumbs.find((crumb) => crumb.id === target.id)?.name ?? '';
    }

    async function onDrop(event: DragEvent, target: DropTarget) {
        if (!carriesItems(event) || !accepts(target)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const ids = active?.ids ?? [];
        const copying = wantsCopy(event);

        reset();

        if (!ids.length) {
            return;
        }

        pending.value = true;

        const name = targetName(target);
        const toastId = toast.loading(
            t(
                copying ? 'transfer.drag.copying' : 'transfer.drag.moving',
                { n: ids.length, name },
                ids.length,
            ),
        );

        try {
            if (copying) {
                await copyTo(ids, target, name, toastId);
            } else {
                await moveTo(ids, target, name, toastId);
            }
        } finally {
            pending.value = false;
        }
    }

    function refresh() {
        files.selection.clear();
        router.reload({ only: ['items', 'storage'] });
    }

    /** Names are taken: ask in the dialog, nothing has changed yet. */
    function askAboutConflicts(
        ids: string[],
        target: DropTarget,
        name: string,
        mode: 'move' | 'copy',
        conflicts: unknown[],
        toastId: string | number,
    ) {
        toast.dismiss(toastId);
        files.ui.open('move-copy', {
            ids,
            mode,
            target: { id: target.id, name },
            conflicts,
        });
    }

    async function moveTo(
        ids: string[],
        target: DropTarget,
        name: string,
        toastId: string | number,
    ) {
        const outcome = await moveItems(ids, target.id, {
            onConflict: 'fail',
        });

        if (outcome.status === 'done') {
            announceMove(outcome.summary, toastId);
            refresh();

            return;
        }

        if (outcome.status === 'conflict') {
            askAboutConflicts(
                ids,
                target,
                name,
                'move',
                outcome.conflicts,
                toastId,
            );

            return;
        }

        toast.error(transferErrorText(outcome), { id: toastId });

        // An item or the folder is gone: show what is there now.
        if (
            outcome.code === 'source_invalid' ||
            outcome.code === 'parent_invalid'
        ) {
            router.reload({ only: ['items', 'storage'] });
        }
    }

    async function copyTo(
        ids: string[],
        target: DropTarget,
        name: string,
        toastId: string | number,
    ) {
        const outcome = await copyItems(ids, target.id, {
            onConflict: 'fail',
        });

        if (outcome.status === 'done') {
            announceCopy(outcome.summary, toastId);
            refresh();

            return;
        }

        if (outcome.status === 'queued') {
            toast.info(t('copy.queued'), { id: toastId });
            files.selection.clear();

            return;
        }

        if (outcome.status === 'conflict') {
            askAboutConflicts(
                ids,
                target,
                name,
                'copy',
                outcome.conflicts,
                toastId,
            );

            return;
        }

        toast.error(copyErrorText(outcome), { id: toastId });

        if (
            outcome.code === 'source_invalid' ||
            outcome.code === 'parent_invalid'
        ) {
            router.reload({ only: ['items', 'storage'] });
        }
    }

    // The source element can leave the page during the drag (the listing
    // reloaded): its dragend then never comes, so the window listens too.
    function onWindowDragEnd() {
        reset();
    }

    onMounted(() => {
        if (typeof window.matchMedia === 'function') {
            pointerQuery = window.matchMedia(
                '(hover: hover) and (pointer: fine)',
            );
            onPointerChange();
            pointerQuery.addEventListener('change', onPointerChange);
        }

        window.addEventListener('dragend', onWindowDragEnd);
        window.addEventListener('drop', onWindowDragEnd);
    });

    const unregister = files.registerDrag({
        itemProps(item) {
            if (
                !files.isFilesView.value ||
                !finePointer.value ||
                !canDo(item, 'move')
            ) {
                return {};
            }

            return {
                // An item being renamed is not draggable: the mouse has to
                // be able to select text in its field.
                draggable: files.renamingId.value !== item.id,
                'data-dragging': draggingIds.value.has(item.id)
                    ? ''
                    : undefined,
                onDragstart: (event: DragEvent) => onDragStart(event, item),
                onDragend: reset,
            };
        },
        dropTargetProps(target) {
            if (!files.isFilesView.value || !finePointer.value) {
                return {};
            }

            return {
                'data-drop-target': target.kind,
                'data-drop-over':
                    overKey.value === targetKey(target) ? '' : undefined,
                onDragenter: (event: DragEvent) => onDragOver(event, target),
                onDragover: (event: DragEvent) => onDragOver(event, target),
                onDragleave: (event: DragEvent) => onDragLeave(event, target),
                onDrop: (event: DragEvent) => void onDrop(event, target),
            };
        },
    });

    onUnmounted(() => {
        unregister();
        pointerQuery?.removeEventListener('change', onPointerChange);
        window.removeEventListener('dragend', onWindowDragEnd);
        window.removeEventListener('drop', onWindowDragEnd);
    });
}
