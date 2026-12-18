<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import { autoAlbumHref, setHomePlace } from '@/components/photos/autoAlbums';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type { AutoAlbum, HomePlace } from '@/components/photos/types';
import { formatDate } from '@/composables/useFormat';

/**
 * The automatic albums tab: memories, trips, events, places, years, kinds
 * and cameras the gallery puts together by itself. Each tile opens in the
 * album page (read-only, with "Save as album"). The home place, which
 * trips are measured from, can be chosen here.
 */
interface HomeOption {
    place_id: number;
    name: string;
    country: string;
    count: number;
}

const props = defineProps<{
    albums: AutoAlbum[];
    home: HomePlace | null;
    homeOptions?: HomeOption[];
}>();

const { t } = useI18n();

const SECTIONS: AutoAlbum['section'][] = [
    'memories',
    'trips',
    'events',
    'places',
    'years',
    'kinds',
    'cameras',
];

const SECTION_ICONS: Record<AutoAlbum['section'], string> = {
    memories: 'history',
    trips: 'flight_takeoff',
    events: 'celebration',
    places: 'location_on',
    years: 'calendar_month',
    kinds: 'category',
    cameras: 'photo_camera',
};

const sections = computed(() =>
    SECTIONS.map((key) => ({
        key,
        icon: SECTION_ICONS[key],
        albums: props.albums.filter((album) => album.section === key),
    })).filter((section) => section.albums.length > 0),
);

function subtitle(album: AutoAlbum): string {
    const count = t('albums.count', album.count);

    if ((album.type === 'trip' || album.type === 'event') && album.from) {
        const from = new Date(album.from);
        const to = album.to ? new Date(album.to) : from;
        const options: Intl.DateTimeFormatOptions = {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        };

        if (
            album.type === 'event' ||
            from.toDateString() === to.toDateString()
        ) {
            return `${formatDate(from, options)} · ${count}`;
        }

        return `${t('gallery.auto.range', {
            from: formatDate(from, { day: 'numeric', month: 'short' }),
            to: formatDate(to, options),
        })} · ${count}`;
    }

    return count;
}

// ── Home ────────────────────────────────────────────────────────────────

const homeState = ref<HomePlace | null>(props.home);

watch(
    () => props.home,
    (home) => (homeState.value = home),
);

const homeLabel = computed(() => {
    const home = homeState.value;

    if (!home || !home.city) {
        return t('gallery.auto.homeUnknown');
    }

    return home.automatic
        ? t('gallery.auto.homeAutomatic', { place: home.city })
        : t('gallery.auto.home', { place: home.city });
});

const picking = ref(false);
const savingHome = ref(false);
const loadingOptions = ref(false);
const pickerClose = useTemplateRef<HTMLButtonElement>('pickerClose');

function openPicker(): void {
    picking.value = true;
    void nextTick(() => pickerClose.value?.focus());

    if (props.homeOptions === undefined) {
        loadingOptions.value = true;
        router.reload({
            only: ['homeOptions'],
            onFinish: () => (loadingOptions.value = false),
        });
    }
}

async function chooseHome(placeId: number | null): Promise<void> {
    if (savingHome.value) {
        return;
    }

    savingHome.value = true;

    try {
        homeState.value = await setHomePlace(placeId);
        picking.value = false;
        toast.success(t('gallery.auto.homeSaved'));
        router.reload({ only: ['albums', 'home'] });
    } catch {
        toast.error(t('gallery.auto.homeFailed'));
    } finally {
        savingHome.value = false;
    }
}

function onPickerKeydown(event: KeyboardEvent): void {
    event.stopPropagation();

    if (event.key === 'Escape' && !savingHome.value) {
        event.preventDefault();
        picking.value = false;
    }
}
</script>

<template>
    <Head :title="t('gallery.auto.title')" />

    <Teleport to="body">
        <div
            v-if="picking"
            class="fixed inset-0 z-210 flex items-center justify-center bg-scrim-modal p-4 backdrop-blur-sm"
            @click.self="!savingHome && (picking = false)"
        >
            <div
                class="flex max-h-[80vh] w-full max-w-md flex-col rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl"
                role="dialog"
                aria-modal="true"
                :aria-label="t('gallery.auto.homeTitle')"
                @keydown="onPickerKeydown"
            >
                <div
                    class="flex items-center gap-3 border-b border-outline-variant px-5 py-4"
                >
                    <Icon name="home" :size="22" class="text-primary" />
                    <h2
                        class="min-w-0 flex-1 text-[16px] font-semibold text-on-surface"
                    >
                        {{ t('gallery.auto.homeTitle') }}
                    </h2>
                    <button
                        ref="pickerClose"
                        type="button"
                        class="rounded-lg p-1.5 text-on-surface-variant hover:bg-surface-container-low"
                        :aria-label="t('gallery.map.panelClose')"
                        :disabled="savingHome"
                        @click="picking = false"
                    >
                        <Icon name="close" :size="18" />
                    </button>
                </div>
                <p class="px-5 pt-3 text-[13px] text-on-surface-variant">
                    {{ t('gallery.auto.homeHint') }}
                </p>
                <ul class="min-h-0 flex-1 overflow-y-auto p-2" role="listbox">
                    <li>
                        <button
                            type="button"
                            class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-[14px] text-on-surface hover:bg-surface-container-low disabled:opacity-50"
                            role="option"
                            :aria-selected="!!homeState?.automatic"
                            :disabled="savingHome"
                            @click="chooseHome(null)"
                        >
                            <Icon
                                :name="
                                    homeState?.automatic
                                        ? 'radio_button_checked'
                                        : 'radio_button_unchecked'
                                "
                                :size="18"
                                class="text-primary"
                            />
                            {{ t('gallery.auto.homeAuto') }}
                        </button>
                    </li>
                    <li
                        v-if="loadingOptions"
                        class="px-3 py-3 text-[13px] text-on-surface-variant"
                        role="status"
                    >
                        {{ t('albums.loading') }}
                    </li>
                    <li
                        v-for="option in homeOptions ?? []"
                        :key="option.place_id"
                    >
                        <button
                            type="button"
                            class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-[14px] text-on-surface hover:bg-surface-container-low disabled:opacity-50"
                            role="option"
                            :aria-selected="
                                !homeState?.automatic &&
                                homeState?.place_id === option.place_id
                            "
                            :disabled="savingHome"
                            @click="chooseHome(option.place_id)"
                        >
                            <Icon
                                :name="
                                    !homeState?.automatic &&
                                    homeState?.place_id === option.place_id
                                        ? 'radio_button_checked'
                                        : 'radio_button_unchecked'
                                "
                                :size="18"
                                class="text-primary"
                            />
                            <span class="min-w-0 flex-1 truncate">
                                {{ option.name }}
                                <span class="text-on-surface-variant"
                                    >· {{ option.country }}</span
                                >
                            </span>
                            <span
                                class="shrink-0 text-[12px] text-on-surface-variant tabular-nums"
                                >{{ option.count }}</span
                            >
                        </button>
                    </li>
                </ul>
            </div>
        </div>
    </Teleport>

    <div class="p-4 sm:p-6 md:p-8">
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <h1
                    class="truncate text-[28px] font-bold tracking-[-0.01em] text-on-surface"
                >
                    {{ t('photos.title') }}
                </h1>
                <p
                    class="mt-0.5 text-[14px] text-on-surface-variant"
                    data-auto-count
                >
                    {{ t('gallery.auto.count', albums.length) }}
                </p>
            </div>
            <button
                type="button"
                class="flex max-w-full items-center gap-1.5 rounded-xl border border-outline-variant px-3 py-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-on-surface"
                :title="t('gallery.auto.homeHint')"
                data-auto-home
                @click="openPicker"
            >
                <Icon name="home" :size="18" />
                <span class="truncate">{{ homeLabel }}</span>
                <span class="text-primary">{{
                    t('gallery.auto.homeChange')
                }}</span>
            </button>
        </div>

        <PhotosTabs active="auto" />

        <div
            v-if="!sections.length"
            class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-outline-variant p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-surface-container-highest text-secondary"
            >
                <Icon name="auto_awesome" :size="32" />
            </div>
            <h3 class="mb-2 text-[18px] font-semibold text-on-surface">
                {{ t('gallery.auto.emptyTitle') }}
            </h3>
            <p class="max-w-md text-[14px] text-on-surface-variant">
                {{ t('gallery.auto.emptyHint') }}
            </p>
        </div>

        <div v-else class="space-y-10">
            <section
                v-for="section in sections"
                :key="section.key"
                :data-auto-section="section.key"
            >
                <h2
                    class="mb-3 flex items-center gap-2 text-[18px] font-semibold text-on-surface"
                >
                    <Icon
                        :name="section.icon"
                        :size="20"
                        class="text-on-surface-variant"
                    />
                    {{ t(`gallery.auto.sections.${section.key}`) }}
                </h2>

                <div
                    class="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-[repeat(auto-fill,minmax(180px,1fr))] sm:gap-x-4"
                >
                    <Link
                        v-for="album in section.albums"
                        :key="album.key"
                        :href="autoAlbumHref(album.key)"
                        class="group min-w-0 rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :data-auto-key="album.key"
                    >
                        <div
                            class="relative aspect-square overflow-hidden rounded-xl bg-surface-container"
                        >
                            <img
                                v-if="album.cover?.thumb_url"
                                :src="album.cover.thumb_url"
                                :alt="album.title"
                                class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                                loading="lazy"
                                decoding="async"
                                draggable="false"
                            />
                            <div
                                v-else
                                class="flex h-full items-center justify-center text-on-surface-variant"
                            >
                                <Icon :name="section.icon" :size="40" />
                            </div>
                            <span
                                v-if="album.cover?.kind === 'video'"
                                class="pointer-events-none absolute right-2 bottom-2 flex h-7 w-7 items-center justify-center rounded-full bg-media/60 text-on-media backdrop-blur-sm"
                            >
                                <Icon name="play_arrow" fill :size="18" />
                            </span>
                        </div>
                        <p
                            class="mt-2 truncate text-[14px] font-medium text-on-surface"
                            :title="album.title"
                        >
                            {{ album.title }}
                        </p>
                        <p class="truncate text-[12px] text-on-surface-variant">
                            {{ subtitle(album) }}
                        </p>
                    </Link>
                </div>
            </section>
        </div>
    </div>
</template>
