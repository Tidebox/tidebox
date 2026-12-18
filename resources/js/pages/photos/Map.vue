<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import type * as Leaflet from 'leaflet';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    items as itemsAction,
    points as pointsAction,
} from '@/actions/App/Http/Controllers/Photos/PhotoMapController';
import Icon from '@/components/Icon.vue';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';
import Lightbox from '@/components/photos/Lightbox.vue';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type { Photo } from '@/components/photos/types';
import { useLightboxHistory } from '@/components/photos/useLightboxHistory';
import { Button } from '@/components/ui/button';
import { locationHref } from '@/files/actions/location';
import 'leaflet/dist/leaflet.css';
import 'leaflet.markercluster/dist/MarkerCluster.css';

/**
 * The Map tab: every geotagged photo and video on an OpenStreetMap map,
 * clustered (Leaflet + Leaflet.markercluster), filling the page. Pins are
 * round photos with a count; a cluster or a photo opens a floating card
 * (a bottom sheet on phones) named after its place, with the dates and its
 * photos, newest first; a photo of the card opens in the lightbox. Tiles come from tile.openstreetmap.org (the only other
 * host the page talks to, allowed by the CSP img-src), with the
 * attribution the OSM tile policy asks for.
 */

/** [id, lat, lng, thumbnail version or null, 1 for a video] */
type Point = [string, number, number, string | null, 0 | 1];

/** Photos of a cluster loaded in the panel (PhotoMapController::ITEMS_MAX). */
const PANEL_MAX = 500;

const { t, locale } = useI18n();

const container = useTemplateRef<HTMLElement>('container');
const status = ref<'loading' | 'ready' | 'error'>('loading');
const pointCount = ref<number | null>(null);

let L: typeof Leaflet | null = null;
let map: Leaflet.Map | null = null;
let cluster: Leaflet.MarkerClusterGroup | null = null;

/** Marker -> its point (the order of the server: newest first). */
const pointOf = new WeakMap<Leaflet.Marker, { point: Point; order: number }>();
const markerOf = new Map<string, Leaflet.Marker>();

function thumbUrl(point: Point): string | null {
    return point[3]
        ? `/files/${point[0]}/thumb?v=${encodeURIComponent(point[3])}`
        : null;
}

function escapeAttr(value: string): string {
    return value.replace(/&/g, '&amp;').replace(/"/g, '&quot;');
}

function pinHtml(
    point: Point | null,
    count: number | null,
    selected = false,
): string {
    const url = point ? thumbUrl(point) : null;
    const picture = url
        ? `<img src="${escapeAttr(url)}" alt="" loading="lazy" decoding="async" draggable="false">`
        : `<span class="cs-map-pin-empty material-symbols-outlined" aria-hidden="true">${point?.[4] ? 'videocam' : 'image'}</span>`;
    const badge =
        count !== null && count > 1
            ? `<span class="cs-map-pin-count">${count > 9999 ? '9999+' : count}</span>`
            : '';

    return `<div class="cs-map-pin${selected ? ' is-selected' : ''}">${picture}${badge}</div>`;
}

/** The newest point among a cluster's markers that has a thumbnail (else the newest). */
function coverOf(markers: Leaflet.Marker[]): Point | null {
    let best: { point: Point; order: number } | null = null;
    let bestWithThumb: { point: Point; order: number } | null = null;

    for (const marker of markers) {
        const entry = pointOf.get(marker);

        if (!entry) {
            continue;
        }

        if (!best || entry.order < best.order) {
            best = entry;
        }

        if (
            entry.point[3] &&
            (!bestWithThumb || entry.order < bestWithThumb.order)
        ) {
            bestWithThumb = entry;
        }
    }

    return (bestWithThumb ?? best)?.point ?? null;
}

async function loadLeaflet(): Promise<typeof Leaflet> {
    // Leaflet ships as UMD; the markercluster plugin extends the global L.
    const module = await import('leaflet');
    const leaflet = (module.default ?? module) as typeof Leaflet;

    (window as unknown as { L: typeof Leaflet }).L = leaflet;
    await import('leaflet.markercluster');

    return leaflet;
}

async function load(): Promise<void> {
    status.value = 'loading';

    try {
        const [leaflet, response] = await Promise.all([
            L ? Promise.resolve(L) : loadLeaflet(),
            axios.get<{ points: Point[] }>(pointsAction.url()),
        ]);

        L = leaflet;
        pointCount.value = response.data.points.length;
        status.value = 'ready';
        await nextTick();
        draw(response.data.points);
    } catch (error) {
        console.error(error);
        status.value = 'error';
    }
}

function draw(points: Point[]): void {
    if (!L || !container.value || points.length === 0) {
        return;
    }

    if (!map) {
        map = L.map(container.value, {
            worldCopyJump: true,
            zoomControl: false,
            attributionControl: false,
            minZoom: 2,
            maxZoom: 19,
        });

        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution:
                '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
            // The page sends no Referer to other origins; the OSM tile
            // policy asks for one, so the tiles carry the origin only.
            referrerPolicy: 'strict-origin-when-cross-origin',
        }).addTo(map);

        // Bottom left: the place card floats over the right side.
        L.control.attribution({ position: 'bottomleft' }).addTo(map);
    }

    cluster?.remove();
    markerOf.clear();

    const leaflet = L;

    cluster = leaflet.markerClusterGroup({
        chunkedLoading: true,
        showCoverageOnHover: false,
        zoomToBoundsOnClick: false,
        spiderfyOnMaxZoom: false,
        maxClusterRadius: 60,
        iconCreateFunction: (group) =>
            leaflet.divIcon({
                html: pinHtml(
                    coverOf(group.getAllChildMarkers()),
                    group.getChildCount(),
                    group
                        .getAllChildMarkers()
                        .some((marker) => selected.has(marker)),
                ),
                className: 'cs-map-icon',
                iconSize: leaflet.point(56, 56),
            }),
    });

    cluster.on('clusterclick', (event) => {
        const group = (event as unknown as { layer: Leaflet.MarkerCluster })
            .layer;

        openPanel(group.getAllChildMarkers(), group.getBounds());
    });

    cluster.on('click', (event) => {
        const marker = (event as unknown as { layer: Leaflet.Marker }).layer;

        openPanel([marker], null);
    });

    const markers = points.map((point, order) => {
        const marker = leaflet.marker([point[1], point[2]], {
            icon: pinIcon(point, false),
            keyboard: true,
        });

        pointOf.set(marker, { point, order });
        markerOf.set(point[0], marker);

        return marker;
    });

    cluster.addLayers(markers);
    cluster.addTo(map);
    fitAll();
}

function pinIcon(point: Point, isSelected: boolean): Leaflet.DivIcon {
    return L!.divIcon({
        html: pinHtml(point, null, isSelected),
        className: 'cs-map-icon',
        iconSize: L!.point(48, 48),
    });
}

/** The markers of the open card: their pins (or cluster) are outlined. */
const selected = new Set<Leaflet.Marker>();

function select(markers: Leaflet.Marker[]): void {
    const changed = new Set([...selected, ...markers]);

    selected.clear();
    markers.forEach((marker) => selected.add(marker));

    for (const marker of changed) {
        const entry = pointOf.get(marker);

        if (entry) {
            marker.setIcon(pinIcon(entry.point, selected.has(marker)));
        }
    }

    cluster?.refreshClusters();
}

/** Pans the map so the opened place is not hidden by the card. */
function revealBehindCard(at: Leaflet.LatLng | null): void {
    if (!map || !at || !container.value) {
        return;
    }

    const wide = window.matchMedia('(min-width: 64rem)').matches;
    const height = container.value.clientHeight;

    map.panInside(at, {
        paddingTopLeft: [32, 72],
        paddingBottomRight: wide ? [360 + 48, 32] : [32, height * 0.6 + 32],
    });
}

function zoomBy(delta: number): void {
    if (delta > 0) {
        map?.zoomIn();
    } else {
        map?.zoomOut();
    }
}

function fitAll(): void {
    if (!map || !cluster) {
        return;
    }

    const bounds = cluster.getBounds();

    if (bounds.isValid()) {
        map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
    } else {
        map.setView([20, 0], 2);
    }
}

// ── Panel with the photos of a cluster ──────────────────────────────────

const panelOpen = ref(false);
const panelLoading = ref(false);
const panelError = ref(false);
const panelTotal = ref(0);
const panelItems = shallowRef<Photo[]>([]);
let panelBounds: Leaflet.LatLngBounds | null = null;
let panelRequest = 0;

async function openPanel(
    markers: Leaflet.Marker[],
    bounds: Leaflet.LatLngBounds | null,
): Promise<void> {
    const ids = markers
        .map((marker) => pointOf.get(marker))
        .filter((entry) => entry !== undefined)
        .sort((a, b) => a.order - b.order)
        .map((entry) => entry.point[0]);

    panelBounds = bounds;
    select(markers);
    revealBehindCard(bounds?.getCenter() ?? markers[0]?.getLatLng() ?? null);
    panelOpen.value = true;
    panelTotal.value = ids.length;
    panelItems.value = [];
    panelError.value = false;
    panelLoading.value = true;

    const request = ++panelRequest;

    try {
        const response = await axios.post<{ items: Photo[] }>(
            itemsAction.url(),
            { ids: ids.slice(0, PANEL_MAX) },
        );

        if (request === panelRequest) {
            panelItems.value = response.data.items;
        }
    } catch {
        if (request === panelRequest) {
            panelError.value = true;
        }
    } finally {
        if (request === panelRequest) {
            panelLoading.value = false;
        }
    }
}

function closePanel(): void {
    panelOpen.value = false;
    panelRequest++;
    select([]);
}

/** The most specific place every photo of the card shares, if any. */
const panelPlace = computed<{ title: string; detail: string | null } | null>(
    () => {
        const items = panelItems.value;

        if (items.length === 0) {
            return null;
        }

        const only = (key: 'city' | 'region' | 'country'): string | null => {
            const values = new Set(
                items.map((photo) => photo.place?.[key] ?? null),
            );

            return values.size === 1 ? ([...values][0] ?? null) : null;
        };
        const city = only('city');
        const region = only('region');
        const country = only('country');

        if (city) {
            return { title: city, detail: region ?? country };
        }

        if (region) {
            return { title: region, detail: country };
        }

        return country ? { title: country, detail: null } : null;
    },
);

/** "Aug 2026" or "Mar – Aug 2026" from the photos' dates. */
const panelDates = computed<string | null>(() => {
    const times = panelItems.value
        .map((photo) => (photo.taken_at ? Date.parse(photo.taken_at) : NaN))
        .filter((time) => !Number.isNaN(time));

    if (times.length === 0) {
        return null;
    }

    const format = new Intl.DateTimeFormat(locale.value, {
        month: 'short',
        year: 'numeric',
    });
    const first = format.format(Math.min(...times));
    const last = format.format(Math.max(...times));

    return first === last ? first : `${first} – ${last}`;
});

const panelSubtitle = computed(() =>
    [
        panelPlace.value?.detail,
        t('gallery.map.panelCount', panelTotal.value),
        panelDates.value,
    ]
        .filter(Boolean)
        .join(' · '),
);

function zoomToPanel(): void {
    if (map && panelBounds?.isValid()) {
        map.fitBounds(panelBounds, { padding: [40, 40] });
    }
}

// ── Lightbox ────────────────────────────────────────────────────────────

const lightboxId = shallowRef<string | null>(null);
const indexById = computed(
    () => new Map(panelItems.value.map((photo, i) => [photo.id, i])),
);

const lightboxIndex = computed({
    get: () =>
        lightboxId.value === null
            ? -1
            : (indexById.value.get(lightboxId.value) ?? -1),
    set: (index: number) => {
        const photo = panelItems.value[index];

        if (photo) {
            lightboxId.value = photo.id;
            lightboxHistory.moved(photo.id);
        }
    },
});

const lightboxHistory = useLightboxHistory({
    show: (id) => {
        if (!indexById.value.has(id)) {
            return false;
        }

        lightboxId.value = id;

        return true;
    },
    hide: () => {
        lightboxId.value = null;
    },
});

function showInFolder(photo: Photo): void {
    lightboxHistory.abandon();
    router.visit(locationHref({ id: photo.id, parent_id: photo.parent_id }));
}

function trash(photo: Photo): void {
    const at = indexById.value.get(photo.id) ?? -1;
    const neighbour =
        panelItems.value[at + 1] ?? panelItems.value[at - 1] ?? null;
    let succeeded = false;

    if (neighbour) {
        lightboxId.value = neighbour.id;
        lightboxHistory.moved(neighbour.id);
    } else {
        lightboxHistory.close();
    }

    panelItems.value = panelItems.value.filter((p) => p.id !== photo.id);
    panelTotal.value = Math.max(0, panelTotal.value - 1);

    const marker = markerOf.get(photo.id);

    if (marker && cluster) {
        cluster.removeLayer(marker);
        markerOf.delete(photo.id);
        pointCount.value = Math.max(0, (pointCount.value ?? 1) - 1);
    }

    router.post(
        '/files/bulk',
        { action: 'trash', ids: [photo.id] },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['flash'],
            onSuccess: () => {
                succeeded = true;
                toast.success(t('photos.trashed', 1));
            },
            onFinish: () => {
                if (!succeeded) {
                    toast.error(t('photos.trashFailed'));
                    void load();
                }
            },
        },
    );
}

function toggleStar(photo: Photo): void {
    const starred = !photo.is_starred;

    panelItems.value = panelItems.value.map((p) =>
        p.id === photo.id ? { ...p, is_starred: starred } : p,
    );

    router.patch(
        `/files/${photo.id}`,
        { is_starred: starred },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['flash'],
            onError: () => toast.error(t('photos.starFailed')),
        },
    );
}

const albumIds = ref<string[] | null>(null);

// ── Lifecycle ───────────────────────────────────────────────────────────

onMounted(() => {
    void load();
});

onBeforeUnmount(() => {
    map?.remove();
    map = null;
    selected.clear();
    cluster = null;
    markerOf.clear();
});
</script>

<template>
    <Head :title="t('gallery.map.title')" />

    <Teleport to="body">
        <Lightbox
            v-if="lightboxIndex >= 0"
            v-model:index="lightboxIndex"
            :items="panelItems"
            :has-more="false"
            :loading-more="false"
            :total="panelItems.length"
            @close="lightboxHistory.close()"
            @need-more="() => {}"
            @trash="trash"
            @star="toggleStar"
            @show-in-folder="showInFolder"
        >
            <template #actions="{ photo, buttonClass }">
                <button
                    v-if="photo"
                    type="button"
                    :class="buttonClass"
                    :title="t('albums.add.action')"
                    :aria-label="t('albums.add.action')"
                    @click="albumIds = [photo.id]"
                >
                    <Icon name="photo_album" />
                </button>
            </template>
        </Lightbox>
    </Teleport>

    <AddToAlbumDialog
        v-if="albumIds"
        :ids="albumIds"
        @close="albumIds = null"
    />

    <div class="flex min-h-0 flex-1 flex-col p-4 sm:p-6 md:p-8">
        <div class="mb-4 min-w-0">
            <h1 class="truncate type-headline-medium text-on-surface">
                {{ t('photos.title') }}
            </h1>
            <p
                class="mt-0.5 type-body-medium text-on-surface-variant"
                data-map-count
            >
                {{
                    pointCount === null
                        ? t('gallery.map.loading')
                        : t('gallery.map.count', pointCount)
                }}
            </p>
        </div>

        <PhotosTabs active="map" />

        <div
            v-if="status === 'error'"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center"
            role="alert"
        >
            <span
                class="mb-4 flex size-14 items-center justify-center rounded-full bg-error-container text-on-error-container"
            >
                <Icon name="wrong_location" :size="28" />
            </span>
            <p class="mb-4 type-body-large text-on-surface">
                {{ t('gallery.map.error') }}
            </p>
            <Button variant="tonal" @click="load">
                <Icon name="refresh" :size="18" />
                {{ t('gallery.map.retry') }}
            </Button>
        </div>

        <div
            v-else-if="status === 'ready' && pointCount === 0"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
        >
            <span
                class="mb-4 flex size-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="location_off" :size="32" />
            </span>
            <h2 class="mb-2 type-title-large text-on-surface">
                {{ t('gallery.map.emptyTitle') }}
            </h2>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{ t('gallery.map.emptyHint') }}
            </p>
        </div>

        <div
            v-else
            class="relative isolate min-h-[420px] flex-1 overflow-hidden rounded-[28px] bg-surface-container"
            style="height: calc(100dvh - 15rem)"
        >
            <div ref="container" class="cs-map absolute inset-0" data-map></div>

            <div
                v-if="status === 'loading'"
                class="absolute inset-0 z-[500] flex items-center justify-center bg-surface-container"
                role="status"
            >
                <span
                    class="flex items-center gap-2 type-body-medium text-on-surface-variant"
                >
                    <Icon
                        name="progress_activity"
                        :size="20"
                        class="animate-spin text-primary"
                    />
                    {{ t('gallery.map.loading') }}
                </span>
            </div>

            <!-- Floating controls -->
            <div
                v-if="status === 'ready'"
                class="absolute top-3 left-3 z-[1001] flex items-center gap-2"
            >
                <div
                    class="flex overflow-hidden rounded-full bg-surface-container-high shadow-elevation-2"
                >
                    <button
                        type="button"
                        class="flex size-10 items-center justify-center text-on-surface hover:bg-on-surface/8 focus-visible:bg-on-surface/12 focus-visible:outline-none"
                        :title="t('gallery.map.zoomIn')"
                        :aria-label="t('gallery.map.zoomIn')"
                        @click="zoomBy(1)"
                    >
                        <Icon name="add" :size="20" />
                    </button>
                    <span class="my-2 w-px bg-outline-variant" />
                    <button
                        type="button"
                        class="flex size-10 items-center justify-center text-on-surface hover:bg-on-surface/8 focus-visible:bg-on-surface/12 focus-visible:outline-none"
                        :title="t('gallery.map.zoomOut')"
                        :aria-label="t('gallery.map.zoomOut')"
                        @click="zoomBy(-1)"
                    >
                        <Icon name="remove" :size="20" />
                    </button>
                </div>
                <button
                    type="button"
                    class="flex h-10 items-center gap-2 rounded-full bg-surface-container-high px-4 type-label-large text-on-surface shadow-elevation-2 hover:bg-surface-container-highest focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    data-map-fit
                    @click="fitAll"
                >
                    <Icon name="zoom_out_map" :size="18" />
                    {{ t('gallery.map.fit') }}
                </button>
            </div>

            <!-- The card of the place: floating on the right, a bottom sheet on phones -->
            <Transition
                enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
                enter-from-class="translate-y-4 opacity-0 lg:translate-x-4 lg:translate-y-0"
                leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
                leave-to-class="translate-y-4 opacity-0 lg:translate-x-4 lg:translate-y-0"
            >
                <aside
                    v-if="panelOpen"
                    class="absolute inset-x-3 bottom-3 z-[1001] flex max-h-[60%] min-h-0 flex-col rounded-3xl bg-surface-container-low shadow-elevation-3 lg:inset-x-auto lg:top-3 lg:right-3 lg:max-h-none lg:w-[360px]"
                    :aria-label="
                        panelPlace?.title ?? t('gallery.map.panelTitle')
                    "
                    data-map-panel
                >
                    <div class="flex items-start gap-2 px-5 pt-4 pb-3">
                        <div class="min-w-0 flex-1">
                            <h2
                                class="truncate type-title-large text-on-surface"
                                data-map-place
                            >
                                {{
                                    panelPlace?.title ??
                                    t('gallery.map.panelTitle')
                                }}
                            </h2>
                            <p
                                class="mt-0.5 truncate type-body-medium text-on-surface-variant"
                            >
                                {{ panelSubtitle }}
                            </p>
                        </div>
                        <Button
                            v-if="panelBounds"
                            variant="ghost"
                            size="icon"
                            :title="t('gallery.map.zoomHere')"
                            :aria-label="t('gallery.map.zoomHere')"
                            @click="zoomToPanel"
                        >
                            <Icon name="zoom_in" :size="20" />
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            class="-me-2"
                            :title="t('gallery.map.panelClose')"
                            :aria-label="t('gallery.map.panelClose')"
                            @click="closePanel"
                        >
                            <Icon name="close" :size="20" />
                        </Button>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto px-3 pb-3">
                        <div
                            v-if="panelLoading"
                            class="grid grid-cols-3 gap-1.5"
                            role="status"
                            :aria-label="t('gallery.map.panelLoading')"
                        >
                            <span
                                v-for="n in Math.min(panelTotal, 6)"
                                :key="n"
                                class="aspect-square animate-pulse rounded-2xl bg-surface-container-highest"
                            />
                        </div>
                        <p
                            v-else-if="panelError"
                            class="px-2 py-3 type-body-medium text-error"
                            role="alert"
                        >
                            {{ t('gallery.map.panelError') }}
                        </p>
                        <template v-else>
                            <div class="grid grid-cols-3 gap-1.5">
                                <button
                                    v-for="photo in panelItems"
                                    :key="photo.id"
                                    type="button"
                                    class="group relative flex aspect-square items-center justify-center overflow-hidden rounded-2xl bg-surface-container-highest focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-container-low focus-visible:outline-none"
                                    :title="photo.name"
                                    :data-map-photo="photo.id"
                                    @click="lightboxHistory.open(photo.id)"
                                >
                                    <img
                                        v-if="photo.thumb_url"
                                        :src="photo.thumb_url"
                                        :alt="photo.name"
                                        class="size-full object-cover"
                                        loading="lazy"
                                        decoding="async"
                                        draggable="false"
                                    />
                                    <Icon
                                        v-else
                                        :name="
                                            photo.kind === 'video'
                                                ? 'videocam'
                                                : 'image'
                                        "
                                        :size="24"
                                        class="text-on-surface-variant"
                                    />
                                    <span
                                        class="pointer-events-none absolute inset-0 bg-on-surface/0 transition-colors group-hover:bg-on-surface/8"
                                    />
                                    <span
                                        v-if="photo.kind === 'video'"
                                        class="pointer-events-none absolute right-1.5 bottom-1.5 flex size-6 items-center justify-center rounded-full bg-surface-container-lowest/85 text-on-surface"
                                    >
                                        <Icon
                                            name="play_arrow"
                                            fill
                                            :size="16"
                                        />
                                    </span>
                                </button>
                            </div>
                            <p
                                v-if="panelTotal > panelItems.length"
                                class="px-2 pt-3 type-body-small text-on-surface-variant"
                            >
                                {{
                                    t('gallery.map.panelMore', {
                                        shown: panelItems.length,
                                        n: panelTotal,
                                    })
                                }}
                            </p>
                        </template>
                    </div>
                </aside>
            </Transition>
        </div>
    </div>
</template>

<style>
/* Leaflet builds the markers outside Vue's scope: global, prefixed. */
.cs-map-icon {
    background: transparent;
    border: 0;
}

/* A round photo with a ring in the surface colour; the open card's pins
   take a primary ring. */
.cs-map-pin {
    position: relative;
    width: 100%;
    height: 100%;
    border-radius: 9999px;
    border: 3px solid var(--color-surface-container-lowest);
    background: var(--color-surface-container-highest);
    box-shadow: var(--shadow-elevation-2);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition:
        transform 150ms ease,
        border-color 150ms ease;
}

.cs-map-pin:hover {
    transform: scale(1.08);
}

.cs-map-pin.is-selected {
    border-color: var(--color-primary);
    transform: scale(1.12);
}

/* Leaflet's own img rules (max-width: none, auto sizes) are more specific. */
.cs-map-icon .cs-map-pin img {
    width: 100%;
    height: 100%;
    max-width: 100%;
    object-fit: cover;
    border-radius: 9999px;
    display: block;
}

.cs-map-pin-empty {
    font-size: 20px;
    color: var(--color-on-surface-variant);
}

.cs-map-pin-count {
    position: absolute;
    top: -6px;
    right: -6px;
    min-width: 22px;
    height: 22px;
    padding: 0 6px;
    border-radius: 9999px;
    background: var(--color-primary);
    color: var(--color-on-primary);
    font: 600 12px/22px var(--font-sans);
    text-align: center;
    box-shadow: 0 0 0 2px var(--color-surface-container-lowest);
}

.cs-map .leaflet-container {
    font-family: var(--font-sans);
}

.cs-map .leaflet-control-attribution {
    margin: 0 0 8px 12px;
    border-radius: 9999px;
    padding: 1px 8px;
    font-size: 11px;
    background: color-mix(
        in srgb,
        var(--color-surface-container-lowest) 80%,
        transparent
    );
    color: var(--color-on-surface-variant);
}

.cs-map .leaflet-control-attribution a {
    color: var(--color-primary);
}
</style>
