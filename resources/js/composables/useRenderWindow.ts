import { router } from '@inertiajs/vue3';
import {
    computed,
    inject,
    nextTick,
    onBeforeUnmount,
    provide,
    readonly,
    ref,
    watch,
} from 'vue';
import type { ComputedRef, InjectionKey, Ref } from 'vue';

/**
 * Incremental rendering of a long listing. The page holds the whole folder
 * (selection, shift ranges, preview previous / next and select-all work on
 * all of it), but only the first `count` items are in the DOM. `count`
 * starts at one step and grows by a step whenever the sentinel element at
 * the end of the listing comes near the visible area.
 *
 *   // page setup
 *   const renderWindow = createRenderWindow({
 *       items: () => files.items.value,
 *       resetKey: () => folderId,
 *   });
 *
 *   // listing component
 *   const renderWindow = useRenderWindow<FileItem>();
 *   useRenderSentinel(renderWindow, useTemplateRef<HTMLElement>('sentinel'));
 *
 *   <Row v-for="(item, i) in renderWindow.visible.value" :index="i" ... />
 *   <div v-if="renderWindow.hasMore.value" ref="sentinel" />
 *
 * `visible` is a prefix of `items`, so the index of a rendered item is its
 * index in the full list.
 *
 * Upgrade path if real folders need it: after scrolling to the end every
 * item is in the DOM. A virtual list (VueUse useVirtualList on the
 * div-based list) would keep it bounded.
 */

export const RENDER_STEP = 200;

/** Start growing this many pixels before the sentinel is on screen. */
const LOOKAHEAD_PX = 800;

/** Key of the count in the Inertia history entry (Back restores it). */
const REMEMBER_KEY = 'files.renderWindow';

/** The count is stored this long after the window last grew. */
const REMEMBER_DELAY_MS = 300;

export interface RenderWindow<T> {
    /** The items to render: the first `count` of the listing. */
    visible: ComputedRef<T[]>;
    count: Readonly<Ref<number>>;
    total: ComputedRef<number>;
    /** True while part of the listing is not rendered yet. */
    hasMore: ComputedRef<boolean>;
    /** Renders one more step. */
    more: () => void;
    /** Grows the window until the item at `index` is rendered. */
    reveal: (index: number) => void;
    /**
     * Watches the element that marks the end of the rendered part and grows
     * the window when it comes near the visible area. Returns the function
     * that stops watching. Components use useRenderSentinel() instead.
     */
    observe: (element: Element) => () => void;
}

export interface RenderWindowOptions<T> {
    items: () => T[];
    /** The window starts over when this value changes (another folder). */
    resetKey?: () => unknown;
    step?: number;
}

const windowKey: InjectionKey<RenderWindow<unknown>> = Symbol(
    'tidebox-render-window',
);

interface Remembered {
    /** The listing the count belongs to (the reset key as text). */
    key: string;
    count: number;
}

/**
 * The count stored in the history entry being shown, or one step. Inertia
 * also hands out the state of the entry the browser session started with
 * when the current entry has none, so the stored listing must match.
 */
function restoredCount(key: string, step: number): number {
    try {
        const value = router.restore(REMEMBER_KEY) as
            | Partial<Remembered>
            | undefined;

        if (
            value &&
            typeof value === 'object' &&
            value.key === key &&
            typeof value.count === 'number' &&
            Number.isFinite(value.count)
        ) {
            return Math.max(step, Math.floor(value.count));
        }
    } catch {
        // No readable history state: start with one step.
    }

    return step;
}

/** Nearest ancestor that scrolls: the observer measures against it. */
function scrollParent(element: Element): Element | null {
    for (
        let node = element.parentElement;
        node && node !== document.body && node !== document.documentElement;
        node = node.parentElement
    ) {
        const overflow = getComputedStyle(node).overflowY;

        if (overflow === 'auto' || overflow === 'scroll') {
            return node;
        }
    }

    return null;
}

/**
 * Creates the window of the page and provides it to the listing
 * components. Call it once, in the setup of the page.
 */
export function createRenderWindow<T>(
    options: RenderWindowOptions<T>,
): RenderWindow<T> {
    const step = Math.max(1, options.step ?? RENDER_STEP);
    const items = computed(options.items);
    const total = computed(() => items.value.length);

    const listingKey = () => String(options.resetKey?.() ?? '');

    // Back and Forward come to a listing that was scrolled: with the same
    // number of items rendered the scroll position can be restored.
    const count = ref(restoredCount(listingKey(), step));

    const visible = computed(() =>
        count.value >= total.value
            ? items.value
            : items.value.slice(0, count.value),
    );
    const hasMore = computed(() => count.value < total.value);

    // Storing the count rewrites the history entry with the whole page, a
    // cost that grows with the listing: it is done once scrolling pauses,
    // and at the latest right before the page is left.
    let rememberTimer: number | null = null;

    function rememberNow(): void {
        if (rememberTimer === null) {
            return;
        }

        window.clearTimeout(rememberTimer);
        rememberTimer = null;

        try {
            const state: Remembered = {
                key: listingKey(),
                count: count.value,
            };

            router.remember(state, REMEMBER_KEY);
        } catch {
            // Without a history entry the count is simply not restored.
        }
    }

    function remember(): void {
        if (rememberTimer !== null) {
            window.clearTimeout(rememberTimer);
        }

        rememberTimer = window.setTimeout(rememberNow, REMEMBER_DELAY_MS);
    }

    const stopBeforeVisit = router.on('before', rememberNow);

    onBeforeUnmount(() => {
        stopBeforeVisit();

        // The history entry now belongs to the next page: a count that was
        // still waiting is dropped, not written there.
        if (rememberTimer !== null) {
            window.clearTimeout(rememberTimer);
            rememberTimer = null;
        }
    });

    function grow(to: number): void {
        const next = Math.min(Math.max(to, step), Math.max(total.value, step));

        if (next > count.value) {
            count.value = next;
            remember();
        }
    }

    function more(): void {
        grow(count.value + step);
    }

    function reveal(index: number): void {
        if (index >= count.value) {
            // Whole steps, so the sentinel keeps its rhythm.
            grow((Math.floor(index / step) + 1) * step);
        }
    }

    if (options.resetKey) {
        watch(options.resetKey, () => {
            if (count.value !== step) {
                count.value = step;
                remember();
            }
        });
    }

    // ── Sentinel ─────────────────────────────────────────────────────────
    function observe(element: Element): () => void {
        if (typeof IntersectionObserver === 'undefined') {
            // No observer in this browser: the "show more" button of the
            // listing still grows the window.
            return () => {};
        }

        let active = true;

        const observer = new IntersectionObserver(
            (entries) => {
                if (
                    !active ||
                    !hasMore.value ||
                    !entries.some((entry) => entry.isIntersecting)
                ) {
                    return;
                }

                more();

                // An observer reports changes only. When the sentinel is
                // still in range after the new items were rendered (a tall
                // screen) nothing would change, so it is observed afresh:
                // observe() always reports the current state once.
                void nextTick(() => {
                    if (active && hasMore.value) {
                        observer.unobserve(element);
                        observer.observe(element);
                    }
                });
            },
            {
                root: scrollParent(element),
                rootMargin: `0px 0px ${LOOKAHEAD_PX}px 0px`,
            },
        );

        observer.observe(element);

        return () => {
            active = false;
            observer.disconnect();
        };
    }

    const renderWindow: RenderWindow<T> = {
        visible,
        count: readonly(count),
        total,
        hasMore,
        more,
        reveal,
        observe,
    };

    provide(windowKey, renderWindow as RenderWindow<unknown>);

    return renderWindow;
}

/** The window of the page, for the listing components. */
export function useRenderWindow<T>(): RenderWindow<T> {
    const renderWindow = inject(windowKey, null);

    if (!renderWindow) {
        throw new Error(
            'useRenderWindow() needs createRenderWindow() in the page setup.',
        );
    }

    return renderWindow as RenderWindow<T>;
}

/**
 * Marks an element of a listing component (a template ref, usually under
 * `v-if="renderWindow.hasMore.value"`) as the end of the rendered part.
 * Watching starts once the element is in the document, so the scrolling
 * ancestor can be found, and stops when the element or the component goes.
 */
export function useRenderSentinel(
    renderWindow: RenderWindow<unknown>,
    element: Readonly<Ref<Element | null | undefined>>,
): void {
    watch(
        element,
        (node, _previous, onCleanup) => {
            if (node) {
                onCleanup(renderWindow.observe(node));
            }
        },
        { flush: 'post', immediate: true },
    );
}
