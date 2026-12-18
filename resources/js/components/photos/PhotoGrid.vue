<script setup lang="ts">
import { useWindowSize } from '@vueuse/core';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import StarBadge from '@/components/files/StarBadge.vue';
import Icon from '@/components/Icon.vue';
import type { Photo } from '@/components/photos/types';
import { formatDate } from '@/composables/useFormat';
import { formatDuration } from '@/lib/files';

/**
 * The tiles of the gallery, grouped by month: used by the Photos page and
 * by an album. It renders one <section> per month and no wrapper, so the
 * sections stay direct children of the page's <InfiniteScroll>. A month's
 * header sticks to the top while its tiles scroll by and names the places
 * of the month; tiles are rounded squares, a selected one shrinks inside
 * a primary frame.
 *
 * The page owns the selection and the lightbox: the grid only reports
 * clicks (tile-click, with the mouse event for shift and ctrl), Enter
 * (tile-open), the checkbox and Space (tile-toggle) and the month toggle.
 */
defineOptions({ inheritAttrs: false });

interface MonthGroup {
    key: string;
    /** "2026-12", or "unknown" (the date rail finds a month by it). */
    month: string;
    label: string;
    photos: Photo[];
}

const props = defineProps<{
    /** Newest first, as the server sends them. */
    items: Photo[];
    selected: Set<string>;
    /** The album cover, marked with a badge. */
    coverId?: string | null;
}>();

const emit = defineEmits<{
    'tile-click': [photo: Photo, event: MouseEvent];
    'tile-open': [photo: Photo];
    'tile-toggle': [photo: Photo, event: { shiftKey: boolean }];
    /** Select (true) or deselect (false) every photo of a month. */
    'toggle-month': [photos: Photo[], select: boolean];
}>();

const { t, locale } = useI18n();

// ── Month groups ────────────────────────────────────────────────────────
// Consecutive photos of the same calendar month (in the viewer's time
// zone) share a header such as "July 2019" / "Luglio 2019".

function capitalise(text: string): string {
    return text.charAt(0).toLocaleUpperCase(locale.value) + text.slice(1);
}

function monthKey(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

const grouped = computed<MonthGroup[]>(() => {
    // formatDate and capitalise read the active locale, so the headers
    // follow a language switch.
    const groups: MonthGroup[] = [];
    let current: MonthGroup | null = null;
    const used = new Map<string, number>();

    for (const photo of props.items) {
        const date = photo.taken_at ? new Date(photo.taken_at) : null;
        const valid = date !== null && !Number.isNaN(date.getTime());
        const month = valid ? monthKey(date) : 'unknown';

        if (!current || current.key.split('#')[0] !== month) {
            // A month that comes back later (an odd order) keeps a key of
            // its own, so Vue never sees two sections with the same key.
            const seen: number = used.get(month) ?? 0;

            used.set(month, seen + 1);
            current = {
                key: seen === 0 ? month : `${month}#${seen}`,
                month,
                label: valid
                    ? capitalise(
                          formatDate(date, { year: 'numeric', month: 'long' }),
                      )
                    : t('photos.unknownMonth'),
                photos: [],
            };
            groups.push(current);
        }

        current.photos.push(photo);
    }

    return groups;
});

/** Up to three places of the month, most photos first: "Roma · Firenze +2". */
function monthPlaces(group: MonthGroup): string {
    const counts = new Map<string, number>();

    for (const photo of group.photos) {
        const name = photo.place?.city ?? photo.place?.region;

        if (name) {
            counts.set(name, (counts.get(name) ?? 0) + 1);
        }
    }

    const names = [...counts.entries()]
        .sort((a, b) => b[1] - a[1])
        .map(([name]) => name);
    const shown = names.slice(0, 3).join(' · ');

    return names.length > 3 ? `${shown} +${names.length - 3}` : shown;
}

function monthSelected(group: MonthGroup): boolean {
    return group.photos.every((photo) => props.selected.has(photo.id));
}

// Off-screen months are not laid out (content-visibility: auto); the
// estimate below keeps the scrollbar and the load trigger roughly right
// until a month has been drawn once (`auto` then remembers its size).
const { width: viewportWidth } = useWindowSize();

const tileEstimate = computed(() => {
    const width = viewportWidth.value;

    if (width < 640) {
        return { columns: 3, size: Math.max(80, (width - 32) / 3) };
    }

    // The sidebar takes 256 px from lg up; the page has 32-64 px padding.
    const content = Math.max(320, width - (width >= 1024 ? 256 : 0) - 64);
    const columns = Math.max(1, Math.floor(content / 160));

    return { columns, size: content / columns };
});

function monthStyle(group: MonthGroup): Record<string, string> {
    const { columns, size } = tileEstimate.value;
    const rows = Math.ceil(group.photos.length / columns);
    const height = Math.round(rows * (size + 4) + 72);

    return {
        contentVisibility: 'auto',
        containIntrinsicSize: `auto ${height}px`,
    };
}

const isVideo = (photo: Photo) => photo.kind === 'video';

/** Marks a thumbnail as ready (set on the element, so a re-render keeps it). */
function showThumb(event: Event): void {
    (event.target as HTMLElement).dataset.shown = '';
}

/** Kinds worth a small label on the tile (docs/photo-metadata.md). */
const BADGED_KINDS = ['raw', 'live', 'panorama', 'animated'] as const;

function kindBadge(photo: Photo): string | null {
    const kind = photo.media_kind;

    return kind && (BADGED_KINDS as readonly string[]).includes(kind)
        ? t(`gallery.kinds.${kind}`)
        : null;
}
</script>

<template>
    <section
        v-for="group in grouped"
        :key="group.key"
        :style="monthStyle(group)"
        data-photos-month
        :data-month="group.month"
    >
        <!-- Month header, stuck to the top while its tiles scroll by -->
        <div
            class="group/month sticky top-0 z-10 -mx-1 mb-2 flex items-center gap-3 bg-surface-container-lowest/95 px-1 py-2 backdrop-blur-sm"
        >
            <div class="min-w-0 flex-1">
                <h2 class="type-title-large text-on-surface">
                    {{ group.label }}
                </h2>
                <p
                    v-if="monthPlaces(group)"
                    class="flex items-center gap-1 truncate type-body-medium text-on-surface-variant"
                    data-month-places
                >
                    <Icon name="location_on" :size="16" class="shrink-0" />
                    <span class="truncate">{{ monthPlaces(group) }}</span>
                </p>
            </div>
            <button
                type="button"
                class="flex size-10 shrink-0 items-center justify-center rounded-full transition-[opacity,background-color] hover:bg-on-surface/8 focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="[
                    selected.size > 0
                        ? 'opacity-100'
                        : 'opacity-0 group-hover/month:opacity-100',
                    monthSelected(group)
                        ? 'text-primary'
                        : 'text-on-surface-variant',
                ]"
                :title="
                    monthSelected(group)
                        ? t('photos.deselectMonth')
                        : t('photos.selectMonth')
                "
                :aria-label="
                    monthSelected(group)
                        ? t('photos.deselectMonth')
                        : t('photos.selectMonth')
                "
                @click="
                    emit('toggle-month', group.photos, !monthSelected(group))
                "
            >
                <Icon
                    :name="
                        monthSelected(group)
                            ? 'check_circle'
                            : 'radio_button_unchecked'
                    "
                    :fill="monthSelected(group)"
                    :size="22"
                />
            </button>
        </div>
        <div
            class="grid grid-cols-3 gap-1 sm:grid-cols-[repeat(auto-fill,minmax(150px,1fr))]"
        >
            <div
                v-for="photo in group.photos"
                :key="photo.id"
                class="group relative aspect-square cursor-pointer rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-container-lowest"
                :class="selected.has(photo.id) ? 'bg-primary-container' : ''"
                role="button"
                tabindex="0"
                :aria-label="
                    isVideo(photo)
                        ? t('photos.videoNamed', { name: photo.name })
                        : photo.name
                "
                :aria-pressed="
                    selected.size > 0 ? selected.has(photo.id) : undefined
                "
                :data-photo-id="photo.id"
                :data-kind="photo.kind"
                @click="emit('tile-click', photo, $event)"
                @keydown.enter.prevent="emit('tile-open', photo)"
                @keydown.space.prevent="emit('tile-toggle', photo, $event)"
            >
                <!-- The picture: shrinks inside the frame when selected -->
                <div
                    class="absolute inset-0 overflow-hidden bg-surface-container-high transition-[inset,border-radius] duration-200 ease-out motion-reduce:transition-none"
                    :class="
                        selected.has(photo.id)
                            ? 'inset-2.5! rounded-lg'
                            : 'rounded-xl'
                    "
                >
                    <!-- Fades in over its placeholder once decoded -->
                    <img
                        v-if="photo.thumb_url"
                        :src="photo.thumb_url"
                        :alt="photo.name"
                        class="size-full object-cover opacity-0 transition-opacity duration-300 ease-out data-shown:opacity-100 motion-reduce:transition-none"
                        loading="lazy"
                        decoding="async"
                        draggable="false"
                        @load="showThumb"
                        @error="showThumb"
                    />
                    <div
                        v-else
                        class="flex size-full flex-col items-center justify-center gap-1.5 px-2 text-on-surface-variant"
                    >
                        <Icon
                            :name="isVideo(photo) ? 'videocam' : 'image'"
                            :size="28"
                        />
                        <span
                            class="w-full truncate text-center type-label-small"
                            >{{ photo.name }}</span
                        >
                    </div>

                    <!-- State layer and the shade under the checkbox -->
                    <span
                        class="pointer-events-none absolute inset-0 bg-on-surface/0 transition-colors group-hover:bg-on-surface/8"
                    />
                    <span
                        v-if="photo.thumb_url"
                        class="media-shade absolute inset-x-0 top-0 h-14 opacity-0 transition-opacity group-hover:opacity-100"
                        :class="{ 'opacity-100': selected.size > 0 }"
                    />

                    <!-- Kind of a raw, live, panorama or animated picture -->
                    <span
                        v-if="kindBadge(photo) && coverId !== photo.id"
                        class="media-chip absolute bottom-2 left-2 px-2 uppercase"
                        data-kind-badge
                        >{{ kindBadge(photo) }}</span
                    >

                    <!-- Video: its length in the corner -->
                    <span
                        v-if="isVideo(photo)"
                        class="media-chip absolute right-2 bottom-2"
                        :class="photo.duration ? 'pr-2 pl-1' : 'px-1'"
                        data-play-badge
                    >
                        <Icon name="play_arrow" fill :size="14" />
                        <span v-if="photo.duration">{{
                            formatDuration(photo.duration)
                        }}</span>
                    </span>

                    <!-- Album cover -->
                    <div
                        v-if="coverId && coverId === photo.id"
                        class="media-chip absolute bottom-2 left-2 z-10 gap-1 px-2"
                        data-album-cover
                    >
                        <Icon name="photo_album" fill :size="14" />
                        {{ t('albums.coverBadge') }}
                    </div>
                </div>

                <!-- Star -->
                <StarBadge
                    v-if="photo.is_starred"
                    class="end-2! top-2! bottom-auto! size-5!"
                />

                <!-- Selection checkbox -->
                <button
                    type="button"
                    class="absolute top-2 left-2 z-10 size-6 items-center justify-center rounded-full border-2 transition-all"
                    :class="
                        selected.has(photo.id)
                            ? 'flex border-primary bg-primary text-on-primary'
                            : selected.size > 0
                              ? 'flex border-on-media/90 bg-media/20'
                              : 'hidden border-on-media/90 bg-media/20 group-hover:flex'
                    "
                    :title="
                        selected.has(photo.id)
                            ? t('photos.deselect')
                            : t('photos.select')
                    "
                    :aria-label="
                        selected.has(photo.id)
                            ? t('photos.deselect')
                            : t('photos.select')
                    "
                    tabindex="-1"
                    @click.stop="emit('tile-toggle', photo, $event)"
                >
                    <Icon
                        v-if="selected.has(photo.id)"
                        name="check"
                        :size="16"
                    />
                </button>
            </div>
        </div>
    </section>
</template>
