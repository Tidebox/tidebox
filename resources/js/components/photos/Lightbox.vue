<script setup lang="ts">
import { useMediaQuery, useResizeObserver } from '@vueuse/core';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';
import type { Photo } from '@/components/photos/types';
import {
    clampZoom,
    fitSize,
    NO_ZOOM,
    zoomAround,
} from '@/components/photos/viewer/geometry';
import type { ZoomState } from '@/components/photos/viewer/geometry';
import { preloadImage } from '@/components/photos/viewer/loader';
import {
    longDate,
    photoMeta,
    placeLabel,
    shortTime,
} from '@/components/photos/viewer/meta';
import type {
    Size,
    ViewerAction,
    ViewerMenuItem,
} from '@/components/photos/viewer/types';
import ViewerFilmstrip from '@/components/photos/viewer/ViewerFilmstrip.vue';
import ViewerInfo from '@/components/photos/viewer/ViewerInfo.vue';
import ViewerMenu from '@/components/photos/viewer/ViewerMenu.vue';
import ViewerSlide from '@/components/photos/viewer/ViewerSlide.vue';
import ViewerVideo from '@/components/photos/viewer/ViewerVideo.vue';
import ShareDialog from '@/components/sharing/ShareDialog.vue';
import { formatBytes, formatNumber } from '@/composables/useFormat';
import '@/components/photos/viewer/viewer.css';

/**
 * Full-screen viewer of the gallery and of an album.
 *
 * The photo sits on black, over a blurred and darkened copy of itself;
 * the top bar (date, place, actions) and the filmstrip at the bottom fade
 * out after a moment without the mouse and come back on a move or a tap.
 *
 * Moving: arrows, ← / →, a swipe, a click in the filmstrip. Zooming: the
 * wheel, a double click or double tap, a pinch, + / − / 0; a zoomed photo
 * is panned by dragging. Pulling a photo down closes the viewer on a
 * phone, pushing it up opens the details. Space starts a slideshow, i
 * shows the details, f goes full screen, Escape closes (Back too, see
 * useLightboxHistory).
 *
 * Photos are drawn progressively (thumbnail, rendition, original when
 * zoomed in; see ViewerSlide) and the neighbours are decoded ahead.
 * Within a few photos of the last loaded one the viewer asks the page for
 * the next page (need-more); going right past the last loaded photo
 * waits for that page and goes on.
 */
const props = withDefaults(
    defineProps<{
        items: Photo[];
        /** More photos exist after the last loaded one. */
        hasMore: boolean;
        /** A page is being loaded. */
        loadingMore: boolean;
        /** Number of photos in the gallery, when known. */
        total: number | null;
        /** The album shown (not offered by "Add to album"). */
        albumId?: string | null;
        /** Actions of the page for the item on screen (the "More" menu). */
        extraActions?: ((photo: Photo) => ViewerAction[]) | null;
    }>(),
    { albumId: null, extraActions: null },
);

const index = defineModel<number>('index', { required: true });

const emit = defineEmits<{
    close: [];
    'need-more': [];
    trash: [photo: Photo];
    star: [photo: Photo];
    'show-in-folder': [photo: Photo];
}>();

const { t } = useI18n();

/** Ask for the next page when the viewer is this close to the end. */
const PREFETCH_DISTANCE = 5;
/** Without a mouse move for this long, the controls fade out. */
const IDLE_MS = 2600;
/** Slideshow intervals offered, in ms. */
const INTERVALS = [3000, 5000, 10000];
/** Width of the details panel beside the photo (wide screens). */
const PANEL_WIDTH = 360;
/** Margin around the floating details card. */
const PANEL_GAP = 12;

const root = useTemplateRef<HTMLElement>('root');
const track = useTemplateRef<HTMLElement>('track');
const backdrop = useTemplateRef<HTMLElement>('backdrop');
const menu = useTemplateRef<InstanceType<typeof ViewerMenu>>('menu');
const activeVideo = shallowRef<InstanceType<typeof ViewerVideo> | null>(null);

function setActiveVideo(element: unknown): void {
    activeVideo.value =
        (element as InstanceType<typeof ViewerVideo> | null) ?? null;
}

/** Sound of the videos, kept while the viewer is open. */
const muted = ref(false);

const phone = useMediaQuery('(max-width: 639px)');
const wide = useMediaQuery('(min-width: 1024px)');
const canHover = useMediaQuery('(hover: hover) and (pointer: fine)');
const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)');

const current = computed<Photo | null>(() => props.items[index.value] ?? null);
const isVideo = computed(() => current.value?.kind === 'video');

const canPrev = computed(() => index.value > 0);
const canNext = computed(
    () => index.value < props.items.length - 1 || props.hasMore,
);

// ── Stage size ──────────────────────────────────────────────────────────────

const stage = ref<Size>({ width: 0, height: 0 });

useResizeObserver(track, (entries) => {
    const box = entries[0]?.contentRect;

    if (
        box &&
        (box.width !== stage.value.width || box.height !== stage.value.height)
    ) {
        const widthChanged = box.width !== stage.value.width;

        stage.value = { width: box.width, height: box.height };

        // A new width (panel, rotation) starts over; a new height only (a
        // phone's toolbar) keeps the zoom where it can.
        if (widthChanged) {
            resetZoom(false);
        } else if (zoom.scale > 1.01) {
            setZoom(zoom, false);
        }
    }
});

// ── Moving between photos ───────────────────────────────────────────────────

/** Going right past the last loaded photo: move on once the page is in. */
const waitingForMore = ref(false);
/** A slide that appears in place (jump from the filmstrip): faded in. */
const appearId = ref<string | null>(null);

function prev(): void {
    waitingForMore.value = false;

    if (canPrev.value) {
        index.value -= 1;
    }
}

function next(): void {
    if (index.value < props.items.length - 1) {
        waitingForMore.value = false;
        index.value += 1;

        return;
    }

    if (props.hasMore) {
        waitingForMore.value = true;
        emit('need-more');
    }
}

function jump(target: number): void {
    if (target === index.value || !props.items[target]) {
        return;
    }

    waitingForMore.value = false;
    index.value = target;
}

function close(): void {
    emit('close');
}

watch(
    () => props.items.length,
    (length, before) => {
        if (waitingForMore.value && length > before) {
            waitingForMore.value = false;

            if (index.value < length - 1) {
                index.value += 1;
            }
        }
    },
);

// A request that ended without new photos (the last page was empty, or it
// failed): stop waiting. Checked a moment later, because the new photos
// may reach the props just after the loading flag drops.
let lengthWhenWaiting = 0;

watch(waitingForMore, (waiting) => {
    if (waiting) {
        lengthWhenWaiting = props.items.length;
    }
});

watch(
    () => props.loadingMore,
    (loading) => {
        if (loading || !waitingForMore.value) {
            return;
        }

        window.setTimeout(() => {
            if (
                waitingForMore.value &&
                !props.loadingMore &&
                props.items.length === lengthWhenWaiting
            ) {
                waitingForMore.value = false;
                stopSlideshowAtEnd();
            }
        }, 100);
    },
);

watch(
    () => props.hasMore,
    (more) => {
        if (!more && index.value >= props.items.length - 1) {
            waitingForMore.value = false;
        }
    },
);

watch(
    [index, () => props.items.length, () => props.hasMore],
    () => {
        if (
            props.hasMore &&
            !props.loadingMore &&
            index.value >= props.items.length - PREFETCH_DISTANCE
        ) {
            emit('need-more');
        }
    },
    { immediate: true },
);

/** The photo on screen and its neighbours, keyed by id (they slide over). */
const slides = computed(() => {
    const list: { photo: Photo; pos: number }[] = [];

    for (const pos of [-1, 0, 1]) {
        const photo = props.items[index.value + pos];

        if (photo) {
            list.push({ photo, pos });
        }
    }

    return list;
});

// Two photos further on each side: decoded ahead, so a quick run of
// arrow presses never shows an empty frame.
watch(
    current,
    () => {
        for (const offset of [2, -2, 3]) {
            const photo = props.items[index.value + offset];

            if (photo?.kind === 'image') {
                preloadImage(photo.thumb_url);
                preloadImage(photo.preview_url);
            }
        }
    },
    { immediate: true },
);

watch(
    () => current.value?.id,
    (id, before) => {
        if (!id) {
            return;
        }

        const from = before
            ? props.items.findIndex((p) => p.id === before)
            : -1;

        appearId.value =
            from === -1 || Math.abs(from - index.value) > 1 ? id : null;
        videoPlaying.value = false;
        resetZoom(false);
        announce();
    },
);

// ── Natural sizes (zoom limits) and readiness ───────────────────────────────

const naturals = shallowRef(new Map<string, Size>());
const readyIds = new Set<string>();

function onNatural(id: string, size: Size): void {
    const known = naturals.value.get(id);

    if (known?.width === size.width && known.height === size.height) {
        return;
    }

    naturals.value = new Map(naturals.value).set(id, size);
}

function onReady(id: string): void {
    readyIds.add(id);

    if (id === current.value?.id && slideshow.value === 'playing') {
        scheduleSlide();
    }
}

// ── Zoom ────────────────────────────────────────────────────────────────────
// Applied straight to the zoom layer of the slide on screen, never through
// a render: a pinch or a pan writes one transform per frame and nothing
// else. `settledScale` follows once the gesture is over (cursor, original).

let zoom: ZoomState = { ...NO_ZOOM };
const settledScale = ref(1);
let settleTimer: ReturnType<typeof setTimeout> | null = null;

function zoomLayer(): HTMLElement | null {
    return track.value?.querySelector<HTMLElement>('[data-zoom-layer]') ?? null;
}

function currentFit(): Size | null {
    const photo = current.value;

    if (!photo || photo.kind !== 'image') {
        return null;
    }

    const meta = photoMeta(photo);
    const natural =
        naturals.value.get(photo.id) ??
        (meta.width && meta.height
            ? { width: meta.width, height: meta.height }
            : null);

    return fitSize(natural, stage.value);
}

function maxScale(): number {
    const fit = currentFit();
    const meta = photoMeta(current.value);
    const original = Math.max(meta.width ?? 0, meta.height ?? 0);

    if (!fit || !original) {
        return 6;
    }

    const onePixel = original / Math.max(fit.width, fit.height);

    return Math.min(12, Math.max(4, onePixel * 2));
}

function settle(): void {
    if (settleTimer !== null) {
        clearTimeout(settleTimer);
    }

    settleTimer = setTimeout(() => {
        settleTimer = null;
        settledScale.value = zoom.scale;
    }, 140);
}

function writeZoom(next: ZoomState, animate: boolean): void {
    zoom = next;

    const layer = zoomLayer();

    if (!layer) {
        return;
    }

    if (animate && !reducedMotion.value) {
        layer.classList.add('is-zoom-animated');
        window.setTimeout(
            () => layer.classList.remove('is-zoom-animated'),
            280,
        );
    } else {
        layer.classList.remove('is-zoom-animated');
    }

    layer.style.transform =
        next.scale === 1 && next.x === 0 && next.y === 0
            ? ''
            : `translate3d(${next.x}px, ${next.y}px, 0) scale(${next.scale})`;
}

function setZoom(next: ZoomState, animate: boolean): void {
    writeZoom(clampZoom(next, currentFit(), stage.value, maxScale()), animate);
    settle();
}

function zoomTo(
    scale: number,
    point: { x: number; y: number },
    animate: boolean,
): void {
    if (isVideo.value || !currentFit()) {
        return;
    }

    if (slideshow.value === 'playing') {
        slideshow.value = 'paused';
    }

    setZoom(zoomAround(zoom, scale, point), animate);
}

function resetZoom(animate: boolean): void {
    // The layer of the slide that is leaving keeps no zoom either; the one
    // on screen glides back when asked to.
    const active = animate ? zoomLayer() : null;

    track.value
        ?.querySelectorAll<HTMLElement>('.viewer-zoom-layer')
        .forEach((layer) => {
            if (layer !== active && layer.style.transform) {
                layer.classList.remove('is-zoom-animated');
                layer.style.transform = '';
            }
        });

    if (animate) {
        writeZoom({ ...NO_ZOOM }, true);
    } else {
        zoom = { ...NO_ZOOM };
    }

    settle();
}

const zoomed = computed(() => settledScale.value > 1.01);

/** A point of the screen, relative to the centre of the stage. */
function stagePoint(
    clientX: number,
    clientY: number,
): { x: number; y: number } {
    // The stage starts at the top left corner of the screen (the viewer
    // covers it), so its size is all that is needed: no layout read.
    return {
        x: clientX - stage.value.width / 2,
        y: clientY - stage.value.height / 2,
    };
}

function toggleZoomAt(point: { x: number; y: number }): void {
    if (zoom.scale > 1.01) {
        resetZoom(true);
    } else {
        zoomTo(2.5, point, true);
    }
}

/** Sideways trackpad scrolling, added up until it is worth a photo. */
let wheelSideways = 0;
let wheelLockedUntil = 0;

function onTrackWheel(event: WheelEvent): void {
    event.preventDefault();

    const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? 400 : 1;

    // Two fingers sideways on a trackpad: pan a zoomed photo, else move on.
    if (!event.ctrlKey && Math.abs(event.deltaX) > Math.abs(event.deltaY)) {
        if (zoom.scale > 1.01) {
            setZoom(
                {
                    ...zoom,
                    x: zoom.x - event.deltaX * unit,
                    y: zoom.y - event.deltaY * unit,
                },
                false,
            );

            return;
        }

        const now = performance.now();

        if (now < wheelLockedUntil) {
            return;
        }

        wheelSideways += event.deltaX * unit;

        if (Math.abs(wheelSideways) > 90) {
            if (wheelSideways > 0) {
                next();
            } else {
                prev();
            }

            wheelSideways = 0;
            wheelLockedUntil = now + 450;
        }

        return;
    }

    wheelSideways = 0;

    if (isVideo.value) {
        return;
    }

    // Trackpad pinches arrive as ctrl+wheel with small deltas.
    const speed = event.ctrlKey ? 0.01 : 0.0018;
    const factor = Math.exp(-event.deltaY * unit * speed);

    zoomTo(
        zoom.scale * factor,
        stagePoint(event.clientX, event.clientY),
        false,
    );
}

// ── Gestures (pointer events on the stage) ──────────────────────────────────

type GestureMode =
    | 'idle'
    | 'pending'
    | 'swipe'
    | 'dismiss'
    | 'lift'
    | 'pan'
    | 'pinch'
    | 'ignore';

const pointers = new Map<number, { x: number; y: number }>();
let mode: GestureMode = 'idle';
let startX = 0;
let startY = 0;
let startTime = 0;
let startZoom: ZoomState = { ...NO_ZOOM };
let pinchDistance = 1;
let pinchMid = { x: 0, y: 0 };
let lastDx = 0;
let lastDy = 0;
let lastTap = { time: 0, x: 0, y: 0 };
let singleTapTimer: ReturnType<typeof setTimeout> | null = null;

function currentSlide(): HTMLElement | null {
    return (
        track.value?.querySelector<HTMLElement>('.viewer-slide.is-current') ??
        null
    );
}

function setDragging(on: boolean): void {
    if (!track.value) {
        return;
    }

    if (on) {
        track.value.dataset.dragging = '';
    } else {
        delete track.value.dataset.dragging;
    }
}

function setDrag(px: number): void {
    track.value?.style.setProperty('--drag', `${px}px`);
}

function setLift(px: number): void {
    const slide = currentSlide();
    const height = Math.max(1, stage.value.height);
    const amount = Math.min(1, Math.abs(px) / (height * 0.5));

    if (slide) {
        slide.style.setProperty('--lift', `${px}px`);
        slide.style.setProperty('--shrink', String(1 - amount * 0.2));
    }

    if (backdrop.value) {
        backdrop.value.style.opacity = px > 0 ? String(1 - amount * 0.85) : '';
    }
}

function pinchState(): { distance: number; mid: { x: number; y: number } } {
    const [a, b] = [...pointers.values()];

    return {
        distance: Math.max(1, Math.hypot(b.x - a.x, b.y - a.y)),
        mid: stagePoint((a.x + b.x) / 2, (a.y + b.y) / 2),
    };
}

function onPointerDown(event: PointerEvent): void {
    if (event.pointerType === 'mouse' && event.button !== 0) {
        return;
    }

    if (
        (event.target as HTMLElement | null)?.closest('[data-viewer-control]')
    ) {
        return;
    }

    track.value?.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

    if (pointers.size === 1) {
        mode = 'pending';
        startX = event.clientX;
        startY = event.clientY;
        startTime = performance.now();
        startZoom = { ...zoom };
        lastDx = 0;
        lastDy = 0;

        return;
    }

    if (pointers.size === 2 && !isVideo.value) {
        // A swipe that turns into a pinch: the slides go back first.
        if (mode === 'swipe' || mode === 'dismiss' || mode === 'lift') {
            setDragging(false);
            setDrag(0);
            setLift(0);
        }

        const state = pinchState();

        mode = 'pinch';
        pinchDistance = state.distance;
        pinchMid = state.mid;
        startZoom = { ...zoom };
    }
}

function onPointerMove(event: PointerEvent): void {
    if (!pointers.has(event.pointerId)) {
        return;
    }

    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

    const dx = event.clientX - startX;
    const dy = event.clientY - startY;

    if (mode === 'pinch' && pointers.size >= 2) {
        const state = pinchState();
        const scale = Math.max(
            0.6,
            (startZoom.scale * state.distance) / pinchDistance,
        );
        const around = zoomAround(startZoom, scale, pinchMid);

        writeZoom(
            {
                scale,
                x: around.x + (state.mid.x - pinchMid.x),
                y: around.y + (state.mid.y - pinchMid.y),
            },
            false,
        );

        return;
    }

    if (mode === 'pending') {
        if (Math.hypot(dx, dy) < 8) {
            return;
        }

        if (zoom.scale > 1.01) {
            mode = 'pan';
        } else if (Math.abs(dx) > Math.abs(dy)) {
            mode = 'swipe';
        } else if (event.pointerType === 'mouse') {
            // Pulling down to close and up for the details are touch
            // gestures; with a mouse they would only surprise.
            mode = 'ignore';
        } else {
            mode = dy > 0 ? 'dismiss' : 'lift';
        }

        setDragging(true);
    }

    lastDx = dx;
    lastDy = dy;

    switch (mode) {
        case 'swipe': {
            const blocked =
                (dx > 0 && !canPrev.value) || (dx < 0 && !canNext.value);

            setDrag(blocked ? dx * 0.3 : dx);
            break;
        }

        case 'dismiss':
            setLift(Math.max(0, dy));
            break;
        case 'lift':
            setLift(Math.min(0, dy) * 0.3);
            break;
        case 'pan':
            writeZoom(
                clampZoom(
                    {
                        scale: startZoom.scale,
                        x: startZoom.x + dx,
                        y: startZoom.y + dy,
                    },
                    currentFit(),
                    stage.value,
                    maxScale(),
                ),
                false,
            );
            break;
    }
}

function onPointerUp(event: PointerEvent): void {
    if (!pointers.has(event.pointerId)) {
        return;
    }

    pointers.delete(event.pointerId);

    if (mode === 'pinch') {
        if (pointers.size === 1) {
            // One finger left: it pans from here.
            const [rest] = [...pointers.values()];

            startX = rest.x;
            startY = rest.y;
            startZoom = { ...zoom };
            mode = zoom.scale > 1.01 ? 'pan' : 'idle';

            return;
        }

        if (pointers.size === 0) {
            mode = 'idle';

            if (slideshow.value === 'playing') {
                slideshow.value = 'paused';
            }

            if (zoom.scale < 1.01) {
                resetZoom(true);
            } else {
                setZoom(zoom, true);
            }
        }

        return;
    }

    if (pointers.size > 0) {
        return;
    }

    const elapsed = Math.max(1, performance.now() - startTime);
    const finished = mode;

    mode = 'idle';
    setDragging(false);

    switch (finished) {
        case 'pending':
            if (event.type === 'pointerup') {
                onTap(event);
            }

            break;
        case 'swipe': {
            const velocity = lastDx / elapsed;
            const far = Math.abs(lastDx) > stage.value.width * 0.18;
            const fast = Math.abs(velocity) > 0.4 && Math.abs(lastDx) > 30;

            setDrag(0);

            if ((far || fast) && lastDx < 0 && canNext.value) {
                next();
            } else if ((far || fast) && lastDx > 0 && canPrev.value) {
                prev();
            }

            break;
        }

        case 'dismiss': {
            const velocity = lastDy / elapsed;

            if (lastDy > 120 || (velocity > 0.5 && lastDy > 40)) {
                close();

                return;
            }

            setLift(0);
            break;
        }

        case 'lift':
            setLift(0);

            if (lastDy < -60) {
                infoOpen.value = true;
            }

            break;
        case 'pan':
            settle();
            break;
    }
}

function onTap(event: PointerEvent): void {
    const now = performance.now();
    const double =
        now - lastTap.time < 300 &&
        Math.hypot(event.clientX - lastTap.x, event.clientY - lastTap.y) < 30;

    if (singleTapTimer !== null) {
        clearTimeout(singleTapTimer);
        singleTapTimer = null;
    }

    if (double) {
        lastTap = { time: 0, x: 0, y: 0 };

        if (!isVideo.value) {
            toggleZoomAt(stagePoint(event.clientX, event.clientY));
        }

        return;
    }

    lastTap = { time: now, x: event.clientX, y: event.clientY };

    if (event.pointerType === 'mouse') {
        // A click on a video plays or pauses it; on a photo the mouse
        // already brings the controls back.
        if (isVideo.value) {
            activeVideo.value?.togglePlay();
        }

        return;
    }

    // Touch: wait to know it was not the first of a double tap.
    singleTapTimer = setTimeout(() => {
        singleTapTimer = null;
        toggleChrome();
    }, 260);
}

// ── Controls that fade out ──────────────────────────────────────────────────

const chromeVisible = ref(true);
const menuOpen = ref(false);
const hoveringChrome = ref(false);
const videoPlaying = ref(false);
/** The last pointer was a mouse (controls hide by themselves). */
const mouseUser = ref(false);
let idleTimer: ReturnType<typeof setTimeout> | null = null;

function chromePinned(): boolean {
    const active = document.activeElement;

    return (
        menuOpen.value ||
        hoveringChrome.value ||
        shareFor.value !== null ||
        albumFor.value !== null ||
        (isVideo.value && !videoPlaying.value && slideshow.value === 'off') ||
        (active instanceof HTMLElement &&
            active.closest('[data-chrome]') !== null &&
            active.matches(':focus-visible'))
    );
}

function armIdle(): void {
    if (idleTimer !== null) {
        clearTimeout(idleTimer);
        idleTimer = null;
    }

    if (!mouseUser.value && slideshow.value !== 'playing') {
        return;
    }

    idleTimer = setTimeout(() => {
        idleTimer = null;

        if (chromePinned()) {
            armIdle();
        } else {
            chromeVisible.value = false;
        }
    }, IDLE_MS);
}

function showChrome(): void {
    chromeVisible.value = true;
    armIdle();
}

function toggleChrome(): void {
    if (chromeVisible.value) {
        chromeVisible.value = false;
    } else {
        showChrome();
    }
}

let lastMove = 0;

function onRootPointerMove(event: PointerEvent): void {
    if (event.pointerType !== 'mouse' || pointers.size > 0) {
        return;
    }

    const now = performance.now();

    // Re-arming on every event is wasteful; a few times a second is plenty.
    if (chromeVisible.value && now - lastMove < 200) {
        return;
    }

    lastMove = now;
    mouseUser.value = true;
    showChrome();
}

function onRootPointerDown(event: PointerEvent): void {
    mouseUser.value = event.pointerType === 'mouse';
}

function onFocusIn(event: FocusEvent): void {
    if ((event.target as HTMLElement | null)?.closest('[data-chrome]')) {
        showChrome();
    }
}

/** The page behind never scrolls; the panel and the filmstrip do. */
function onRootWheel(event: WheelEvent): void {
    const target = event.target as HTMLElement | null;
    const scrollable = target?.closest(
        '[data-viewer-info], [data-viewer-filmstrip]',
    );
    // A dialog opened from the viewer (share, add to album) scrolls too.
    const dialog = target?.closest('[role="dialog"]');

    if (!scrollable && (!dialog || dialog === root.value)) {
        event.preventDefault();
    }
}

const cursorHidden = computed(() => !chromeVisible.value && mouseUser.value);

// ── Slideshow ───────────────────────────────────────────────────────────────

type SlideshowState = 'off' | 'playing' | 'paused';

const slideshow = ref<SlideshowState>('off');
const intervalMs = ref(INTERVALS[1]);
let slideTimer: ReturnType<typeof setTimeout> | null = null;

/** Duration of one cross-fade (see viewer.css). */
const FADE_MS = 700;

function clearSlideTimer(): void {
    if (slideTimer !== null) {
        clearTimeout(slideTimer);
        slideTimer = null;
    }
}

function scheduleSlide(): void {
    clearSlideTimer();

    const photo = current.value;

    if (slideshow.value !== 'playing' || !photo) {
        return;
    }

    // A video plays and the show moves on when it ends; one that does
    // not start (refused, broken) is skipped after a moment.
    if (photo.kind === 'video') {
        void nextTick(() => activeVideo.value?.play());
        slideTimer = setTimeout(
            () => {
                slideTimer = null;

                if (!videoPlaying.value) {
                    advanceSlide();
                }
            },
            Math.max(2500, intervalMs.value),
        );

        return;
    }

    if (!readyIds.has(photo.id)) {
        return;
    }

    slideTimer = setTimeout(advanceSlide, intervalMs.value);
}

function advanceSlide(): void {
    slideTimer = null;

    if (slideshow.value !== 'playing') {
        return;
    }

    if (index.value < props.items.length - 1 || props.hasMore) {
        next();
    } else {
        stopSlideshowAtEnd();
    }
}

function stopSlideshowAtEnd(): void {
    if (slideshow.value !== 'off') {
        slideshow.value = 'off';
        showChrome();
    }
}

function startSlideshow(): void {
    menu.value?.close();
    infoOpen.value = phone.value ? false : infoOpen.value;
    resetZoom(true);
    slideshow.value = 'playing';
    chromeVisible.value = false;
    armIdle();
}

function toggleSlideshow(): void {
    if (slideshow.value === 'off') {
        startSlideshow();
    } else {
        slideshow.value = slideshow.value === 'playing' ? 'paused' : 'playing';
    }
}

function stopSlideshow(): void {
    slideshow.value = 'off';
    showChrome();
}

function cycleInterval(): void {
    const at = INTERVALS.indexOf(intervalMs.value);

    intervalMs.value = INTERVALS[(at + 1) % INTERVALS.length];
    scheduleSlide();
}

watch(slideshow, (state) => {
    if (state === 'playing') {
        scheduleSlide();
    } else {
        clearSlideTimer();
    }

    armIdle();
});

watch(
    () => current.value?.id,
    () => {
        if (slideshow.value === 'playing') {
            scheduleSlide();
        }
    },
);

function onVideoEnded(): void {
    if (slideshow.value === 'playing') {
        advanceSlide();
    }
}

function onVideoFailed(): void {
    if (slideshow.value === 'playing') {
        clearSlideTimer();
        slideTimer = setTimeout(advanceSlide, intervalMs.value);
    }
}

const intervalLabel = computed(() =>
    t('photoViewer.slideshow.seconds', {
        n: Math.round(intervalMs.value / 1000),
    }),
);

/** Slides cross-fade in place during a slideshow and for reduced motion. */
const fading = computed(() => slideshow.value !== 'off' || reducedMotion.value);

function kenBurnsFor(photo: Photo): number | null {
    if (
        slideshow.value === 'off' ||
        reducedMotion.value ||
        photo.kind !== 'image'
    ) {
        return null;
    }

    const at = props.items.indexOf(photo);

    return ((at % 4) + 4) % 4;
}

// ── Details panel ───────────────────────────────────────────────────────────

const INFO_KEY = 'cloudspace.viewer.info';

function readInfoPreference(): boolean {
    try {
        return window.localStorage.getItem(INFO_KEY) === '1';
    } catch {
        return false;
    }
}

/** The panel stays open across photos; on wide screens across visits too. */
const infoOpen = ref(!phone.value && readInfoPreference());

watch(infoOpen, (open) => {
    if (phone.value) {
        return;
    }

    try {
        window.localStorage.setItem(INFO_KEY, open ? '1' : '0');
    } catch {
        // Private mode: the choice lasts for this visit only.
    }
});

/** The panel sits beside the photo on wide screens, over it on phones. */
const panelBeside = computed(() => infoOpen.value && !phone.value);
const stageRight = computed(() =>
    panelBeside.value ? `${PANEL_WIDTH + PANEL_GAP * 2}px` : '0px',
);

// ── Share and albums ────────────────────────────────────────────────────────

const shareFor = ref<Photo | null>(null);
const albumFor = ref<string[] | null>(null);

function openShare(): void {
    if (current.value) {
        shareFor.value = current.value;
    }
}

function openAddToAlbum(): void {
    if (current.value) {
        albumFor.value = [current.value.id];
    }
}

// ── Full screen ─────────────────────────────────────────────────────────────

const fullscreenSupported =
    typeof document !== 'undefined' && document.fullscreenEnabled;
const fullscreen = ref(false);

function onFullscreenChange(): void {
    fullscreen.value = document.fullscreenElement !== null;
}

async function toggleFullscreen(): Promise<void> {
    if (!fullscreenSupported) {
        return;
    }

    if (document.fullscreenElement) {
        await document.exitFullscreen().catch(() => undefined);
    } else {
        await root.value?.requestFullscreen().catch(() => undefined);
    }
}

// ── Keyboard and focus ──────────────────────────────────────────────────────

function isTypingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    return (
        target.isContentEditable ||
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)
    );
}

const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])';

/** Tab and Shift+Tab stay inside the viewer (or its share dialog). */
function trapFocus(event: KeyboardEvent): void {
    const container =
        (shareFor.value
            ? root.value?.querySelector<HTMLElement>('[data-overlay="share"]')
            : null) ?? root.value;

    if (!container) {
        return;
    }

    const list = Array.from(
        container.querySelectorAll<HTMLElement>(FOCUSABLE),
    ).filter(
        (element) =>
            element.getClientRects().length > 0 &&
            !element.closest('[aria-hidden="true"], [inert]'),
    );

    if (list.length === 0) {
        event.preventDefault();

        return;
    }

    const first = list[0];
    const last = list[list.length - 1];
    const active = document.activeElement;

    if (event.shiftKey && (active === first || !container.contains(active))) {
        event.preventDefault();
        last.focus();
    } else if (
        !event.shiftKey &&
        (active === last || !container.contains(active))
    ) {
        event.preventDefault();
        first.focus();
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (event.defaultPrevented) {
        return;
    }

    if (event.key === 'Tab') {
        if (!albumFor.value) {
            showChrome();
            trapFocus(event);
        }

        return;
    }

    if (
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        isTypingTarget(event.target)
    ) {
        return;
    }

    // The share dialog relies on its host for Escape.
    if (shareFor.value) {
        if (event.key === 'Escape') {
            event.preventDefault();
            shareFor.value = null;
        }

        return;
    }

    if (albumFor.value) {
        return;
    }

    const target = event.target as HTMLElement | null;
    const onControl =
        target instanceof HTMLButtonElement ||
        target instanceof HTMLAnchorElement;

    switch (event.key) {
        case 'Escape':
            event.preventDefault();

            if (slideshow.value !== 'off') {
                stopSlideshow();
            } else if (zoom.scale > 1.01) {
                resetZoom(true);
            } else if (infoOpen.value && phone.value) {
                infoOpen.value = false;
            } else {
                close();
            }

            break;
        case 'ArrowLeft':
            event.preventDefault();
            prev();
            break;
        case 'ArrowRight':
            event.preventDefault();
            next();
            break;
        case ' ':
        case 'Spacebar':
            // A focused button or link handles Space itself.
            if (onControl) {
                return;
            }

            event.preventDefault();

            if (isVideo.value && slideshow.value === 'off') {
                activeVideo.value?.togglePlay();
            } else {
                toggleSlideshow();
            }

            break;
        case 'i':
        case 'I':
            event.preventDefault();
            infoOpen.value = !infoOpen.value;
            break;
        case 'f':
        case 'F':
            event.preventDefault();
            void toggleFullscreen();
            break;
        case 'm':
        case 'M':
            if (isVideo.value) {
                event.preventDefault();
                activeVideo.value?.toggleMute();
            }

            break;
        case '+':
        case '=':
            event.preventDefault();
            zoomTo(zoom.scale * 1.5, { x: 0, y: 0 }, true);
            break;
        case '-':
        case '_':
            event.preventDefault();
            zoomTo(zoom.scale / 1.5, { x: 0, y: 0 }, true);
            break;
        case '0':
            event.preventDefault();
            resetZoom(true);
            break;
        case 'Delete':
            if (current.value) {
                event.preventDefault();
                emit('trash', current.value);
            }

            break;
    }
}

let returnFocus: HTMLElement | null = null;

onMounted(() => {
    returnFocus =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    window.addEventListener('keydown', onKeydown);
    document.addEventListener('fullscreenchange', onFullscreenChange);

    // The first frame already knows the stage (no spinner while the
    // resize observer reports it).
    if (track.value) {
        stage.value = {
            width: track.value.clientWidth,
            height: track.value.clientHeight,
        };
    }

    void nextTick(() => root.value?.focus({ preventScroll: true }));
    announce();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    clearSlideTimer();

    for (const timer of [idleTimer, settleTimer, singleTapTimer]) {
        if (timer !== null) {
            clearTimeout(timer);
        }
    }

    if (
        document.fullscreenElement &&
        root.value?.contains(document.fullscreenElement)
    ) {
        void document.exitFullscreen().catch(() => undefined);
    }

    if (returnFocus?.isConnected) {
        returnFocus.focus({ preventScroll: true });
    }
});

// ── Title, counter, announcements ───────────────────────────────────────────

const meta = computed(() => photoMeta(current.value));

const titleMain = computed(
    () => longDate(meta.value.taken_at) || current.value?.name || '',
);

const titleTime = computed(() => shortTime(meta.value.taken_at));
const titlePlace = computed(() => placeLabel(meta.value.place));

const sizeLabel = computed(() => {
    const photo = current.value;

    if (!photo) {
        return '';
    }

    return photo.size_raw !== null ? formatBytes(photo.size_raw) : photo.size;
});

const counter = computed(() => {
    const known = Math.max(props.total ?? 0, props.items.length);

    return t('photos.position', {
        current: formatNumber(index.value + 1),
        total: formatNumber(known),
    });
});

const announcement = ref('');

function announce(): void {
    const photo = current.value;

    announcement.value = photo ? `${photo.name}, ${counter.value}` : '';
}

// ── Actions ─────────────────────────────────────────────────────────────────

const menuItems = computed<ViewerMenuItem[]>(() => {
    const photo = current.value;

    if (!photo) {
        return [];
    }

    const list: ViewerMenuItem[] = [];

    if (phone.value) {
        list.push(
            {
                id: 'share',
                icon: 'share',
                label: t('photoViewer.share'),
                run: openShare,
            },
            {
                id: 'album',
                icon: 'library_add',
                label: t('photoViewer.addToAlbum'),
                run: openAddToAlbum,
            },
        );
    }

    if (!wide.value) {
        list.push({
            id: 'slideshow',
            icon: 'slideshow',
            label: t('photoViewer.slideshow.start'),
            run: startSlideshow,
        });
    }

    if (photo.download_url) {
        list.push({
            id: 'download',
            icon: 'download',
            label: t('photos.download'),
            href: photo.download_url,
            download: true,
        });
    }

    if (photo.url) {
        list.push({
            id: 'original',
            icon: 'open_in_new',
            label: t('photos.openOriginal'),
            href: photo.url,
            external: true,
        });
    }

    if (fullscreenSupported && !phone.value) {
        list.push({
            id: 'fullscreen',
            icon: fullscreen.value ? 'fullscreen_exit' : 'fullscreen',
            label: fullscreen.value
                ? t('photoViewer.exitFullscreen')
                : t('photoViewer.fullscreen'),
            run: () => void toggleFullscreen(),
        });
    }

    list.push({
        id: 'folder',
        icon: 'folder_open',
        label: t('photos.showInFolder'),
        run: () => emit('show-in-folder', photo),
    });

    for (const action of props.extraActions?.(photo) ?? []) {
        list.push({
            id: action.id,
            icon: action.icon,
            label: action.label,
            fill: action.fill,
            danger: action.danger,
            disabled: action.disabled,
            run: action.run,
        });
    }

    return list;
});

const buttonClass =
    'flex size-10 shrink-0 items-center justify-center rounded-full text-on-surface transition-colors hover:bg-on-surface/10 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none';

/** The floating pills that hold the controls over the photo. */
const pillClass =
    'rounded-full bg-surface-container/80 shadow-elevation-2 ring-1 ring-outline-variant/40 backdrop-blur-xl';

const arrowClass =
    'absolute top-1/2 z-10 flex size-12 -translate-y-1/2 items-center justify-center rounded-full bg-surface-container/70 text-on-surface shadow-elevation-2 ring-1 ring-outline-variant/40 backdrop-blur-xl transition-[opacity,background-color] duration-200 hover:bg-surface-container-high/90 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none';

/** Bottom offset of the video bar: above the filmstrip while it shows. */
const videoBarBottom = computed(() =>
    chromeVisible.value && slideshow.value === 'off' ? 108 : 20,
);
</script>

<template>
    <div
        ref="root"
        class="dark fixed inset-0 z-50 overflow-hidden overscroll-contain bg-black text-white outline-none select-none"
        :class="cursorHidden ? 'cursor-none' : ''"
        role="dialog"
        aria-modal="true"
        :aria-label="current?.name ?? t('photos.title')"
        tabindex="-1"
        data-lightbox
        @pointermove="onRootPointerMove"
        @pointerdown.capture="onRootPointerDown"
        @focusin="onFocusIn"
        @wheel="onRootWheel"
    >
        <div class="dark absolute inset-0">
            <!-- Ambient backdrop: the photo, blurred and dimmed -->
            <div
                ref="backdrop"
                class="pointer-events-none absolute inset-0 overflow-hidden"
                aria-hidden="true"
            >
                <Transition name="viewer-ambient">
                    <div
                        v-if="current?.thumb_url"
                        :key="current.id"
                        class="absolute inset-0"
                    >
                        <div
                            class="viewer-ambient"
                            :style="{
                                backgroundImage: `url('${current.thumb_url}')`,
                            }"
                        ></div>
                    </div>
                </Transition>
                <div
                    class="absolute inset-0 bg-[radial-gradient(ellipse_at_center,transparent_0%,rgb(0_0_0/0.55)_70%,rgb(0_0_0/0.85)_100%)]"
                ></div>
            </div>

            <!-- Stage -->
            <div
                ref="track"
                class="viewer-track absolute inset-y-0 left-0 touch-none"
                :class="[
                    fading ? 'is-fading' : '',
                    zoomed ? 'cursor-grab active:cursor-grabbing' : '',
                ]"
                :style="{ right: stageRight }"
                @pointerdown="onPointerDown"
                @pointermove="onPointerMove"
                @pointerup="onPointerUp"
                @pointercancel="onPointerUp"
                @wheel="onTrackWheel"
                @dblclick.prevent
            >
                <div
                    v-for="slide in slides"
                    :key="slide.photo.id"
                    class="viewer-slide absolute inset-0"
                    :class="[
                        slide.pos === 0 ? 'is-current' : '',
                        appearId === slide.photo.id ? 'viewer-appear' : '',
                    ]"
                    :style="{ '--pos': String(slide.pos) }"
                    :aria-hidden="slide.pos === 0 ? undefined : 'true'"
                >
                    <template v-if="slide.photo.kind === 'video'">
                        <ViewerVideo
                            v-if="slide.pos === 0"
                            :ref="setActiveVideo"
                            v-model:muted="muted"
                            :photo="slide.photo"
                            :autoplay="slideshow === 'playing'"
                            :chrome-visible="chromeVisible"
                            :controls-bottom="videoBarBottom"
                            @playing="videoPlaying = $event"
                            @ended="onVideoEnded"
                            @failed="onVideoFailed"
                        />
                        <div
                            v-else
                            class="absolute inset-0 flex items-center justify-center"
                        >
                            <img
                                v-if="slide.photo.thumb_url"
                                :src="slide.photo.thumb_url"
                                alt=""
                                class="max-h-full max-w-full object-contain"
                                draggable="false"
                            />
                        </div>
                    </template>
                    <ViewerSlide
                        v-else
                        :photo="slide.photo"
                        :active="slide.pos === 0"
                        :stage="stage"
                        :zoom="slide.pos === 0 ? settledScale : 1"
                        :ken-burns="kenBurnsFor(slide.photo)"
                        :ken-burns-ms="intervalMs + FADE_MS * 2"
                        :ken-burns-running="
                            slide.pos === 0 && slideshow === 'playing'
                        "
                        @natural="onNatural"
                        @ready="onReady"
                    />
                </div>
            </div>

            <!-- Previous / next (mouse) -->
            <template v-if="canHover && slideshow === 'off'">
                <button
                    v-if="canPrev"
                    type="button"
                    :class="[
                        arrowClass,
                        'left-4',
                        chromeVisible ? '' : 'pointer-events-none opacity-0',
                    ]"
                    :title="t('photos.previous')"
                    :aria-label="t('photos.previous')"
                    data-chrome
                    data-lightbox-prev
                    @click="prev"
                    @pointerenter="hoveringChrome = true"
                    @pointerleave="hoveringChrome = false"
                >
                    <Icon name="chevron_left" :size="28" />
                </button>
                <button
                    v-if="canNext"
                    type="button"
                    :class="[
                        arrowClass,
                        chromeVisible ? '' : 'pointer-events-none opacity-0',
                    ]"
                    :style="{ right: `calc(${stageRight} + 16px)` }"
                    :title="t('photos.next')"
                    :aria-label="t('photos.next')"
                    data-chrome
                    data-lightbox-next
                    @click="next"
                    @pointerenter="hoveringChrome = true"
                    @pointerleave="hoveringChrome = false"
                >
                    <Icon name="chevron_right" :size="28" />
                </button>
            </template>

            <!-- Top bar -->
            <div
                class="pointer-events-none absolute top-0 left-0 z-20 bg-linear-to-b from-black/55 to-transparent px-2 pt-2 pb-12 transition-opacity duration-300 sm:px-3 sm:pt-3"
                :class="chromeVisible ? 'opacity-100' : 'opacity-0'"
                :style="{ right: stageRight }"
                data-chrome
            >
                <!-- Only the bar itself takes pointers: a swipe can start
                     on the photo under the gradient. -->
                <div
                    class="flex items-center gap-1 sm:gap-2"
                    :class="chromeVisible ? 'pointer-events-auto' : ''"
                    @pointerenter="hoveringChrome = true"
                    @pointerleave="hoveringChrome = false"
                >
                    <button
                        type="button"
                        :class="[buttonClass, pillClass]"
                        :title="t('photoViewer.back')"
                        :aria-label="t('photoViewer.back')"
                        data-lightbox-close
                        @click="close"
                    >
                        <Icon name="arrow_back" />
                    </button>

                    <div v-if="current" class="min-w-0 flex-1 px-1.5">
                        <h2
                            class="truncate type-title-medium text-white drop-shadow-[0_1px_2px_rgb(0_0_0/0.5)]"
                        >
                            {{ titleMain }}
                        </h2>
                        <p
                            class="mt-0.5 flex min-w-0 items-center gap-2.5 type-body-small text-white/80 drop-shadow-[0_1px_2px_rgb(0_0_0/0.5)]"
                        >
                            <span
                                v-if="titleTime"
                                class="shrink-0 tabular-nums"
                                >{{ titleTime }}</span
                            >
                            <span
                                v-if="titlePlace"
                                class="flex min-w-0 items-center gap-0.5"
                            >
                                <Icon
                                    name="location_on"
                                    :size="14"
                                    class="shrink-0"
                                />
                                <span class="truncate">{{ titlePlace }}</span>
                            </span>
                            <span
                                v-if="!titleTime && !titlePlace"
                                class="truncate"
                                >{{ sizeLabel }}</span
                            >
                        </p>
                    </div>

                    <div
                        v-if="current"
                        class="flex shrink-0 items-center gap-0.5 p-1"
                        :class="pillClass"
                    >
                        <button
                            type="button"
                            :class="[
                                buttonClass,
                                infoOpen
                                    ? 'bg-secondary-container text-on-secondary-container hover:bg-secondary-container'
                                    : '',
                            ]"
                            :title="t('photoViewer.info.toggle')"
                            :aria-label="t('photoViewer.info.toggle')"
                            :aria-pressed="infoOpen"
                            aria-keyshortcuts="i"
                            data-viewer-info-toggle
                            @click="infoOpen = !infoOpen"
                        >
                            <Icon name="info" :fill="infoOpen" />
                        </button>
                        <button
                            type="button"
                            :class="buttonClass"
                            :title="
                                current.is_starred
                                    ? t('photos.removeStar')
                                    : t('photos.star')
                            "
                            :aria-label="
                                current.is_starred
                                    ? t('photos.removeStar')
                                    : t('photos.star')
                            "
                            :aria-pressed="current.is_starred"
                            data-lightbox-star
                            @click="emit('star', current)"
                        >
                            <Icon
                                name="star"
                                :fill="current.is_starred"
                                :class="
                                    current.is_starred ? 'text-tertiary' : ''
                                "
                            />
                        </button>
                        <button
                            v-if="!phone"
                            type="button"
                            :class="buttonClass"
                            :title="t('photoViewer.share')"
                            :aria-label="t('photoViewer.share')"
                            data-viewer-share
                            @click="openShare"
                        >
                            <Icon name="share" />
                        </button>
                        <button
                            v-if="!phone"
                            type="button"
                            :class="buttonClass"
                            :title="t('photoViewer.addToAlbum')"
                            :aria-label="t('photoViewer.addToAlbum')"
                            data-lightbox-album
                            @click="openAddToAlbum"
                        >
                            <Icon name="library_add" />
                        </button>
                        <button
                            v-if="wide"
                            type="button"
                            :class="[
                                buttonClass,
                                slideshow !== 'off'
                                    ? 'bg-secondary-container text-on-secondary-container'
                                    : '',
                            ]"
                            :title="
                                slideshow === 'off'
                                    ? t('photoViewer.slideshow.start')
                                    : t('photoViewer.slideshow.stop')
                            "
                            :aria-label="
                                slideshow === 'off'
                                    ? t('photoViewer.slideshow.start')
                                    : t('photoViewer.slideshow.stop')
                            "
                            :aria-pressed="slideshow !== 'off'"
                            data-viewer-slideshow
                            @click="
                                slideshow === 'off'
                                    ? startSlideshow()
                                    : stopSlideshow()
                            "
                        >
                            <Icon
                                name="slideshow"
                                :fill="slideshow !== 'off'"
                            />
                        </button>
                        <button
                            type="button"
                            :class="buttonClass"
                            :title="t('photos.moveToTrash')"
                            :aria-label="t('photos.moveToTrash')"
                            aria-keyshortcuts="Delete"
                            data-lightbox-trash
                            @click="emit('trash', current)"
                        >
                            <Icon name="delete" />
                        </button>
                        <ViewerMenu
                            ref="menu"
                            :items="menuItems"
                            :button-class="buttonClass"
                            @open-change="menuOpen = $event"
                        />
                    </div>
                </div>
            </div>

            <!-- Bottom: filmstrip and counter, or the slideshow controls -->
            <div
                class="pointer-events-none absolute bottom-0 left-0 z-20 px-3 pt-10 pb-[max(12px,env(safe-area-inset-bottom))] transition-opacity duration-300"
                :class="chromeVisible ? 'opacity-100' : 'opacity-0'"
                :style="{ right: stageRight }"
                data-chrome
            >
                <div
                    v-if="slideshow !== 'off'"
                    class="flex justify-center px-4 pb-4"
                >
                    <div
                        class="flex items-center gap-1 p-1"
                        :class="[
                            pillClass,
                            chromeVisible ? 'pointer-events-auto' : '',
                        ]"
                        @pointerenter="hoveringChrome = true"
                        @pointerleave="hoveringChrome = false"
                        role="group"
                        :aria-label="t('photoViewer.slideshow.controls')"
                    >
                        <button
                            type="button"
                            :class="buttonClass"
                            :title="
                                slideshow === 'playing'
                                    ? t('photoViewer.slideshow.pause')
                                    : t('photoViewer.slideshow.resume')
                            "
                            :aria-label="
                                slideshow === 'playing'
                                    ? t('photoViewer.slideshow.pause')
                                    : t('photoViewer.slideshow.resume')
                            "
                            aria-keyshortcuts="Space"
                            @click="toggleSlideshow"
                        >
                            <Icon
                                :name="
                                    slideshow === 'playing'
                                        ? 'pause'
                                        : 'play_arrow'
                                "
                                fill
                            />
                        </button>
                        <button
                            type="button"
                            class="flex h-10 items-center gap-1.5 rounded-full px-3 type-label-large text-on-surface tabular-nums transition-colors hover:bg-on-surface/10 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                            :title="t('photoViewer.slideshow.interval')"
                            :aria-label="`${t('photoViewer.slideshow.interval')}: ${intervalLabel}`"
                            data-viewer-interval
                            @click="cycleInterval"
                        >
                            <Icon name="timer" :size="18" />
                            {{ intervalLabel }}
                        </button>
                        <button
                            type="button"
                            :class="buttonClass"
                            :title="t('photoViewer.slideshow.stop')"
                            :aria-label="t('photoViewer.slideshow.stop')"
                            @click="stopSlideshow"
                        >
                            <Icon name="close" />
                        </button>
                    </div>
                </div>

                <div
                    v-else
                    class="mx-auto flex max-w-[720px] items-center gap-1 py-1 ps-1 pe-4"
                    :class="[
                        pillClass,
                        chromeVisible ? 'pointer-events-auto' : '',
                    ]"
                >
                    <ViewerFilmstrip
                        class="min-w-0 flex-1 rounded-full"
                        :items="items"
                        :index="index"
                        :has-more="hasMore"
                        :reduced-motion="reducedMotion"
                        @select="jump"
                        @need-more="!loadingMore && emit('need-more')"
                        @pointerenter="hoveringChrome = true"
                        @pointerleave="hoveringChrome = false"
                    />
                    <span
                        class="shrink-0 type-label-medium text-on-surface-variant tabular-nums"
                        aria-hidden="true"
                        >{{ counter }}</span
                    >
                </div>
            </div>

            <!-- Waiting for the next page -->
            <div
                v-if="waitingForMore"
                class="pointer-events-none absolute top-1/2 left-1/2 z-10 flex -translate-x-1/2 -translate-y-1/2 items-center gap-2 rounded-full bg-surface-container/85 px-4 py-2 type-body-medium text-on-surface shadow-elevation-2 backdrop-blur-xl"
                role="status"
            >
                <span
                    class="viewer-spinner h-4 w-4 rounded-full border-2 border-white/25 border-t-white"
                ></span>
                {{ t('photos.loadingMore') }}
            </div>

            <p class="sr-only" aria-live="polite">{{ announcement }}</p>
        </div>

        <!-- Details: beside the photo, or a sheet over it on phones -->
        <Transition
            :enter-from-class="phone ? 'translate-y-full' : 'translate-x-full'"
            :leave-to-class="phone ? 'translate-y-full' : 'translate-x-full'"
            enter-active-class="transition-transform duration-300 ease-out motion-reduce:transition-none"
            leave-active-class="transition-transform duration-200 ease-in motion-reduce:transition-none"
        >
            <ViewerInfo
                v-if="infoOpen && current"
                :photo="current"
                :sheet="phone"
                class="absolute z-30"
                :class="
                    phone ? 'inset-x-0 bottom-0' : 'inset-y-3 right-3 w-[360px]'
                "
                @close="infoOpen = false"
            />
        </Transition>

        <ShareDialog
            v-if="shareFor"
            :file="{ id: shareFor.id, name: shareFor.name, type: 'file' }"
            @close="shareFor = null"
        />

        <AddToAlbumDialog
            v-if="albumFor"
            :ids="albumFor"
            :exclude-album-id="albumId"
            @close="albumFor = null"
        />
    </div>
</template>
