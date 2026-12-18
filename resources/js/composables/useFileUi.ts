import { router, usePage } from '@inertiajs/vue3';
import {
    computed,
    hasInjectionContext,
    inject,
    provide,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { ComputedRef, InjectionKey, Ref, ShallowRef } from 'vue';

/**
 * Overlays (preview, share dialog, later: versions, move/copy, shortcuts)
 * and the side panel of the files page.
 *
 *   const ui = useFileUi();
 *   ui.open('preview', { fileId });         // resources/js/files/overlays/preview.vue
 *   ui.open('share', { fileId });
 *   ui.close();                             // closes the top overlay
 *   ui.togglePanel('details');              // resources/js/files/panels/details.vue
 *
 * An overlay opened with `history: true` (the default) gets its own browser
 * history entry, so the Back button or the Android back gesture closes it
 * and the folder stays where it was. The preview is addressable:
 * `?preview=<file id>` opens that file when the page loads. Other overlays
 * appear as `?overlay=<name>` while they are open; that parameter is only a
 * marker for the history entry and is dropped on a fresh page load.
 */

export type OverlayPayload = Record<string, unknown>;

export interface OverlayEntry {
    /** Unique per opening; use it as the render key. */
    uid: number;
    /** File name (without extension) under resources/js/files/overlays. */
    name: string;
    payload: OverlayPayload;
    /** Whether the overlay is represented in the URL and the history. */
    history: boolean;
    /** True when this page instance pushed the history entry itself. */
    pushed: boolean;
}

export interface OpenOptions {
    /** Give the overlay a history entry so Back closes it. Default true. */
    history?: boolean;
}

/**
 * Asked before an overlay goes away (Close, Escape, Back, previous/next).
 * Return false to keep it open, e.g. while there are unsaved changes.
 */
export type CloseGuard = () => boolean | Promise<boolean>;

export interface FileUi {
    /** Open overlays, bottom to top. */
    overlays: Readonly<ShallowRef<OverlayEntry[]>>;
    top: ComputedRef<OverlayEntry | null>;
    hasOverlay: ComputedRef<boolean>;
    /** Name of the open side panel, or null. */
    panel: Readonly<Ref<string | null>>;
    open(name: string, payload?: OverlayPayload, options?: OpenOptions): void;
    /** Closes the top overlay. Resolves false when its guard refused. */
    close(options?: { force?: boolean }): Promise<boolean>;
    /** Replaces the payload of an open overlay (default: the top one). */
    update(payload: OverlayPayload, name?: string): void;
    /** Installs or removes the guard of an overlay (default: the top one). */
    setCloseGuard(guard: CloseGuard | null, name?: string): void;
    /** Runs the guard of an overlay without closing it. */
    canLeave(name?: string): Promise<boolean>;
    openPanel(name: string): void;
    closePanel(): void;
    togglePanel(name: string): void;
}

export interface FileUiController extends FileUi {
    /** Call from onMounted of the page. */
    start(): void;
    /** Call from onUnmounted of the page. */
    dispose(): void;
}

export interface FileUiOptions {
    /** Whether `?preview=<id>` names a file of the current listing. */
    canPreview: (fileId: string) => boolean;
    /** Whether an overlay component with this name exists. */
    isKnown?: (name: string) => boolean;
}

const PREVIEW = 'preview';
const PREVIEW_PARAM = 'preview';
const OVERLAY_PARAM = 'overlay';

const uiKey: InjectionKey<FileUi> = Symbol('tidebox-file-ui');

/** The ui of the mounted files page, for code that runs outside setup. */
let active: FileUi | null = null;

interface Wanted {
    preview: string | null;
    overlays: string[];
}

function parse(url: URL): Wanted {
    return {
        preview: url.searchParams.get(PREVIEW_PARAM) || null,
        overlays: (url.searchParams.get(OVERLAY_PARAM) ?? '')
            .split('.')
            .filter(Boolean),
    };
}

function relative(url: URL): string {
    return url.pathname + url.search + url.hash;
}

/** The URL with its query serialized the way `urlFor` serializes it. */
function canonical(url: URL): string {
    const copy = new URL(url.href);

    copy.search = new URLSearchParams(copy.search).toString();

    return relative(copy);
}

/** Identity of the page an overlay belongs to: the URL minus overlay state. */
function pageKey(url: URL): string {
    const copy = new URL(url.href);

    copy.searchParams.delete(PREVIEW_PARAM);
    copy.searchParams.delete(OVERLAY_PARAM);

    return `${copy.pathname}?${copy.searchParams.toString()}`;
}

function urlFor(entries: OverlayEntry[]): string {
    const url = new URL(window.location.href);
    const inHistory = entries.filter((entry) => entry.history);
    const preview = inHistory.find((entry) => entry.name === PREVIEW);
    const names = inHistory
        .filter((entry) => entry.name !== PREVIEW)
        .map((entry) => entry.name);

    url.searchParams.delete(PREVIEW_PARAM);
    url.searchParams.delete(OVERLAY_PARAM);

    if (preview && typeof preview.payload.fileId === 'string') {
        url.searchParams.set(PREVIEW_PARAM, preview.payload.fileId);
    }

    if (names.length) {
        url.searchParams.set(OVERLAY_PARAM, names.join('.'));
    }

    return relative(url);
}

/**
 * Tells Inertia about the new URL without a server request and without
 * remounting the page. Inertia owns `history.state`, so entries are never
 * written with the History API directly.
 */
function visit(url: string, push: boolean): void {
    const params = { url, preserveState: true, preserveScroll: true };

    if (push) {
        router.push(params);
    } else {
        router.replace(params);
    }
}

export function createFileUi(options: FileUiOptions): FileUiController {
    const page = usePage();
    const overlays = shallowRef<OverlayEntry[]>([]);
    const panel = ref<string | null>(null);
    const guards = new Map<string, CloseGuard>();
    /** Last payload per overlay name, to reopen it on browser Forward. */
    const remembered = new Map<string, OverlayPayload>();
    const top = computed(() => overlays.value.at(-1) ?? null);
    const hasOverlay = computed(() => overlays.value.length > 0);

    let uid = 0;
    let disposed = false;
    let started = false;
    /** Resolves when a `history.back()` issued by close() has landed. */
    let settled: Promise<void> = Promise.resolve();
    let release: (() => void) | null = null;
    let swallowNextPop = false;

    function entry(
        name: string,
        payload: OverlayPayload,
        history: boolean,
        pushed: boolean,
    ): OverlayEntry {
        return { uid: ++uid, name, payload, history, pushed };
    }

    function commit(next: OverlayEntry[]): void {
        overlays.value = next;

        for (const name of [...guards.keys()]) {
            if (!next.some((item) => item.name === name)) {
                guards.delete(name);
            }
        }
    }

    function isWanted(item: OverlayEntry, want: Wanted): boolean {
        return item.name === PREVIEW
            ? want.preview !== null
            : want.overlays.includes(item.name);
    }

    async function passes(names: string[]): Promise<boolean> {
        for (const name of names) {
            const guard = guards.get(name);

            if (guard && !(await guard())) {
                return false;
            }
        }

        return true;
    }

    function waitForPop(): void {
        settled = new Promise<void>((resolve) => {
            const timer = window.setTimeout(done, 1000);

            function done() {
                window.clearTimeout(timer);
                release = null;
                resolve();
            }

            release = done;
        });
    }

    function open(
        name: string,
        payload: OverlayPayload = {},
        { history = true }: OpenOptions = {},
    ): void {
        void settled.then(() => {
            if (disposed) {
                return;
            }

            if (options.isKnown && !options.isKnown(name)) {
                console.warn(`[files] unknown overlay "${name}"`);

                return;
            }

            // One preview at a time: opening another file swaps the content.
            if (
                name === PREVIEW &&
                overlays.value.some((item) => item.name === PREVIEW)
            ) {
                update(payload, PREVIEW);

                return;
            }

            const before = canonical(new URL(window.location.href));
            const item = entry(name, payload, history, false);
            const next = [...overlays.value, item];

            if (history) {
                const target = urlFor(next);

                // Inertia replaces instead of pushing when the URL does not
                // change; such an entry must not be closed with back().
                item.pushed = target !== before;
                visit(target, item.pushed);
            }

            remembered.set(name, payload);
            commit(next);
        });
    }

    async function close({ force = false } = {}): Promise<boolean> {
        await settled;

        const current = overlays.value.at(-1);

        if (!current) {
            return true;
        }

        if (!force && !(await passes([current.name]))) {
            return false;
        }

        if (!overlays.value.includes(current)) {
            return true;
        }

        commit(overlays.value.filter((item) => item !== current));

        if (current.history) {
            if (current.pushed) {
                waitForPop();
                window.history.back();
            } else {
                visit(urlFor(overlays.value), false);
            }
        }

        return true;
    }

    function update(payload: OverlayPayload, name?: string): void {
        const target = name
            ? overlays.value.findLast((item) => item.name === name)
            : overlays.value.at(-1);

        if (!target) {
            return;
        }

        const before = urlFor(overlays.value);

        remembered.set(target.name, payload);
        commit(
            overlays.value.map((item) =>
                item === target ? { ...item, payload } : item,
            ),
        );

        const after = urlFor(overlays.value);

        if (after !== before) {
            visit(after, false);
        }
    }

    function setCloseGuard(guard: CloseGuard | null, name?: string): void {
        const key = name ?? top.value?.name;

        if (!key) {
            return;
        }

        if (guard) {
            guards.set(key, guard);
        } else {
            guards.delete(key);
        }
    }

    function canLeave(name?: string): Promise<boolean> {
        const key = name ?? top.value?.name;

        return key ? passes([key]) : Promise.resolve(true);
    }

    /** Makes the overlay stack match a URL reached with Back or Forward. */
    function apply(want: Wanted): void {
        let next = overlays.value.filter(
            (item) => !item.history || isWanted(item, want),
        );

        if (want.preview) {
            const fileId = want.preview;
            const existing = next.find(
                (item) => item.history && item.name === PREVIEW,
            );

            if (existing) {
                if (
                    existing.payload.fileId !== fileId &&
                    options.canPreview(fileId)
                ) {
                    next = next.map((item) =>
                        item === existing
                            ? { ...item, payload: { ...item.payload, fileId } }
                            : item,
                    );
                }
            } else if (options.canPreview(fileId)) {
                next = [entry(PREVIEW, { fileId }, true, true), ...next];
            }
        }

        for (const name of want.overlays) {
            const payload = remembered.get(name);

            if (
                payload &&
                !next.some((item) => item.history && item.name === name)
            ) {
                next = [...next, entry(name, payload, true, true)];
            }
        }

        commit(next);
        // Also rewrites the reached history entry with the current props,
        // so going back never shows a stale listing.
        visit(urlFor(next), false);
    }

    function onPopState(event: PopStateEvent): void {
        if (disposed) {
            return;
        }

        const location = new URL(window.location.href);
        const current = new URL(page.url, location.origin);

        // Another page (or the same folder with other filters): Inertia
        // restores it and remounts the page.
        if (pageKey(location) !== pageKey(current)) {
            release?.();

            return;
        }

        // Same page, only the overlay part of the URL moved. Handle it here
        // and keep Inertia's own popstate handler out of it: it would
        // remount the page and lose scroll position and selection. Should a
        // browser run that handler first, the page is remounted and reads
        // the overlay state from the URL, which gives the same result.
        event.stopImmediatePropagation();

        if (swallowNextPop) {
            swallowNextPop = false;
            release?.();

            return;
        }

        const want = parse(location);
        const guarded = overlays.value
            .filter((item) => item.history && !isWanted(item, want))
            .map((item) => item.name)
            .filter((name) => guards.has(name));

        if (guarded.length) {
            // Back was pressed over unsaved work: undo it, then ask.
            swallowNextPop = true;
            window.setTimeout(() => {
                swallowNextPop = false;
            }, 1000);
            window.history.forward();

            void passes(guarded).then(async (allowed) => {
                if (!allowed || disposed) {
                    return;
                }

                while (
                    overlays.value.some((item) => guarded.includes(item.name))
                ) {
                    await close({ force: true });
                }
            });

            return;
        }

        apply(want);
        release?.();
    }

    function initialOverlays(): OverlayEntry[] {
        if (typeof window === 'undefined') {
            return [];
        }

        const want = parse(new URL(window.location.href));

        return want.preview && options.canPreview(want.preview)
            ? [entry(PREVIEW, { fileId: want.preview }, true, false)]
            : [];
    }

    overlays.value = initialOverlays();

    // A visit that keeps this page instance (a save, a partial reload after
    // a redirect) can rewrite the URL: put the overlay state back into it.
    watch(
        () => page.url,
        () => {
            if (disposed || !started) {
                return;
            }

            const target = urlFor(overlays.value);

            if (canonical(new URL(window.location.href)) !== target) {
                commit(
                    overlays.value.map((item) =>
                        item.pushed ? { ...item, pushed: false } : item,
                    ),
                );
                visit(target, false);
            }
        },
    );

    const ui: FileUiController = {
        overlays,
        top,
        hasOverlay,
        panel,
        open,
        close,
        update,
        setCloseGuard,
        canLeave,
        openPanel(name) {
            panel.value = name;
        },
        closePanel() {
            panel.value = null;
        },
        togglePanel(name) {
            panel.value = panel.value === name ? null : name;
        },
        start() {
            if (started || disposed) {
                return;
            }

            started = true;
            // Capture phase: runs before Inertia's listener on window.
            window.addEventListener('popstate', onPopState, true);

            // Drop a stale ?overlay= marker or a ?preview= that names
            // nothing in this listing.
            const target = urlFor(overlays.value);

            if (canonical(new URL(window.location.href)) !== target) {
                visit(target, false);
            }
        },
        dispose() {
            disposed = true;
            window.removeEventListener('popstate', onPopState, true);
            release?.();
            guards.clear();

            if (active === ui) {
                active = null;
            }
        },
    };

    return ui;
}

/** Makes `ui` available to the components and actions of the files page. */
export function provideFileUi(ui: FileUi): void {
    provide(uiKey, ui);
    active = ui;
}

export function useFileUi(): FileUi {
    const ui = (hasInjectionContext() ? inject(uiKey, null) : null) ?? active;

    if (!ui) {
        throw new Error('useFileUi() is only available on the files page.');
    }

    return ui;
}

type GuardSetter = (guard: CloseGuard | null) => void;

/**
 * Provided by the preview shell so a viewer can protect unsaved work
 * without knowing where it is rendered. Outside a shell (public share
 * page) the setter does nothing.
 */
export const closeGuardKey: InjectionKey<GuardSetter> = Symbol(
    'tidebox-close-guard',
);

export function useCloseGuard(): GuardSetter {
    return inject(closeGuardKey, () => undefined);
}
