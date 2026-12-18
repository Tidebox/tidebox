import { router } from '@inertiajs/vue3';
import { nextTick, onMounted, onUnmounted } from 'vue';
import type { FileContext } from '@/components/files/context';
import type { FileUi } from '@/composables/useFileUi';
import type { RenderWindow } from '@/composables/useRenderWindow';
import type { FileItem } from '@/lib/files';

/**
 * Keyboard operation of the files page: one keydown listener on the
 * document, installed by pages/files/Index.vue.
 *
 *   ArrowDown / ArrowUp      next / previous row (in the grid: the item
 *                            directly below / above)
 *   ArrowLeft / ArrowRight   previous / next item (grid only)
 *   Home / End               first / last item
 *   Shift + any of these     extends the selection from the anchor
 *   Space                    selects or deselects the cursor item
 *   Enter                    opens the folder / previews the file
 *   Ctrl/Cmd + A             selects every item of the listing
 *   Delete, Cmd + Backspace  moves the selection (or the cursor item) to
 *                            the trash; the message offers Undo
 *   F2                       renames the cursor item
 *   Escape                   closes the menu, then the dialog in front,
 *                            then clears the selection, then the cursor
 *   ?                        shows the list of shortcuts
 *                            (files/overlays/shortcuts.vue)
 *
 * The keys are left alone while the owner types (inputs, text areas,
 * selects, contenteditable such as the code editor), during an IME
 * composition, inside widgets with keys of their own (menus, the folder
 * tree, sliders) and while any dialog other than the preview is open. In
 * the preview only Escape and ? are handled here: its own handler moves to
 * the previous / next file. A key that is not handled keeps its default
 * (no preventDefault), so browser and screen-reader shortcuts still work.
 */

export const SHORTCUTS_OVERLAY = 'shortcuts';

const PREVIEW = 'preview';

/** Widgets that handle the arrow keys (and friends) themselves. */
const OWN_KEYS =
    '[role="menu"], [role="menubar"], [role="listbox"], [role="tree"], [role="slider"], [role="tablist"], [role="radiogroup"], [role="combobox"], [role="spinbutton"]';

/** Elements whose Enter / Space the browser turns into a click. */
const ACTIVATES =
    'button, a[href], summary, label, [role="button"], [role="checkbox"], [role="link"], [role="switch"], [role="option"], [role="menuitem"], [role="tab"]';

/** Dialog-like elements anywhere in the document. */
const DIALOGS = '[role="dialog"], [role="alertdialog"], [aria-modal="true"]';

/** How long a keyboard delete blocks the next one at most. */
const TRASH_GUARD_MS = 15_000;

export interface FileKeyboardOptions {
    files: FileContext;
    ui: FileUi;
    renderWindow: RenderWindow<FileItem>;
}

/** macOS, iOS and iPadOS: Cmd instead of Ctrl, Cmd+Backspace deletes. */
export function isApplePlatform(): boolean {
    if (typeof navigator === 'undefined') {
        return false;
    }

    const nav = navigator as Navigator & {
        userAgentData?: { platform?: string };
    };
    const platform = nav.userAgentData?.platform || nav.platform || '';

    return /mac|iphone|ipad|ipod/i.test(platform);
}

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

function within(target: EventTarget | null, selector: string): boolean {
    return target instanceof Element && target.closest(selector) !== null;
}

/**
 * True while a dialog is open that is not the preview itself: a dialog of
 * the overlay stack (share, versions, move / copy, shortcuts...) or one
 * outside it (upload conflict, new file, confirmations in the editor).
 */
function foreignDialogOpen(ui: FileUi): boolean {
    const top = ui.top.value;

    if (top && top.name !== PREVIEW) {
        return true;
    }

    const preview = document.querySelector(
        `[data-overlay="${PREVIEW}"] [role="dialog"]`,
    );

    return Array.from(document.querySelectorAll(DIALOGS)).some(
        (element) => element !== preview,
    );
}

/**
 * Number of columns of the grid part (folder band or file tiles) that
 * holds the given item, as laid out now: read from the resolved track
 * list, or counted from the first row when that is not available.
 */
function gridColumns(id: string | undefined): number {
    const match = id ? `[data-file-id="${CSS.escape(id)}"]` : '[data-file-id]';
    const first =
        document.querySelector<HTMLElement>(`[data-files-grid] ${match}`) ??
        document.querySelector<HTMLElement>('[data-files-grid] [data-file-id]');
    const container = first?.parentElement;

    if (!first || !container) {
        return 1;
    }

    const tracks = getComputedStyle(container)
        .gridTemplateColumns.split(/\s+/)
        .filter((track) => track !== '' && track !== 'none');

    if (tracks.length > 0) {
        return tracks.length;
    }

    const top = first.getBoundingClientRect().top;
    let columns = 0;

    for (const element of Array.from(container.children)) {
        if (Math.abs(element.getBoundingClientRect().top - top) > 2) {
            break;
        }

        columns++;
    }

    return Math.max(1, columns);
}

/**
 * The rendered grid item directly above or below the given one, by
 * position on screen: the nearest row in that direction, and in it the
 * item whose centre is closest horizontally. This crosses between the
 * folder band and the file tiles, whose columns differ. Null when the
 * item is not rendered or nothing is rendered in that direction.
 */
function gridNeighbour(id: string, down: boolean): string | null {
    const nodes = Array.from(
        document.querySelectorAll<HTMLElement>(
            '[data-files-grid] [data-file-id]',
        ),
    );
    const here = nodes.find((node) => node.dataset.fileId === id);

    if (!here) {
        return null;
    }

    const from = here.getBoundingClientRect();
    const centre = from.left + from.width / 2;
    let rowEdge: number | null = null;
    let best: HTMLElement | null = null;
    let bestDistance = Infinity;

    for (const node of nodes) {
        const box = node.getBoundingClientRect();
        const middle = box.top + box.height / 2;

        if (down ? middle <= from.bottom : middle >= from.top) {
            continue;
        }

        const edge = down ? box.top : box.bottom;
        const distance = Math.abs(box.left + box.width / 2 - centre);
        const sameRow: boolean =
            rowEdge !== null && Math.abs(edge - rowEdge) <= 2;
        const nearerRow: boolean =
            rowEdge === null ||
            (down ? edge < rowEdge - 2 : edge > rowEdge + 2);

        if (nearerRow || (sameRow && distance < bestDistance)) {
            rowEdge = nearerRow ? edge : rowEdge;
            best = node;
            bestDistance = distance;
        }
    }

    return best?.dataset.fileId ?? null;
}

export function useFileKeyboard({
    files,
    ui,
    renderWindow,
}: FileKeyboardOptions): void {
    const selection = files.selection;
    const apple = isApplePlatform();

    /** A keyboard delete is still on its way to the server. */
    let trashPending = false;
    let stopTrashWatch: (() => void) | null = null;
    let trashTimer: number | null = null;

    function releaseTrash(): void {
        trashPending = false;
        stopTrashWatch?.();
        stopTrashWatch = null;

        if (trashTimer !== null) {
            window.clearTimeout(trashTimer);
            trashTimer = null;
        }
    }

    function cursorItem(): FileItem | null {
        const index = selection.cursorIndex.value;

        return index === -1 ? null : (files.items.value[index] ?? null);
    }

    /**
     * The item Enter and F2 act on: the cursor drawn by the keyboard, else
     * the only selected item, else the item clicked last (the cursor that a
     * click placed without drawing it).
     */
    function singleTarget(): FileItem | null {
        const cursor = cursorItem();

        if (cursor && selection.cursorShown.value) {
            return cursor;
        }

        const selected = files.selectedItems.value;

        return selected.length === 1 ? selected[0] : cursor;
    }

    function indexOf(item: FileItem): number {
        return files.items.value.findIndex(
            (candidate) => candidate.id === item.id,
        );
    }

    /** Renders the item if it is past the rendered part, then shows it. */
    function reveal(index: number): void {
        if (index < 0) {
            return;
        }

        renderWindow.reveal(index);

        const id = files.items.value[index]?.id;

        if (!id) {
            return;
        }

        void nextTick(() => {
            const match = `[data-file-id="${CSS.escape(id)}"]`;

            document
                .querySelector(
                    `[data-files-grid] ${match}, [data-files-list] ${match}`,
                )
                ?.scrollIntoView({ block: 'nearest' });
        });
    }

    /**
     * After the cursor moved, a focused button or link would take the next
     * Space / Enter for itself (a click on it): the focus leaves it so those
     * keys reach the cursor item.
     */
    function releaseFocus(): void {
        const active = document.activeElement;

        if (
            active instanceof HTMLElement &&
            active !== document.body &&
            !isTyping(active) &&
            active.closest(ACTIVATES) !== null
        ) {
            active.blur();
        }
    }

    /**
     * Index the cursor goes to for an arrow / Home / End key, or null when
     * the key does not apply to this layout.
     */
    function targetIndex(key: string): number | null {
        const length = files.items.value.length;
        const current = selection.cursorIndex.value;
        const grid = files.viewMode.value === 'grid';

        if (key === 'Home') {
            return 0;
        }

        if (key === 'End') {
            return length - 1;
        }

        if (!grid && (key === 'ArrowLeft' || key === 'ArrowRight')) {
            return null;
        }

        // No cursor yet: forward keys start at the first item, backward
        // keys at the last one.
        if (current === -1) {
            return key === 'ArrowDown' || key === 'ArrowRight' ? 0 : length - 1;
        }

        if (key === 'ArrowLeft') {
            return Math.max(0, current - 1);
        }

        if (key === 'ArrowRight') {
            return Math.min(length - 1, current + 1);
        }

        // In the grid, the item on screen above / below (the folder band and
        // the file tiles have different columns). Past the rendered part,
        // the same column further on in the listing.
        if (grid) {
            const id = files.items.value[current]?.id;
            const neighbour = id
                ? gridNeighbour(id, key === 'ArrowDown')
                : null;

            if (neighbour !== null) {
                const index = files.items.value.findIndex(
                    (item) => item.id === neighbour,
                );

                if (index !== -1) {
                    return index;
                }
            }

            // Nothing on screen that way: the cursor is on the first row,
            // or on the last one of a listing that is wholly rendered.
            if (key === 'ArrowUp' || !renderWindow.hasMore.value) {
                return current;
            }
        }

        const step = grid ? gridColumns(files.items.value[current]?.id) : 1;

        if (key === 'ArrowUp') {
            return current - step >= 0 ? current - step : current;
        }

        // ArrowDown: the item directly below. In a last row that is not
        // full there may be none: then the last item, if it is on a later
        // row than the cursor.
        if (current + step < length) {
            return current + step;
        }

        const lastRow = Math.floor((length - 1) / step);

        return lastRow > Math.floor(current / step) ? length - 1 : current;
    }

    function moveCursor(event: KeyboardEvent): boolean {
        const index = targetIndex(event.key);

        if (index === null) {
            return false;
        }

        selection.setCursor(index, { extend: event.shiftKey });
        releaseFocus();
        reveal(selection.cursorIndex.value);

        return true;
    }

    function toggleCursor(): boolean {
        const item = cursorItem();

        if (!item) {
            return false;
        }

        selection.toggle(item.id, selection.cursorIndex.value);
        selection.placeCursor(item.id, true);
        reveal(selection.cursorIndex.value);

        return true;
    }

    function openTarget(): boolean {
        const item = singleTarget();

        if (!item) {
            return false;
        }

        files.openItem(item);

        return true;
    }

    function renameTarget(): boolean {
        const item = singleTarget();

        if (!item) {
            return false;
        }

        const rename = files
            .actions('item', [item])
            .find((action) => action.key === 'rename');

        if (!rename) {
            return false;
        }

        // The field appears in the item: it must be rendered and in view.
        selection.placeCursor(item.id, true);
        reveal(indexOf(item));
        rename.run();

        return true;
    }

    function trashTargets(): boolean {
        // The selection, else the cursor item, but only a cursor the owner
        // can see: the item clicked last is not deleted by surprise.
        const selected = files.selectedItems.value;
        const cursor = selection.cursorShown.value ? cursorItem() : null;
        const targets = selected.length > 0 ? selected : cursor ? [cursor] : [];

        if (!targets.length) {
            return false;
        }

        // The same items once more while the first request is still out:
        // swallowed, so a double press does not post twice (a second post
        // would cancel the first visit and with it its Undo message).
        if (trashPending) {
            return true;
        }

        const trash = files
            .actions(targets.length > 1 ? 'bulk' : 'item', targets)
            .find((action) => action.key === 'trash');

        if (!trash) {
            return false;
        }

        trashPending = true;
        stopTrashWatch = router.on('finish', (event) => {
            const visit = event.detail.visit;

            if (
                visit.method === 'post' &&
                visit.url.pathname === '/files/bulk'
            ) {
                releaseTrash();
            }
        });
        trashTimer = window.setTimeout(releaseTrash, TRASH_GUARD_MS);

        // The action posts the delete and shows "N items moved to trash"
        // with Undo (files/actions/core.ts).
        trash.run();

        return true;
    }

    function onEscape(event: KeyboardEvent): void {
        if (event.isComposing) {
            return;
        }

        // Escape closes one thing at a time: the menu, then the dialog in
        // front, then the selection, then the cursor.
        if (files.contextMenu.value) {
            files.closeContext();
        } else if (
            within(
                event.target,
                '[role="menu"], [role="listbox"], [data-reka-popper-content-wrapper]',
            )
        ) {
            // That menu, list or picker handles the key; nothing else
            // closes with it.
        } else if (ui.hasOverlay.value) {
            void ui.close();
        } else if (foreignDialogOpen(ui) || isTyping(event.target)) {
            // A dialog outside the overlay stack closes itself; a field
            // keeps its own Escape.
        } else if (selection.selected.value.size > 0) {
            selection.clear();
        } else if (selection.cursorId.value !== null) {
            selection.resetCursor();
        }
    }

    /** Runs the shortcut; true when the key was handled. */
    function handle(event: KeyboardEvent): boolean {
        const { key } = event;
        const command = event.ctrlKey || event.metaKey;

        // "?" (Shift+/ or Shift+' depending on the layout) toggles the
        // list, also over the preview.
        if (key === '?' && !command && !event.altKey) {
            if (event.repeat) {
                return true;
            }

            if (ui.top.value?.name === SHORTCUTS_OVERLAY) {
                void ui.close();

                return true;
            }

            if (foreignDialogOpen(ui)) {
                return false;
            }

            ui.open(SHORTCUTS_OVERLAY);

            return true;
        }

        // Over the preview the keys belong to the preview.
        if (ui.hasOverlay.value || foreignDialogOpen(ui)) {
            return false;
        }

        // An open menu or a rename in progress keeps the keys.
        if (files.contextMenu.value || files.renamingId.value !== null) {
            return false;
        }

        const items = files.items.value;

        if (!items.length) {
            return false;
        }

        // Ctrl / Cmd + A: every item, not the text of the page.
        if (
            command &&
            !event.altKey &&
            !event.shiftKey &&
            key.toLowerCase() === 'a'
        ) {
            if (!event.repeat) {
                selection.selectAll();
            }

            return true;
        }

        // Cmd + Backspace: the Finder's "move to trash".
        if (
            key === 'Backspace' &&
            event.metaKey &&
            !event.ctrlKey &&
            !event.altKey &&
            !event.shiftKey &&
            apple
        ) {
            return event.repeat ? true : trashTargets();
        }

        // Everything below is without Ctrl, Cmd and Alt (Alt+arrows is the
        // browser's back / forward).
        if (command || event.altKey) {
            return false;
        }

        switch (key) {
            case 'ArrowDown':
            case 'ArrowUp':
            case 'ArrowLeft':
            case 'ArrowRight':
            case 'Home':
            case 'End':
                return moveCursor(event);
        }

        if (event.shiftKey) {
            return false;
        }

        // Enter and Space on a focused button or link are its click.
        const activates = within(event.target, ACTIVATES);

        switch (key) {
            case ' ':
                return activates || event.repeat ? false : toggleCursor();
            case 'Enter':
                return activates || event.repeat ? false : openTarget();
            case 'Delete':
                return event.repeat ? true : trashTargets();
            case 'F2':
                return event.repeat ? true : renameTarget();
        }

        return false;
    }

    function onKeydown(event: KeyboardEvent): void {
        if (event.defaultPrevented) {
            return;
        }

        if (event.key === 'Escape') {
            onEscape(event);

            return;
        }

        if (
            event.isComposing ||
            event.keyCode === 229 ||
            isTyping(event.target) ||
            within(event.target, OWN_KEYS)
        ) {
            return;
        }

        if (handle(event)) {
            event.preventDefault();
        }
    }

    onMounted(() => document.addEventListener('keydown', onKeydown));

    onUnmounted(() => {
        document.removeEventListener('keydown', onKeydown);
        releaseTrash();
    });
}
