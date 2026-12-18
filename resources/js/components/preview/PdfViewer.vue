<script setup lang="ts">
import type * as PdfJsLib from 'pdfjs-dist';
import type {
    PDFDocumentLoadingTask,
    PDFDocumentProxy,
    PDFPageProxy,
    RenderTask,
} from 'pdfjs-dist';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    shallowRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

/**
 * PDFs drawn with PDF.js, for browsers without a PDF viewer of their own
 * (navigator.pdfViewerEnabled === false: Chrome on Android, the installed
 * app there, some embedded browsers). Everywhere else PreviewBody keeps
 * the browser's viewer in an iframe.
 *
 * - PDF.js and its worker are loaded only here (the worker is a
 *   same-origin script, allowed by the CSP worker-src 'self').
 * - The document is read with range requests and nothing is fetched ahead,
 *   so a large PDF on a phone only costs the pages looked at.
 * - At most MAX_PAGES pages are laid out; each page is drawn on a canvas
 *   when it comes near the screen and released again when it is far away,
 *   so memory stays bounded however long the document is.
 * - Pages fit the width; the zoom buttons scale from there (pinch zoom is
 *   the browser's).
 * - Password-protected files ask for the password.
 * - "Open in new tab" and Download stay available at all times.
 *
 * Text selection, links and forms are not reproduced (no text or
 * annotation layer): Open in new tab and Download are the way to those.
 */
const props = withDefaults(
    defineProps<{
        name: string;
        src: string;
        downloadUrl?: string | null;
    }>(),
    {
        downloadUrl: null,
    },
);

const emit = defineEmits<{
    error: [];
}>();

const { t } = useI18n();

const MAX_PAGES = 200;
/** Widest a page is drawn at "fit" (CSS px), however wide the screen. */
const MAX_FIT_WIDTH = 960;
/** Largest canvas in device pixels (phones refuse bigger ones). */
const MAX_CANVAS_PIXELS = 16_000_000;
const ZOOM_STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3];

type PdfJs = typeof PdfJsLib;

type State = 'loading' | 'password' | 'ready';

interface PageSlot {
    number: number;
    /** Size at scale 1 (PDF points); the first page's until loaded. */
    width: number;
    height: number;
}

const state = ref<State>('loading');
const pageCount = ref(0);
const totalPages = ref(0);
const pages = reactive<PageSlot[]>([]);
const zoomIndex = ref(ZOOM_STEPS.indexOf(1));
const fitScale = ref(1);
const currentPage = ref(1);
const passwordWrong = ref(false);
const password = ref('');
const passwordInput = ref<HTMLInputElement | null>(null);

const scroller = ref<HTMLElement | null>(null);
const doc = shallowRef<PDFDocumentProxy | null>(null);

let pdfjs: PdfJs | null = null;
let loadingTask: PDFDocumentLoadingTask | null = null;
let passwordCallback: ((password: string) => void) | null = null;
let disposed = false;
let observer: IntersectionObserver | null = null;
let resizeObserver: ResizeObserver | null = null;
let resizeTimer: number | undefined;
let lastWidth = 0;

const scale = computed(() => fitScale.value * ZOOM_STEPS[zoomIndex.value]);

/** Per page: its element, canvas, render task and the scale it shows. */
interface PageView {
    element: HTMLElement;
    canvas: HTMLCanvasElement | null;
    task: RenderTask | null;
    scale: number;
    /** Scale of the drawing in progress, 0 when none. */
    pending: number;
    visible: boolean;
}

const views = new Map<number, PageView>();
const loadedPages = new Map<number, PDFPageProxy>();

// ── Loading ─────────────────────────────────────────────────────────────────
async function open() {
    try {
        const [lib, worker, assets] = await Promise.all([
            import('pdfjs-dist'),
            import('pdfjs-dist/build/pdf.worker.min.mjs?worker&url'),
            import('@/lib/pdfAssets'),
        ]);

        if (disposed) {
            return;
        }

        pdfjs = lib;

        if (lib.GlobalWorkerOptions.workerSrc !== worker.default) {
            lib.GlobalWorkerOptions.workerSrc = worker.default;
        }

        loadingTask = lib.getDocument({
            url: props.src,
            // Same-origin cookies are sent anyway; nothing else is needed.
            withCredentials: false,
            // Range requests, nothing fetched ahead of the pages shown.
            disableStream: true,
            disableAutoFetch: true,
            rangeChunkSize: 512 * 1024,
            // No WebAssembly: the CSP has no 'wasm-unsafe-eval'.
            useWasm: false,
            enableXfa: false,
            disableWorkerRendering: true,
            BinaryDataFactory: assets.PdfAssetFactory,
        });

        loadingTask.onPassword = (
            update: (password: string) => void,
            reason: number,
        ) => {
            if (disposed) {
                return;
            }

            passwordCallback = update;
            passwordWrong.value =
                reason === lib.PasswordResponses.INCORRECT_PASSWORD;
            password.value = '';
            state.value = 'password';
            void nextTick(() => passwordInput.value?.focus());
        };

        const pdf = await loadingTask.promise;

        if (disposed) {
            return;
        }

        doc.value = pdf;
        totalPages.value = pdf.numPages;
        pageCount.value = Math.min(pdf.numPages, MAX_PAGES);

        const first = await pdf.getPage(1);
        const base = first.getViewport({ scale: 1 });

        loadedPages.set(1, first);

        if (disposed) {
            return;
        }

        pages.splice(0, pages.length);

        for (let n = 1; n <= pageCount.value; n++) {
            pages.push({ number: n, width: base.width, height: base.height });
        }

        measure();
        state.value = 'ready';
        await nextTick();
        startObserving();
    } catch {
        if (!disposed) {
            emit('error');
        }
    }
}

function submitPassword() {
    const update = passwordCallback;

    if (!update || password.value === '') {
        return;
    }

    passwordCallback = null;
    state.value = 'loading';
    update(password.value);
}

// ── Layout ──────────────────────────────────────────────────────────────────
/** Fits the first page's width into the scroller. */
function measure() {
    const element = scroller.value;
    const first = pages[0];

    if (!element || !first) {
        return;
    }

    const width = element.clientWidth;

    if (width === 0) {
        return;
    }

    lastWidth = width;

    // The page padding: 8 px a side on a phone, 24 px elsewhere.
    const room = Math.min(width - (width < 640 ? 16 : 48), MAX_FIT_WIDTH);

    fitScale.value = Math.max(room, 120) / first.width;
}

function onResize() {
    const width = scroller.value?.clientWidth ?? 0;

    // Only a real change of width: the mobile URL bar changes the height.
    if (width === 0 || Math.abs(width - lastWidth) < 8) {
        return;
    }

    window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(() => {
        measure();
        redrawVisible();
    }, 150);
}

function zoom(step: number) {
    const next = Math.min(
        Math.max(zoomIndex.value + step, 0),
        ZOOM_STEPS.length - 1,
    );

    if (next !== zoomIndex.value) {
        keepPosition(() => {
            zoomIndex.value = next;
        });
    }
}

function fitWidth() {
    if (zoomIndex.value !== ZOOM_STEPS.indexOf(1)) {
        keepPosition(() => {
            zoomIndex.value = ZOOM_STEPS.indexOf(1);
        });
    }
}

/** Changes the scale and scrolls so the same place stays in view. */
function keepPosition(change: () => void) {
    const element = scroller.value;
    const before = element
        ? element.scrollTop / Math.max(element.scrollHeight, 1)
        : 0;

    change();

    void nextTick(() => {
        if (element) {
            element.scrollTop = before * element.scrollHeight;
        }

        redrawVisible();
    });
}

function slotStyle(slot: PageSlot) {
    return {
        width: `${Math.floor(slot.width * scale.value)}px`,
        height: `${Math.floor(slot.height * scale.value)}px`,
    };
}

// ── Drawing ─────────────────────────────────────────────────────────────────
function startObserving() {
    observer?.disconnect();
    observer = new IntersectionObserver(onIntersect, {
        root: scroller.value,
        // Draw a screen ahead and keep a screen behind; free the rest.
        rootMargin: '100% 0px 100% 0px',
    });

    for (const view of views.values()) {
        observer.observe(view.element);
    }
}

/** One function per page: a new one each render would detach the page. */
const pageRefs = new Map<number, (element: unknown) => void>();

function pageRef(number: number): (element: unknown) => void {
    let ref = pageRefs.get(number);

    if (!ref) {
        ref = (element: unknown) => register(element, number);
        pageRefs.set(number, ref);
    }

    return ref;
}

function register(element: unknown, number: number) {
    const existing = views.get(number);

    if (!(element instanceof HTMLElement)) {
        if (existing) {
            release(existing);
            observer?.unobserve(existing.element);
            views.delete(number);
        }

        return;
    }

    if (existing?.element === element) {
        return;
    }

    if (existing) {
        release(existing);
        observer?.unobserve(existing.element);
    }

    views.set(number, {
        element,
        canvas: null,
        task: null,
        scale: 0,
        pending: 0,
        visible: false,
    });
    observer?.observe(element);
}

function onIntersect(entries: IntersectionObserverEntry[]) {
    for (const entry of entries) {
        const number = Number(
            (entry.target as HTMLElement).dataset.pdfPage ?? 0,
        );
        const view = views.get(number);

        if (!view) {
            continue;
        }

        view.visible = entry.isIntersecting;

        if (entry.isIntersecting) {
            void draw(number, view);
        } else {
            release(view);
        }
    }
}

function redrawVisible() {
    for (const [number, view] of views) {
        if (
            view.visible &&
            view.scale !== scale.value &&
            view.pending !== scale.value
        ) {
            void draw(number, view);
        }
    }
}

function release(view: PageView) {
    view.task?.cancel();
    view.task = null;
    view.pending = 0;

    if (view.canvas) {
        // Zero-sized first, so the browser frees the bitmap at once.
        view.canvas.width = 0;
        view.canvas.height = 0;
        view.canvas.remove();
        view.canvas = null;
    }

    view.scale = 0;
}

async function draw(number: number, view: PageView) {
    const pdf = doc.value;
    const target = scale.value;

    if (
        !pdf ||
        !pdfjs ||
        (view.canvas && view.scale === target) ||
        view.pending === target
    ) {
        return;
    }

    view.task?.cancel();
    view.task = null;
    view.pending = target;

    try {
        let page = loadedPages.get(number);

        if (!page) {
            page = await pdf.getPage(number);
            loadedPages.set(number, page);
        }

        if (
            disposed ||
            !view.visible ||
            views.get(number) !== view ||
            view.pending !== target
        ) {
            if (view.pending === target) {
                view.pending = 0;
            }

            return;
        }

        const base = page.getViewport({ scale: 1 });
        const slot = pages[number - 1];

        // Its real size (pages of one document can differ).
        if (
            slot &&
            (slot.width !== base.width || slot.height !== base.height)
        ) {
            slot.width = base.width;
            slot.height = base.height;
        }

        const ratio = Math.min(window.devicePixelRatio || 1, 3);
        let outputScale = ratio;
        const cssWidth = base.width * target;
        const cssHeight = base.height * target;

        if (
            cssWidth * cssHeight * outputScale * outputScale >
            MAX_CANVAS_PIXELS
        ) {
            outputScale = Math.sqrt(MAX_CANVAS_PIXELS / (cssWidth * cssHeight));
        }

        const viewport = page.getViewport({ scale: target * outputScale });
        const canvas = window.document.createElement('canvas');

        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.className = 'absolute inset-0 h-full w-full';
        canvas.setAttribute('aria-hidden', 'true');

        const task = page.render({ canvas, viewport });

        view.task = task;
        await task.promise;

        if (disposed || view.task !== task || views.get(number) !== view) {
            canvas.width = 0;
            canvas.height = 0;

            return;
        }

        view.task = null;
        view.pending = 0;

        // Swap only once drawn: the old canvas stays until then (zoom).
        if (view.canvas) {
            view.canvas.width = 0;
            view.canvas.height = 0;
            view.canvas.remove();
        }

        view.canvas = canvas;
        view.scale = target;
        view.element.appendChild(canvas);
        page.cleanup();
    } catch (error) {
        const cancelled =
            pdfjs && error instanceof pdfjs.RenderingCancelledException;

        if (!cancelled && !disposed && view.pending === target) {
            view.pending = 0;
            view.element.dataset.pdfFailed = 'true';
        }
    }
}

// ── Page indicator ──────────────────────────────────────────────────────────
let scrollFrame = 0;

function onScroll() {
    if (scrollFrame) {
        return;
    }

    scrollFrame = window.requestAnimationFrame(() => {
        scrollFrame = 0;

        const element = scroller.value;

        if (!element) {
            return;
        }

        const middle = element.scrollTop + element.clientHeight / 3;
        let found = 1;

        for (const [number, view] of views) {
            if (view.element.offsetTop <= middle && number > found) {
                found = number;
            }
        }

        currentPage.value = found;
    });
}

onMounted(() => {
    void open();

    resizeObserver = new ResizeObserver(onResize);

    if (scroller.value) {
        resizeObserver.observe(scroller.value);
    }
});

onBeforeUnmount(() => {
    disposed = true;
    observer?.disconnect();
    resizeObserver?.disconnect();
    window.clearTimeout(resizeTimer);
    window.cancelAnimationFrame(scrollFrame);

    for (const view of views.values()) {
        release(view);
    }

    views.clear();
    loadedPages.clear();
    passwordCallback = null;
    // Ends the document and its worker, and aborts pending requests.
    void loadingTask?.destroy();
    loadingTask = null;
    doc.value = null;
});

const btn =
    'flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container hover:text-on-surface disabled:pointer-events-none disabled:opacity-40';
</script>

<template>
    <div
        class="flex h-full min-h-0 flex-col bg-surface-container-high"
        data-viewer="pdf"
        :data-state="state"
    >
        <div
            ref="scroller"
            class="relative min-h-0 flex-1 overflow-auto"
            data-pdf-scroller
            @scroll.passive="onScroll"
        >
            <!-- Loading -->
            <div
                v-if="state === 'loading'"
                class="flex h-full items-center justify-center"
                role="status"
                :aria-label="t('common.loading')"
            >
                <Icon
                    name="progress_activity"
                    :size="40"
                    class="animate-spin text-primary"
                />
            </div>

            <!-- Password -->
            <form
                v-else-if="state === 'password'"
                class="mx-auto flex h-full max-w-sm flex-col items-center justify-center gap-4 p-6 text-center"
                data-pdf-password
                @submit.prevent="submitPassword"
            >
                <div
                    class="flex h-16 w-16 items-center justify-center rounded-2xl bg-surface-container-lowest"
                >
                    <Icon
                        name="lock"
                        :size="32"
                        class="text-on-surface-variant"
                    />
                </div>
                <div>
                    <p class="text-[15px] font-semibold text-on-surface">
                        {{ t('viewer.pdfPasswordTitle') }}
                    </p>
                    <p class="mt-1 text-[13px] text-on-surface-variant">
                        {{ t('viewer.pdfPasswordHint') }}
                    </p>
                </div>
                <input
                    ref="passwordInput"
                    v-model="password"
                    type="password"
                    autocomplete="off"
                    class="h-10 w-full rounded-xl border border-outline-variant bg-surface-container-lowest px-3 text-[14px] text-on-surface outline-none focus:border-primary focus:ring-2 focus:ring-primary/30"
                    :aria-label="t('viewer.pdfPassword')"
                    :aria-invalid="passwordWrong"
                />
                <p
                    v-if="passwordWrong"
                    class="text-[12.5px] text-error"
                    role="alert"
                >
                    {{ t('viewer.pdfPasswordWrong') }}
                </p>
                <button
                    type="submit"
                    class="h-10 w-full rounded-xl bg-primary text-[14px] font-medium text-on-primary shadow-sm transition-opacity hover:opacity-90 disabled:opacity-40"
                    :disabled="password === ''"
                >
                    {{ t('viewer.pdfUnlock') }}
                </button>
            </form>

            <!-- Pages -->
            <div
                v-else
                class="flex min-w-fit flex-col items-center gap-3 px-2 py-3 sm:gap-4 sm:px-6 sm:py-6"
            >
                <div
                    v-for="slot in pages"
                    :key="slot.number"
                    :ref="pageRef(slot.number)"
                    class="relative shrink-0 bg-white shadow-md"
                    :style="slotStyle(slot)"
                    :data-pdf-page="slot.number"
                    role="img"
                    :aria-label="
                        t('viewer.pdfPageLabel', {
                            n: slot.number,
                            total: totalPages,
                        })
                    "
                ></div>

                <div
                    v-if="totalPages > pageCount"
                    class="max-w-md rounded-xl bg-surface-container-lowest px-4 py-3 text-center text-[13px] text-on-surface-variant shadow-sm"
                    data-pdf-notice="truncated"
                >
                    {{
                        t('viewer.pdfFirstPages', {
                            shown: pageCount,
                            total: totalPages,
                        })
                    }}
                </div>
            </div>
        </div>

        <!-- Footer: always offers the way out -->
        <div
            class="flex shrink-0 flex-wrap items-center justify-center gap-1 border-t border-outline-variant bg-surface px-2 py-1.5 sm:gap-2"
            data-pdf-toolbar
        >
            <template v-if="state === 'ready'">
                <span
                    class="px-1 text-[12.5px] text-on-surface-variant tabular-nums"
                    aria-live="polite"
                    data-pdf-position
                >
                    {{
                        t('viewer.pdfPosition', {
                            n: currentPage,
                            total: totalPages,
                        })
                    }}
                </span>
                <button
                    type="button"
                    :class="btn"
                    :disabled="zoomIndex === 0"
                    :title="t('viewer.zoomOut')"
                    :aria-label="t('viewer.zoomOut')"
                    data-action="zoom-out"
                    @click="zoom(-1)"
                >
                    <Icon name="zoom_out" :size="18" />
                </button>
                <button
                    type="button"
                    :class="btn"
                    :title="t('viewer.fitWidth')"
                    data-action="zoom-fit"
                    @click="fitWidth"
                >
                    <span class="min-w-[3.2em] text-center tabular-nums">
                        {{ Math.round(ZOOM_STEPS[zoomIndex] * 100) }}%
                    </span>
                </button>
                <button
                    type="button"
                    :class="btn"
                    :disabled="zoomIndex === ZOOM_STEPS.length - 1"
                    :title="t('viewer.zoomIn')"
                    :aria-label="t('viewer.zoomIn')"
                    data-action="zoom-in"
                    @click="zoom(1)"
                >
                    <Icon name="zoom_in" :size="18" />
                </button>
                <span
                    class="mx-1 h-5 w-px bg-outline-variant"
                    aria-hidden="true"
                ></span>
            </template>
            <a
                :href="src"
                target="_blank"
                rel="noopener"
                class="flex items-center gap-1.5 rounded-lg px-2 py-1 text-[13px] font-medium text-primary hover:bg-surface-container-low"
                data-action="open-in-tab"
            >
                <Icon name="open_in_new" :size="15" />
                {{ t('viewer.openInNewTab') }}
            </a>
            <a
                v-if="downloadUrl"
                :href="downloadUrl"
                class="flex items-center gap-1.5 rounded-lg px-2 py-1 text-[13px] font-medium text-primary hover:bg-surface-container-low"
                data-action="download"
            >
                <Icon name="download" :size="15" />
                {{ t('common.download') }}
            </a>
        </div>
    </div>
</template>
