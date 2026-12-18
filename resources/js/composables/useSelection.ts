import { computed, ref, watch } from 'vue';
import type { Ref } from 'vue';

export interface Selectable {
    id: string;
}

/**
 * Standard file-manager multi-select: shift-click selects the contiguous
 * range from the last touched item, ctrl/cmd-click toggles a single item
 * on top of the existing selection. `items` must reflect the same order
 * the caller renders them in, since range selection walks that order.
 *
 * The anchor of a range is remembered by id, not by position: when the
 * list changes under it (an upload finished, items were removed) the range
 * still starts at the item that was clicked. After a change of the sort
 * order the caller drops it with resetAnchor(), because "from here to
 * there" means something else in the new order.
 *
 * The keyboard cursor (the item the arrow keys are on) lives here too. It
 * is independent of the selection: moving it selects nothing unless the
 * move extends the selection (Shift+arrow). It is kept by id as well; when
 * its item leaves the list (trashed, moved away) it goes to the item that
 * took that place, so a keyboard delete leaves it on the next item.
 * A click also puts the cursor on the clicked item (the keys continue from
 * there) but does not show it: `cursorShown` turns on with the keyboard
 * only, so mouse users never see a cursor outline.
 */
export interface CursorOptions {
    /** Select the range from the anchor to the new cursor (Shift+arrow). */
    extend?: boolean;
}

export function useSelection<T extends Selectable>(items: Ref<T[]>) {
    const selected = ref<Set<string>>(new Set());
    const anchorId = ref<string | null>(null);
    const cursorId = ref<string | null>(null);
    const cursorShown = ref(false);

    /** Position of the cursor in `items`, -1 when there is none. */
    const cursorIndex = computed(() => {
        const id = cursorId.value;

        return id === null
            ? -1
            : items.value.findIndex((item) => item.id === id);
    });

    // A new list (a reload after a change) keeps the cursor on its item. When
    // the item is gone the cursor takes the item now at its old position.
    watch(items, (list, previous) => {
        const id = cursorId.value;

        if (id === null || list.some((item) => item.id === id)) {
            return;
        }

        const before = previous?.findIndex((item) => item.id === id) ?? -1;

        cursorId.value =
            before === -1 || !list.length
                ? null
                : (list[Math.min(before, list.length - 1)]?.id ?? null);

        if (cursorId.value === null) {
            cursorShown.value = false;
        }
    });

    function isSelected(id: string): boolean {
        return selected.value.has(id);
    }

    function resetAnchor() {
        anchorId.value = null;
    }

    function clear() {
        selected.value = new Set();
        anchorId.value = null;
    }

    function selectAll() {
        selected.value = new Set(items.value.map((item) => item.id));
    }

    /** Hides the cursor (another listing, Escape with nothing selected). */
    function resetCursor() {
        cursorId.value = null;
        cursorShown.value = false;
    }

    /**
     * Puts the cursor on an item without touching the selection; `shown`
     * says whether it is drawn (keyboard) or not (pointer).
     */
    function placeCursor(id: string | null, shown = false) {
        cursorId.value = id;
        cursorShown.value = id !== null && shown;
    }

    /**
     * The second argument (the position of the item) is still accepted from
     * the callers that pass it; the anchor is the id.
     */
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    function toggle(id: string, _index?: number) {
        const next = new Set(selected.value);

        if (next.has(id)) {
            next.delete(id);
        } else {
            next.add(id);
        }

        selected.value = next;
        anchorId.value = id;
    }

    function selectRange(index: number) {
        // The anchor stays put across a chain of shift-clicks (like Explorer
        // / Finder): each one re-selects the range from the same anchor to
        // the newly clicked item, rather than replacing the selection with
        // a range from the *previous* shift-click. It only moves on
        // toggle() (a plain/ctrl click), or gets set here the first time if
        // nothing has been touched yet (or the anchor left the list).
        const list = items.value;
        const target = list[index];

        if (!target) {
            return;
        }

        let from =
            anchorId.value === null
                ? -1
                : list.findIndex((item) => item.id === anchorId.value);

        if (from === -1) {
            from = index;
            anchorId.value = target.id;
        }

        const [start, end] = from <= index ? [from, index] : [index, from];
        const next = new Set<string>();

        for (let i = start; i <= end; i++) {
            const item = list[i];

            if (item) {
                next.add(item.id);
            }
        }

        selected.value = next;
    }

    /**
     * Moves the cursor to the item at `index` (clamped to the list). A plain
     * move also makes that item the anchor, so a following Shift+arrow or
     * Shift+click starts from where the cursor is. With `extend` the anchor
     * stays and the selection becomes the range from it to the cursor.
     * Returns the id under the cursor, or null for an empty list.
     */
    function setCursor(index: number, { extend = false }: CursorOptions = {}) {
        const list = items.value;

        if (!list.length) {
            resetCursor();

            return null;
        }

        const target = Math.min(Math.max(index, 0), list.length - 1);
        const id = list[target].id;

        if (extend) {
            const anchorPresent =
                anchorId.value !== null &&
                list.some((item) => item.id === anchorId.value);

            if (!anchorPresent) {
                // Start the range at the item the cursor was on before.
                const from = cursorIndex.value;

                anchorId.value = from === -1 ? id : list[from].id;
            }

            cursorId.value = id;
            selectRange(target);
        } else {
            cursorId.value = id;
            anchorId.value = id;
        }

        cursorShown.value = true;

        return id;
    }

    /**
     * Moves the cursor by `delta` items. Without a cursor the first move
     * lands on the first item (forward) or the last one (backward).
     */
    function moveCursor(delta: number, options: CursorOptions = {}) {
        const length = items.value.length;

        if (!length) {
            return null;
        }

        const current = cursorIndex.value;
        const target =
            current === -1 ? (delta >= 0 ? 0 : length - 1) : current + delta;

        return setCursor(target, options);
    }

    /**
     * Call from an item's click handler. Returns true if the click was a
     * selection gesture (shift or ctrl/cmd) the caller should treat as
     * "consumed" — i.e. skip whatever a plain click would normally do
     * (navigate, open a preview, etc).
     */
    function handleClick(item: T, index: number, event: MouseEvent): boolean {
        // The keyboard continues from the item that was clicked.
        placeCursor(item.id);

        if (event.shiftKey) {
            selectRange(index);

            return true;
        }

        if (event.ctrlKey || event.metaKey) {
            toggle(item.id, index);

            return true;
        }

        return false;
    }

    return {
        selected,
        isSelected,
        toggle,
        clear,
        selectAll,
        selectRange,
        handleClick,
        resetAnchor,
        cursorId,
        cursorIndex,
        cursorShown,
        setCursor,
        moveCursor,
        placeCursor,
        resetCursor,
    };
}
