<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type * as Leaflet from 'leaflet';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { show as autoShow } from '@/actions/App/Http/Controllers/Photos/AutoAlbumsController';
import { index as mapIndex } from '@/actions/App/Http/Controllers/Photos/PhotoMapController';
import Icon from '@/components/Icon.vue';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type { PlaceCity, PlaceCountry } from '@/components/photos/types';
import 'leaflet/dist/leaflet.css';

/**
 * The Places tab: the countries and cities where the photos were taken
 * (offline reverse geocoding of the position in each photo). On top a small
 * map with one photo pin per city, then chips to show one country, then
 * the cities as photo cards. A country or a city opens as an automatic
 * album; the map opens the full Map tab.
 */
const props = defineProps<{
    countries: PlaceCountry[];
}>();

const { t, n } = useI18n();

/** The country shown, or null for all of them. */
const country = ref<string | null>(null);

const cityCount = computed(() =>
    props.countries.reduce((sum, c) => sum + c.cities.length, 0),
);

const shown = computed(() =>
    country.value === null
        ? props.countries
        : props.countries.filter((c) => c.code === country.value),
);

const pinned = computed(() =>
    shown.value.flatMap((c) =>
        c.cities.filter(
            (city): city is PlaceCity & { lat: number; lng: number } =>
                typeof city.lat === 'number' && typeof city.lng === 'number',
        ),
    ),
);

function pick(code: string | null): void {
    country.value = country.value === code ? null : code;
}

// --- The small map -------------------------------------------------------

const mapEl = ref<HTMLElement | null>(null);
const mapReady = ref(false);
let L: typeof Leaflet | null = null;
let map: Leaflet.Map | null = null;
let pins: Leaflet.LayerGroup | null = null;

function escapeHtml(value: string): string {
    return value.replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c] as string,
    );
}

function pinHtml(city: PlaceCity): string {
    const inner = city.cover?.thumb_url
        ? `<img src="${escapeHtml(city.cover.thumb_url)}" alt="" draggable="false">`
        : '<span class="cs-places-pin-empty"></span>';

    return `<span class="cs-places-pin" title="${escapeHtml(city.name)}">${inner}</span>`;
}

function drawPins(): void {
    if (!L || !map) {
        return;
    }

    pins?.remove();
    const leaflet = L;
    pins = leaflet.layerGroup(
        pinned.value.map((city) =>
            leaflet.marker([city.lat, city.lng], {
                icon: leaflet.divIcon({
                    html: pinHtml(city),
                    className: 'cs-places-icon',
                    iconSize: leaflet.point(36, 36),
                }),
                interactive: false,
                keyboard: false,
            }),
        ),
    );
    pins.addTo(map);

    const points = pinned.value.map(
        (city) => [city.lat, city.lng] as [number, number],
    );

    if (points.length === 1) {
        map.setView(points[0], 9);
    } else if (points.length > 1) {
        map.fitBounds(leaflet.latLngBounds(points), {
            padding: [36, 36],
            maxZoom: 9,
        });
    }
}

onMounted(async () => {
    if (pinned.value.length === 0) {
        return;
    }

    const module = await import('leaflet');
    L = (module.default ?? module) as typeof Leaflet;

    await nextTick();

    if (!mapEl.value) {
        return;
    }

    // A picture, not a tool: the Map tab is one click away.
    map = L.map(mapEl.value, {
        zoomControl: false,
        attributionControl: false,
        dragging: false,
        scrollWheelZoom: false,
        doubleClickZoom: false,
        boxZoom: false,
        keyboard: false,
        touchZoom: false,
        worldCopyJump: true,
        minZoom: 1,
    });

    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution:
            '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
        // The page sends no Referer to other origins; the OSM tile policy
        // asks for one, so the tiles carry the origin only.
        referrerPolicy: 'strict-origin-when-cross-origin',
    }).addTo(map);
    L.control.attribution({ position: 'bottomleft', prefix: false }).addTo(map);

    drawPins();
    mapReady.value = true;
});

watch(pinned, drawPins);

onBeforeUnmount(() => {
    map?.remove();
    map = null;
});
</script>

<template>
    <Head :title="t('gallery.places.title')" />

    <div class="p-4 sm:p-6 md:p-8">
        <div class="mb-4 min-w-0">
            <h1 class="truncate type-headline-medium text-on-surface">
                {{ t('photos.title') }}
            </h1>
            <p
                class="mt-0.5 type-body-medium text-on-surface-variant"
                data-places-count
            >
                {{ t('gallery.places.count', cityCount) }}
                <template v-if="countries.length > 0">
                    · {{ t('gallery.places.countries', countries.length) }}
                </template>
            </p>
        </div>

        <PhotosTabs active="places" />

        <div
            v-if="!countries.length"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="location_off" :size="32" />
            </div>
            <h3 class="mb-2 type-title-large text-on-surface">
                {{ t('gallery.places.emptyTitle') }}
            </h3>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{ t('gallery.places.emptyHint') }}
            </p>
        </div>

        <template v-else>
            <!-- The small map: a picture of where the photos are. -->
            <div
                v-if="pinned.length"
                class="relative mb-5 h-44 overflow-hidden rounded-3xl bg-surface-container sm:h-56"
                data-places-map
            >
                <!-- Leaflet adds its own classes to the map element: the fade
                     lives on a wrapper, so Vue never rewrites them. -->
                <div
                    class="h-full w-full transition-opacity duration-300"
                    :class="mapReady ? 'opacity-100' : 'opacity-0'"
                >
                    <div
                        ref="mapEl"
                        class="cs-places-map h-full w-full"
                        aria-hidden="true"
                    />
                </div>
                <Link
                    :href="mapIndex.url()"
                    class="absolute right-3 bottom-3 z-[500] flex h-10 items-center gap-1.5 rounded-full bg-surface-container-lowest px-4 type-label-large text-on-surface shadow-elevation-2 transition-colors hover:bg-surface-container-low focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                >
                    <Icon name="map" :size="18" />
                    {{ t('gallery.places.openMap') }}
                </Link>
            </div>

            <!-- One chip per country. -->
            <nav
                v-if="countries.length > 1"
                class="-mx-4 mb-5 scrollbar-none flex gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:px-0"
                :aria-label="t('gallery.places.filter')"
            >
                <button
                    type="button"
                    class="flex h-9 shrink-0 items-center gap-1.5 rounded-full border px-3.5 type-label-large transition-colors"
                    :class="
                        country === null
                            ? 'border-transparent bg-secondary-container text-on-secondary-container'
                            : 'border-outline-variant text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface'
                    "
                    :aria-pressed="country === null"
                    @click="pick(null)"
                >
                    <Icon v-if="country === null" name="check" :size="18" />
                    {{ t('gallery.places.all') }}
                </button>
                <button
                    v-for="c in countries"
                    :key="c.code"
                    type="button"
                    class="flex h-9 shrink-0 items-center gap-1.5 rounded-full border px-3.5 type-label-large transition-colors"
                    :class="
                        country === c.code
                            ? 'border-transparent bg-secondary-container text-on-secondary-container'
                            : 'border-outline-variant text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface'
                    "
                    :aria-pressed="country === c.code"
                    :data-country-chip="c.code"
                    @click="pick(c.code)"
                >
                    <Icon v-if="country === c.code" name="check" :size="18" />
                    {{ c.name }}
                    <span class="opacity-70">{{ n(c.count) }}</span>
                </button>
            </nav>

            <div class="space-y-8">
                <section
                    v-for="c in shown"
                    :key="c.code"
                    :data-country="c.code"
                >
                    <header class="mb-3 flex items-center gap-3">
                        <span
                            class="flex h-8 min-w-8 items-center justify-center rounded-lg bg-surface-container-high px-1.5 type-label-medium tracking-wide text-on-surface-variant"
                            aria-hidden="true"
                            >{{ c.code }}</span
                        >
                        <div class="min-w-0 flex-1">
                            <h2
                                class="truncate type-title-large text-on-surface"
                            >
                                {{ c.name }}
                            </h2>
                            <p class="type-body-small text-on-surface-variant">
                                {{ t('gallery.places.photos', c.count) }}
                                ·
                                {{ t('gallery.places.count', c.cities.length) }}
                            </p>
                        </div>
                        <Link
                            :href="autoShow.url(c.album_key)"
                            class="flex h-9 shrink-0 items-center gap-1 rounded-full px-3 type-label-large text-primary transition-colors hover:bg-primary/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        >
                            {{ t('gallery.places.seeAll') }}
                            <Icon name="chevron_right" :size="18" />
                        </Link>
                    </header>

                    <div
                        class="grid grid-cols-2 gap-3 sm:grid-cols-[repeat(auto-fill,minmax(176px,1fr))] sm:gap-4"
                    >
                        <Link
                            v-for="city in c.cities"
                            :key="city.id"
                            :href="autoShow.url(city.album_key)"
                            class="group relative block aspect-[3/4] min-w-0 overflow-hidden rounded-3xl bg-surface-container outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface"
                            :data-place-id="city.id"
                        >
                            <img
                                v-if="city.cover?.thumb_url"
                                :src="city.cover.thumb_url"
                                alt=""
                                class="absolute inset-0 h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                                loading="lazy"
                                decoding="async"
                                draggable="false"
                            />
                            <div
                                v-else
                                class="absolute inset-0 flex items-center justify-center text-on-surface-variant"
                            >
                                <Icon name="location_on" :size="40" />
                            </div>
                            <!-- Scrim so the name reads on any photo. -->
                            <div
                                class="pointer-events-none absolute inset-x-0 bottom-0 h-2/3 bg-linear-to-t from-media/75 via-media/30 to-transparent"
                            />
                            <div
                                class="absolute inset-x-0 bottom-0 p-3 text-on-media sm:p-4"
                            >
                                <p
                                    class="truncate type-title-medium"
                                    :title="city.name"
                                >
                                    {{ city.name }}
                                </p>
                                <p
                                    class="truncate type-body-small text-on-media/80"
                                >
                                    <template v-if="city.region"
                                        >{{ city.region }} ·
                                    </template>
                                    {{ t('gallery.places.photos', city.count) }}
                                </p>
                            </div>
                        </Link>
                    </div>
                </section>
            </div>

            <p class="pt-8 type-body-small text-on-surface-variant">
                <a
                    href="https://www.geonames.org/"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="underline-offset-2 hover:underline"
                    >{{ t('gallery.places.attribution') }}</a
                >
            </p>
        </template>
    </div>
</template>

<style>
/* Leaflet builds the markers outside Vue's scope: global, prefixed. */
.cs-places-icon {
    background: transparent;
    border: 0;
}

.cs-places-pin {
    display: block;
    width: 100%;
    height: 100%;
    border-radius: 9999px;
    border: 2px solid var(--color-surface-container-lowest);
    background: var(--color-primary);
    box-shadow: var(--shadow-elevation-2);
    overflow: hidden;
}

.cs-places-icon .cs-places-pin img {
    width: 100%;
    height: 100%;
    max-width: 100%;
    object-fit: cover;
    display: block;
}

.cs-places-map.leaflet-container {
    background: var(--color-surface-container);
    font: inherit;
    cursor: default;
}

.cs-places-map .leaflet-control-attribution {
    background: color-mix(
        in srgb,
        var(--color-surface-container-lowest) 80%,
        transparent
    );
    color: var(--color-on-surface-variant);
    margin: 0 0 12px 12px;
    border-radius: 9999px;
    padding: 1px 8px;
    font-size: 11px;
}

.cs-places-map .leaflet-control-attribution a {
    color: inherit;
}
</style>
