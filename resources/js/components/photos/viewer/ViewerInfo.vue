<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { description as descriptionRoute } from '@/actions/App/Http/Controllers/FileDetailsController';
import Icon from '@/components/Icon.vue';
import type { Photo } from '@/components/photos/types';
import { formatBytes } from '@/composables/useFormat';
import {
    apertureLabel,
    cameraLabel,
    coordinates,
    coordinatesLabel,
    dimensionsLabel,
    durationLabel,
    exposureTimeLabel,
    flashFired,
    focalLengthLabel,
    isoLabel,
    lensLabel,
    longDate,
    megapixels,
    openStreetMapUrl,
    photoMeta,
    placeLines,
    shortTime,
} from './meta';

/**
 * The details of the item on screen: when, which file, which camera and
 * settings, and where. A side panel on wide screens, a bottom sheet on
 * phones. Every row disappears when its data is missing, so a screenshot
 * shows its date and size and nothing else.
 */
const props = defineProps<{
    photo: Photo;
    sheet: boolean;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t } = useI18n();

const meta = computed(() => photoMeta(props.photo));

const isVideo = computed(() => props.photo.kind === 'video');

const date = computed(() => longDate(meta.value.taken_at));
const time = computed(() => shortTime(meta.value.taken_at));

const size = computed(() =>
    props.photo.size_raw !== null
        ? formatBytes(props.photo.size_raw)
        : props.photo.size,
);

/** Pixel size of the original, from the metadata. */
const pixels = computed(() => {
    const { width, height } = meta.value;

    return width && height ? { width, height } : null;
});

const fileFacts = computed(() =>
    [
        pixels.value && !isVideo.value
            ? megapixels(pixels.value.width, pixels.value.height)
            : '',
        pixels.value
            ? dimensionsLabel(pixels.value.width, pixels.value.height)
            : '',
        size.value,
    ].filter((part) => part !== ''),
);

const duration = computed(() => durationLabel(meta.value.duration));

/** Kinds worth a word; a plain photo or video needs none. */
const kindLabel = computed(() => {
    switch (meta.value.media_kind) {
        case 'screenshot':
            return t('photoViewer.kind.screenshot');
        case 'selfie':
            return t('photoViewer.kind.selfie');
        case 'panorama':
            return t('photoViewer.kind.panorama');
        case 'raw':
            return t('photoViewer.kind.raw');
        case 'live':
            return t('photoViewer.kind.live');
        case 'animated':
            return t('photoViewer.kind.animated');
        case 'scan':
            return t('photoViewer.kind.scan');
        default:
            return '';
    }
});

const camera = computed(() => cameraLabel(meta.value.camera));
const lens = computed(() => lensLabel(meta.value.camera));

const exposure = computed(() => {
    const value = meta.value.exposure;

    return [
        {
            key: 'aperture',
            label: t('photoViewer.info.aperture'),
            value: apertureLabel(value?.aperture),
        },
        {
            key: 'shutter',
            label: t('photoViewer.info.shutter'),
            value: exposureTimeLabel(value?.exposure_time),
        },
        {
            key: 'focal',
            label: t('photoViewer.info.focalLength'),
            value: focalLengthLabel(value?.focal_length_mm),
        },
        {
            key: 'iso',
            label: t('photoViewer.info.iso'),
            value: isoLabel(value?.iso),
        },
    ].filter((cell) => cell.value !== '');
});

const flash = computed(() => flashFired(meta.value.exposure?.flash));

const place = computed(() => placeLines(meta.value.place));
const point = computed(() => coordinates(meta.value.gps));

const altitude = computed(() => {
    const alt = point.value?.alt;

    return alt === null || alt === undefined
        ? ''
        : t('photoViewer.info.altitude', { m: Math.round(alt) });
});

const mapHref = computed(
    () =>
        `/photos?${new URLSearchParams({ view: 'map', focus: props.photo.id }).toString()}`,
);

const nothingCaptured = computed(
    () =>
        !camera.value &&
        !lens.value &&
        exposure.value.length === 0 &&
        flash.value === null &&
        place.value.length === 0 &&
        !point.value,
);

// ── What was written about it at another service (docs/import.md) ───────────
// Few photos have one, so listings do not carry it: it is asked for here, a
// moment after the photo came up (not for each one that is flicked past).

const description = ref<string | null>(null);
const described = new Map<string, string | null>();
let asking: ReturnType<typeof setTimeout> | undefined;

watch(
    () => props.photo.id,
    (id) => {
        clearTimeout(asking);
        description.value = described.get(id) ?? null;

        if (described.has(id)) {
            return;
        }

        asking = setTimeout(async () => {
            try {
                const { data } = await axios.get<{
                    description: string | null;
                }>(descriptionRoute.url(id));

                described.set(id, data.description);

                if (props.photo.id === id) {
                    description.value = data.description;
                }
            } catch {
                // Left out, like everything that is not known.
            }
        }, 150);
    },
    { immediate: true },
);

onBeforeUnmount(() => clearTimeout(asking));

// ── Bottom sheet: drag the grabber down to close ────────────────────────────

const dragY = ref(0);
let dragStart: number | null = null;

function onGrabStart(event: PointerEvent): void {
    dragStart = event.clientY;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function onGrabMove(event: PointerEvent): void {
    if (dragStart !== null) {
        dragY.value = Math.max(0, event.clientY - dragStart);
    }
}

function onGrabEnd(): void {
    if (dragStart === null) {
        return;
    }

    dragStart = null;

    if (dragY.value > 80) {
        emit('close');
    }

    dragY.value = 0;
}
</script>

<template>
    <aside
        class="flex flex-col bg-surface-container-low text-on-surface"
        :class="
            sheet
                ? 'max-h-[72vh] rounded-t-[28px] shadow-elevation-3'
                : 'rounded-[28px] shadow-elevation-3 ring-1 ring-outline-variant/40'
        "
        :style="
            sheet && dragY > 0
                ? { transform: `translateY(${dragY}px)` }
                : undefined
        "
        role="region"
        :aria-label="t('photoViewer.info.title')"
        data-viewer-info
    >
        <!-- Grabber (sheet) -->
        <div
            v-if="sheet"
            class="flex shrink-0 cursor-grab touch-none justify-center pt-3 pb-1"
            aria-hidden="true"
            @pointerdown="onGrabStart"
            @pointermove="onGrabMove"
            @pointerup="onGrabEnd"
            @pointercancel="onGrabEnd"
        >
            <span class="h-1 w-9 rounded-full bg-outline-variant"></span>
        </div>

        <header
            class="flex shrink-0 items-center gap-2 px-5 pb-2"
            :class="sheet ? 'pt-1' : 'pt-4'"
        >
            <h2 class="flex-1 type-title-large">
                {{ t('photoViewer.info.title') }}
            </h2>
            <button
                type="button"
                class="flex size-10 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :aria-label="t('photoViewer.info.close')"
                :title="t('photoViewer.info.close')"
                data-viewer-info-close
                @click="emit('close')"
            >
                <Icon name="close" :size="20" />
            </button>
        </header>

        <div
            class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-6"
        >
            <dl class="space-y-5 pt-2">
                <!-- Description -->
                <div
                    v-if="description"
                    class="flex gap-4"
                    data-viewer-description
                >
                    <dt class="pt-0.5 text-on-surface-variant">
                        <Icon name="notes" :size="20" />
                        <span class="sr-only">{{
                            t('photoViewer.info.description')
                        }}</span>
                    </dt>
                    <dd
                        class="min-w-0 type-body-large wrap-anywhere whitespace-pre-line"
                    >
                        {{ description }}
                    </dd>
                </div>

                <!-- When -->
                <div v-if="date" class="flex gap-4">
                    <dt class="pt-0.5 text-on-surface-variant">
                        <Icon name="calendar_today" :size="20" />
                        <span class="sr-only">{{
                            t('photoViewer.info.taken')
                        }}</span>
                    </dt>
                    <dd class="min-w-0">
                        <p class="type-body-large">{{ date }}</p>
                        <p
                            class="mt-0.5 type-body-medium text-on-surface-variant tabular-nums"
                        >
                            {{ time }}
                        </p>
                    </dd>
                </div>

                <!-- File -->
                <div class="flex gap-4">
                    <dt class="pt-0.5 text-on-surface-variant">
                        <Icon :name="isVideo ? 'movie' : 'image'" :size="20" />
                        <span class="sr-only">{{
                            t('photoViewer.info.file')
                        }}</span>
                    </dt>
                    <dd class="min-w-0">
                        <p class="type-body-large break-all">
                            {{ photo.name }}
                        </p>
                        <p
                            v-if="kindLabel"
                            class="mt-1.5 inline-flex rounded-full bg-secondary-container px-2.5 py-0.5 type-label-medium text-on-secondary-container"
                        >
                            {{ kindLabel }}
                        </p>
                        <p
                            v-if="fileFacts.length || duration"
                            class="mt-0.5 flex flex-wrap gap-x-3 type-body-medium text-on-surface-variant tabular-nums"
                        >
                            <span v-if="duration">{{ duration }}</span>
                            <span v-for="fact in fileFacts" :key="fact">{{
                                fact
                            }}</span>
                        </p>
                    </dd>
                </div>

                <!-- Camera and exposure -->
                <div
                    v-if="camera || lens || exposure.length || flash !== null"
                    class="flex gap-4"
                >
                    <dt class="pt-0.5 text-on-surface-variant">
                        <Icon name="photo_camera" :size="20" />
                        <span class="sr-only">{{
                            t('photoViewer.info.camera')
                        }}</span>
                    </dt>
                    <dd class="min-w-0 flex-1">
                        <p v-if="camera" class="type-body-large">
                            {{ camera }}
                        </p>
                        <p
                            v-if="lens"
                            class="mt-0.5 type-body-medium text-on-surface-variant"
                        >
                            {{ lens }}
                        </p>

                        <ul
                            v-if="exposure.length"
                            class="mt-3 grid grid-cols-4 gap-1"
                            :aria-label="t('photoViewer.info.exposure')"
                        >
                            <li
                                v-for="cell in exposure"
                                :key="cell.key"
                                class="flex min-w-0 flex-col items-center gap-0.5 rounded-2xl bg-surface-container-high px-1 py-2.5"
                            >
                                <span
                                    class="truncate type-title-small tabular-nums"
                                    >{{ cell.value }}</span
                                >
                                <span
                                    class="truncate type-label-small text-on-surface-variant"
                                    >{{ cell.label }}</span
                                >
                            </li>
                        </ul>

                        <p
                            v-if="flash !== null"
                            class="mt-2.5 flex items-center gap-1.5 type-body-medium text-on-surface-variant"
                        >
                            <Icon
                                :name="flash ? 'flash_on' : 'flash_off'"
                                :size="16"
                            />
                            {{
                                flash
                                    ? t('photoViewer.info.flashFired')
                                    : t('photoViewer.info.flashOff')
                            }}
                        </p>
                    </dd>
                </div>

                <!-- Where -->
                <div v-if="place.length || point" class="flex gap-4">
                    <dt class="pt-0.5 text-on-surface-variant">
                        <Icon name="location_on" :size="20" />
                        <span class="sr-only">{{
                            t('photoViewer.info.place')
                        }}</span>
                    </dt>
                    <dd class="min-w-0 flex-1">
                        <p v-if="place.length" class="type-body-large">
                            {{ place[0] }}
                        </p>
                        <p
                            v-if="place.length > 1"
                            class="mt-0.5 type-body-medium text-on-surface-variant"
                        >
                            {{ place.slice(1).join(', ') }}
                        </p>
                        <p
                            v-if="point"
                            class="mt-0.5 flex flex-wrap gap-x-3 type-body-small text-on-surface-variant tabular-nums"
                        >
                            <span>{{ coordinatesLabel(point) }}</span>
                            <span v-if="altitude">{{ altitude }}</span>
                        </p>

                        <!-- Locator: no map tiles are fetched -->
                        <div
                            v-if="point"
                            class="mt-3 overflow-hidden rounded-2xl bg-surface-container-high"
                        >
                            <div
                                class="viewer-locator relative h-[120px] bg-surface-container-highest"
                                aria-hidden="true"
                            >
                                <span
                                    class="absolute top-1/2 left-1/2 h-16 w-16 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary/12 ring-1 ring-primary/25"
                                ></span>
                                <span
                                    class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-full text-primary drop-shadow-[0_2px_3px_rgb(0_0_0/0.3)]"
                                >
                                    <Icon name="location_on" fill :size="34" />
                                </span>
                            </div>
                            <div
                                class="flex divide-x divide-outline-variant/60"
                            >
                                <Link
                                    :href="mapHref"
                                    class="flex flex-1 items-center justify-center gap-1.5 px-3 py-2.5 type-label-large text-primary transition-colors hover:bg-on-surface/8 focus-visible:bg-on-surface/8 focus-visible:outline-none"
                                    data-viewer-map-link
                                >
                                    <Icon name="map" :size="18" />
                                    {{ t('photoViewer.info.openMap') }}
                                </Link>
                                <a
                                    :href="openStreetMapUrl(point)"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="flex flex-1 items-center justify-center gap-1.5 px-3 py-2.5 type-label-large text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:bg-on-surface/8 focus-visible:outline-none"
                                >
                                    <Icon name="open_in_new" :size="16" />
                                    {{ t('photoViewer.info.openStreetMap') }}
                                </a>
                            </div>
                        </div>
                    </dd>
                </div>
            </dl>

            <p
                v-if="nothingCaptured && !isVideo"
                class="mt-6 rounded-2xl bg-surface-container-high px-4 py-3 type-body-medium text-on-surface-variant"
            >
                {{ t('photoViewer.info.noCaptureData') }}
            </p>
        </div>
    </aside>
</template>
