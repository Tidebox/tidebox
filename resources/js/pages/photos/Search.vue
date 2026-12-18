<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { items as itemsAction } from '@/actions/App/Http/Controllers/Photos/PhotoMapController';
import { index as photosIndex } from '@/actions/App/Http/Controllers/PhotosController';
import { index as intelligence } from '@/actions/App/Http/Controllers/Settings/IntelligenceController';
import Icon from '@/components/Icon.vue';
import Lightbox from '@/components/photos/Lightbox.vue';
import PhotoSearchField from '@/components/photos/PhotoSearchField.vue';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type { Photo } from '@/components/photos/types';
import { useLightboxHistory } from '@/components/photos/useLightboxHistory';
import { locationHref } from '@/files/actions/location';

/**
 * Photos found by what they show (ML task "clip"), best match first. The
 * server sends every match id and the first page of photos; the rest are
 * loaded while scrolling (in the order of the ids). No month headers: the
 * order is by relevance, not by date.
 */
const props = defineProps<{
    q: string;
    /** ok, off (no service, task off or nothing analysed), unavailable. */
    state: 'ok' | 'off' | 'unavailable';
    ids: string[];
    items: Photo[];
}>();

const PAGE = 60;

const { t } = useI18n();

const items = ref<Photo[]>([...props.items]);
const remaining = ref<string[]>(props.ids.slice(props.items.length));
const loadingMore = ref(false);
const total = ref(props.ids.length);

watch(
    () => [props.q, props.ids, props.items] as const,
    () => {
        items.value = [...props.items];
        remaining.value = props.ids.slice(props.items.length);
        total.value = props.ids.length;
    },
);

const hasMore = computed(() => remaining.value.length > 0);

async function loadMore(): Promise<void> {
    if (loadingMore.value || !hasMore.value) {
        return;
    }

    loadingMore.value = true;
    const next = remaining.value.slice(0, PAGE);

    try {
        const response = await axios.post<{ items: Photo[] }>(
            itemsAction.url(),
            { ids: next },
        );
        const byId = new Map(response.data.items.map((p) => [p.id, p]));

        items.value = [
            ...items.value,
            ...next.flatMap((id) => byId.get(id) ?? []),
        ];
        remaining.value = remaining.value.slice(next.length);
    } catch {
        toast.error(t('gallery.search.loadFailed'));
    } finally {
        loadingMore.value = false;
    }
}

// Load the next page when the end of the grid comes into view.
const sentinel = ref<HTMLElement | null>(null);
let observer: IntersectionObserver | null = null;

onMounted(() => {
    observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                void loadMore();
            }
        },
        { rootMargin: '800px 0px' },
    );

    watch(
        sentinel,
        (el, old) => {
            if (old) {
                observer?.unobserve(old);
            }

            if (el) {
                observer?.observe(el);
            }
        },
        { immediate: true },
    );
});

onBeforeUnmount(() => observer?.disconnect());

// ── Lightbox ────────────────────────────────────────────────────────────

const lightboxId = ref<string | null>(null);
const indexById = computed(() => new Map(items.value.map((p, i) => [p.id, i])));

const lightboxIndex = computed({
    get: () =>
        lightboxId.value === null
            ? -1
            : (indexById.value.get(lightboxId.value) ?? -1),
    set: (index: number) => {
        const photo = items.value[index];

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
    const neighbour = items.value[at + 1] ?? items.value[at - 1] ?? null;
    const before = items.value;
    let succeeded = false;

    if (neighbour) {
        lightboxId.value = neighbour.id;
        lightboxHistory.moved(neighbour.id);
    } else {
        lightboxHistory.close();
    }

    items.value = items.value.filter((p) => p.id !== photo.id);
    total.value = Math.max(0, total.value - 1);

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
                    items.value = before;
                    total.value += 1;
                    toast.error(t('photos.trashFailed'));
                }
            },
        },
    );
}

function toggleStar(photo: Photo): void {
    const starred = !photo.is_starred;
    const set = (value: boolean) => {
        items.value = items.value.map((p) =>
            p.id === photo.id ? { ...p, is_starred: value } : p,
        );
    };

    set(starred);

    router.patch(
        `/files/${photo.id}`,
        { is_starred: starred },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['flash'],
            onError: () => {
                set(!starred);
                toast.error(t('photos.starFailed'));
            },
        },
    );
}

const title = computed(() =>
    props.q !== ''
        ? t('gallery.search.titleFor', { q: props.q })
        : t('gallery.search.title'),
);
</script>

<template>
    <Head :title="title" />

    <Teleport to="body">
        <Lightbox
            v-if="lightboxIndex >= 0"
            v-model:index="lightboxIndex"
            :items="items"
            :has-more="hasMore"
            :loading-more="loadingMore"
            :total="total"
            @close="lightboxHistory.close()"
            @need-more="loadMore"
            @trash="trash"
            @star="toggleStar"
            @show-in-folder="showInFolder"
        />
    </Teleport>

    <div class="p-4 sm:p-6 md:p-8" data-photo-search-page>
        <div class="mb-4 flex items-center gap-2">
            <Link
                :href="photosIndex.url()"
                class="-ms-2 flex size-10 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface"
                :aria-label="t('gallery.search.back')"
            >
                <Icon name="arrow_back" :size="22" />
            </Link>
            <h1 class="truncate type-headline-medium text-on-surface">
                {{ t('gallery.search.title') }}
            </h1>
        </div>

        <PhotosTabs active="photos" />

        <PhotoSearchField
            :key="q"
            :initial="q"
            :autofocus="q === ''"
            class="mb-4 max-w-xl"
        />

        <!-- Not available -->
        <div
            v-if="state === 'off'"
            class="flex flex-wrap items-center gap-3 rounded-3xl bg-surface-container-low py-3 ps-4 pe-3"
            data-search-state="off"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="psychology" :size="20" />
            </span>
            <p class="min-w-[14rem] flex-1 type-body-medium text-on-surface">
                {{ t('gallery.search.off') }}
            </p>
            <Link
                :href="intelligence.url()"
                class="flex h-10 items-center rounded-full px-4 type-label-large text-primary transition-colors hover:bg-primary/8"
            >
                {{ t('gallery.search.offAction') }}
            </Link>
        </div>

        <div
            v-else-if="state === 'unavailable'"
            class="flex items-center gap-3 rounded-3xl bg-error-container py-3 ps-4 pe-3 text-on-error-container"
            role="status"
            data-search-state="unavailable"
        >
            <Icon name="cloud_off" :size="20" class="shrink-0" />
            <p class="type-body-medium">
                {{ t('gallery.search.unavailable') }}
            </p>
        </div>

        <template v-else-if="q !== ''">
            <p
                v-if="total > 0"
                class="mb-3 type-body-medium text-on-surface-variant"
                data-search-count
            >
                {{ t('gallery.search.count', { n: total }, total) }}
            </p>

            <div
                v-else
                class="flex flex-col items-center gap-3 py-16 text-center"
                data-search-state="none"
            >
                <span
                    class="flex size-16 items-center justify-center rounded-full bg-surface-container-high text-on-surface-variant"
                >
                    <Icon name="image_search" :size="32" />
                </span>
                <p class="type-title-medium text-on-surface">
                    {{ t('gallery.search.none', { q }) }}
                </p>
                <p class="max-w-md type-body-medium text-on-surface-variant">
                    {{ t('gallery.search.noneHint') }}
                </p>
            </div>

            <div
                v-if="items.length > 0"
                class="grid grid-cols-3 gap-1 sm:grid-cols-4 md:grid-cols-5 lg:grid-cols-6 xl:grid-cols-8"
                data-search-results
            >
                <button
                    v-for="photo in items"
                    :key="photo.id"
                    type="button"
                    class="group relative aspect-square overflow-hidden rounded-xl bg-surface-container-high focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :aria-label="photo.name"
                    :data-photo="photo.id"
                    @click="lightboxHistory.open(photo.id)"
                >
                    <img
                        v-if="photo.thumb_url"
                        :src="photo.thumb_url"
                        alt=""
                        loading="lazy"
                        decoding="async"
                        class="size-full object-cover transition-transform duration-300 group-hover:scale-105"
                    />
                    <Icon
                        v-else
                        name="image"
                        :size="28"
                        class="absolute inset-0 m-auto text-on-surface-variant"
                    />
                    <Icon
                        v-if="photo.is_starred"
                        name="star"
                        fill
                        :size="16"
                        class="absolute end-1.5 top-1.5 text-on-media drop-shadow"
                    />
                </button>
            </div>

            <div ref="sentinel" class="h-px" aria-hidden="true" />
            <div v-if="loadingMore" class="flex justify-center py-6">
                <Icon
                    name="progress_activity"
                    :size="24"
                    class="animate-spin text-on-surface-variant"
                />
            </div>
        </template>
    </div>
</template>
