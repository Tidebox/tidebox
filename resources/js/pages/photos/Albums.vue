<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { index as photosIndex } from '@/actions/App/Http/Controllers/PhotosController';
import Icon from '@/components/Icon.vue';
import AlbumNameDialog from '@/components/photos/AlbumNameDialog.vue';
import {
    albumErrorKey,
    albumHref,
    createAlbum,
} from '@/components/photos/albums';
import type { AlbumSummary } from '@/components/photos/albums';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';

/**
 * The Albums tab of the Photos page: one tile per album, with its cover
 * (the chosen photo or the newest one), name and number of items, most
 * recently changed first.
 */
defineProps<{
    albums: AlbumSummary[];
}>();

const { t } = useI18n();

const creating = ref(false);
const busy = ref(false);

async function create(name: string): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        const result = await createAlbum(name);

        creating.value = false;
        toast.success(t('albums.created', { name: result.album.name }));
        router.visit(albumHref(result.album.id));
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head :title="t('albums.title')" />

    <AlbumNameDialog
        v-if="creating"
        :title="t('albums.newAlbum')"
        :submit-label="t('albums.create')"
        :busy="busy"
        @submit="create"
        @close="creating = false"
    />

    <div class="p-4 sm:p-6 md:p-8">
        <!-- Header -->
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <h1
                    class="truncate text-[28px] font-bold tracking-[-0.01em] text-on-surface"
                >
                    {{ t('photos.title') }}
                </h1>
                <p
                    class="mt-0.5 text-[14px] text-on-surface-variant"
                    data-albums-count
                >
                    {{ t('albums.countAlbums', albums.length) }}
                </p>
            </div>
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-xl bg-primary px-4 py-2 text-[13px] font-medium text-on-primary transition-opacity hover:opacity-90"
                data-album-new
                @click="creating = true"
            >
                <Icon name="add" :size="18" />
                {{ t('albums.newAlbum') }}
            </button>
        </div>

        <PhotosTabs active="albums" />

        <!-- Empty state -->
        <div
            v-if="!albums.length"
            class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-outline-variant p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-surface-container-highest text-secondary"
            >
                <Icon name="photo_album" :size="32" />
            </div>
            <h3 class="mb-2 text-[18px] font-semibold text-on-surface">
                {{ t('albums.emptyTitle') }}
            </h3>
            <p class="max-w-md text-[14px] text-on-surface-variant">
                {{ t('albums.emptyHint') }}
            </p>
            <div class="mt-4 flex flex-wrap justify-center gap-2">
                <Link
                    :href="photosIndex.url()"
                    class="rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container-low"
                >
                    {{ t('albums.goToGallery') }}
                </Link>
                <button
                    type="button"
                    class="rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container-low"
                    @click="creating = true"
                >
                    {{ t('albums.newAlbum') }}
                </button>
            </div>
        </div>

        <!-- Album tiles -->
        <div
            v-else
            class="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-[repeat(auto-fill,minmax(180px,1fr))] sm:gap-x-4"
        >
            <Link
                v-for="album in albums"
                :key="album.id"
                :href="albumHref(album.id)"
                class="group min-w-0 rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :data-album-id="album.id"
            >
                <div
                    class="relative aspect-square overflow-hidden rounded-xl bg-surface-container"
                >
                    <img
                        v-if="album.cover?.thumb_url"
                        :src="album.cover.thumb_url"
                        :alt="album.name"
                        class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                        loading="lazy"
                        decoding="async"
                        draggable="false"
                    />
                    <div
                        v-else
                        class="flex h-full items-center justify-center text-on-surface-variant"
                    >
                        <Icon name="photo_album" :size="40" />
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
                    :title="album.name"
                >
                    {{ album.name }}
                </p>
                <p class="truncate text-[12px] text-on-surface-variant">
                    {{ t('albums.count', album.count) }}
                </p>
            </Link>
        </div>
    </div>
</template>
