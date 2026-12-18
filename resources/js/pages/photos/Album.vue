<script setup lang="ts">
import type { InfiniteScrollRef } from '@inertiajs/core';
import { Head, InfiniteScroll, Link, router, usePage } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { index as albumsIndex } from '@/actions/App/Http/Controllers/AlbumsController';
import { index as autoIndex } from '@/actions/App/Http/Controllers/Photos/AutoAlbumsController';
import { index as photosIndex } from '@/actions/App/Http/Controllers/PhotosController';
import Icon from '@/components/Icon.vue';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';
import AlbumNameDialog from '@/components/photos/AlbumNameDialog.vue';
import {
    addToAlbum,
    albumErrorKey,
    deleteAlbum,
    removeFromAlbum,
    renameAlbum,
    setAlbumCover,
} from '@/components/photos/albums';
import type { AlbumSummary } from '@/components/photos/albums';
import { saveAutoAlbum } from '@/components/photos/autoAlbums';
import Lightbox from '@/components/photos/Lightbox.vue';
import PhotoGrid from '@/components/photos/PhotoGrid.vue';
import PhotoGridSkeleton from '@/components/photos/PhotoGridSkeleton.vue';
import type {
    AutoAlbumInfo,
    Photo,
    PhotoPage,
} from '@/components/photos/types';
import { useLightboxHistory } from '@/components/photos/useLightboxHistory';
import type { ViewerAction } from '@/components/photos/viewer/types';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { formatDate } from '@/composables/useFormat';
import { useSelection } from '@/composables/useSelection';
import { locationHref } from '@/files/actions/location';
import { downloadAsZip } from '@/lib/zipDownload';

/**
 * One album: its photos and videos newest first, in the grid and the
 * lightbox of the gallery, a page at a time. The owner can rename or
 * delete the album, choose its cover, and take items out of it. None of
 * that touches the files themselves; only "Move to trash" in the
 * lightbox does, as in the gallery (and the item comes back on restore).
 *
 * An automatic album (`auto`, App\Services\AutoAlbums) opens here too:
 * read-only, with "Save as album" to turn it into one the owner can change.
 */
const props = defineProps<{
    album: AlbumSummary;
    photos: PhotoPage;
    auto?: AutoAlbumInfo | null;
}>();

const { t } = useI18n();
const page = usePage();

/** The album as last reported by the server (count, cover, name). */
const albumState = ref<AlbumSummary>(props.album);

watch(
    () => props.album,
    (album) => {
        if (album) {
            albumState.value = album;
        }
    },
);

const isAuto = computed(() => !!props.auto);

const coverId = computed(() =>
    isAuto.value
        ? null
        : (albumState.value.cover_file_id ??
          albumState.value.cover?.id ??
          null),
);

/** The days of a trip or an event, under the title. */
const dateRange = computed<string | null>(() => {
    const auto = props.auto;

    if (!auto?.from || (auto.type !== 'trip' && auto.type !== 'event')) {
        return null;
    }

    const from = new Date(auto.from);
    const to = auto.to ? new Date(auto.to) : from;
    const long: Intl.DateTimeFormatOptions = {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    };

    if (from.toDateString() === to.toDateString()) {
        return formatDate(from, long);
    }

    return t('gallery.auto.range', {
        from: formatDate(from, { day: 'numeric', month: 'long' }),
        to: formatDate(to, long),
    });
});

const backHref = computed(() =>
    isAuto.value ? autoIndex.url() : albumsIndex.url(),
);

// ── Automatic albums: save as album, add to album ───────────────────────

const savingAuto = ref(false);
const naming = ref(false);

async function saveAsAlbum(name: string): Promise<void> {
    if (!props.auto || savingAuto.value) {
        return;
    }

    savingAuto.value = true;

    try {
        const result = await saveAutoAlbum(props.auto.key, name);

        naming.value = false;
        toast.success(
            t(
                'gallery.auto.saved',
                {
                    name: result.album.name,
                    n: result.added,
                },
                result.added,
            ),
        );
        router.visit(result.url);
    } catch (error) {
        toast.error(t(albumErrorKey(error)) || t('gallery.auto.saveFailed'));
    } finally {
        savingAuto.value = false;
    }
}

/** Ids the "Add to album" dialog is open for; null while it is closed. */
const albumIds = ref<string[] | null>(null);
let albumFromSelection = false;

function openAddToAlbum(ids: string[], fromSelection: boolean): void {
    if (ids.length > 0) {
        albumFromSelection = fromSelection;
        albumIds.value = ids;
    }
}

function albumAdded(): void {
    if (albumFromSelection) {
        selection.clear();
    }
}

// ── Loaded items ────────────────────────────────────────────────────────
// The pages merged by <InfiniteScroll>, minus what was removed or trashed
// here (kept locally so the grid and the scroll position stay as they
// are), with the stars changed here applied.

const removed = ref<Set<string>>(new Set());
const starOverrides = ref<Map<string, boolean>>(new Map());

const items = computed<Photo[]>(() => {
    const seen = new Set<string>();
    const list: Photo[] = [];

    for (const photo of props.photos?.data ?? []) {
        if (seen.has(photo.id) || removed.value.has(photo.id)) {
            continue;
        }

        seen.add(photo.id);

        const starred = starOverrides.value.get(photo.id);

        list.push(
            starred === undefined || starred === photo.is_starred
                ? photo
                : { ...photo, is_starred: starred },
        );
    }

    return list;
});

const indexById = computed(
    () => new Map(items.value.map((photo, i) => [photo.id, i])),
);

const hasMore = computed(() => !!page.scrollProps?.photos?.nextPage);

/** True while a page of photos is being fetched. */
const loadingMore = ref(false);

const scroller = useTemplateRef<InfiniteScrollRef>('scroller');

function loadMore(): void {
    if (hasMore.value) {
        scroller.value?.fetchNext();
    }
}

let stopListening: Array<() => void> = [];

onMounted(() => {
    const isPhotosVisit = (only: string[]) => only.includes('photos');

    stopListening = [
        router.on('start', (event) => {
            if (isPhotosVisit(event.detail.visit.only)) {
                loadingMore.value = true;
            }
        }),
        router.on('finish', (event) => {
            if (isPhotosVisit(event.detail.visit.only)) {
                loadingMore.value = false;
            }
        }),
    ];
});

onBeforeUnmount(() => {
    stopListening.forEach((stop) => stop());
    stopListening = [];
});

function setRemoved(ids: string[], gone: boolean): void {
    const next = new Set(removed.value);

    ids.forEach((id) => (gone ? next.add(id) : next.delete(id)));
    removed.value = next;
}

// ── Selection ───────────────────────────────────────────────────────────

const selection = useSelection(items);
const selected = selection.selected;

// Items that leave the list leave the selection too.
watch(items, (list) => {
    if (selected.value.size === 0) {
        return;
    }

    const present = new Set(list.map((photo) => photo.id));
    const kept = [...selected.value].filter((id) => present.has(id));

    if (kept.length !== selected.value.size) {
        selected.value = new Set(kept);
    }
});

function onPhotoClick(photo: Photo, event: MouseEvent): void {
    const index = indexById.value.get(photo.id);

    if (index === undefined) {
        return;
    }

    if (selection.handleClick(photo, index, event)) {
        return;
    }

    // While a selection is active, clicking toggles instead of opening.
    if (selected.value.size > 0) {
        selection.toggle(photo.id, index);

        return;
    }

    lightboxHistory.open(photo.id);
}

function onCheckboxClick(photo: Photo, event: { shiftKey: boolean }): void {
    const index = indexById.value.get(photo.id);

    if (index === undefined) {
        return;
    }

    if (event.shiftKey) {
        selection.selectRange(index);

        return;
    }

    selection.toggle(photo.id, index);
}

function toggleMonth(photos: Photo[], select: boolean): void {
    const next = new Set(selected.value);

    photos.forEach((photo) =>
        select ? next.add(photo.id) : next.delete(photo.id),
    );
    selected.value = next;
}

function bulkDownload(): void {
    void downloadAsZip([...selected.value]);
}

const selectedPhoto = computed<Photo | null>(() => {
    if (selected.value.size !== 1) {
        return null;
    }

    const [id] = [...selected.value];
    const index = indexById.value.get(id);

    return index === undefined ? null : (items.value[index] ?? null);
});

// ── Lightbox ────────────────────────────────────────────────────────────

const lightboxId = shallowRef<string | null>(null);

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

// The photo shown may disappear (the page was reloaded without it).
watch(lightboxIndex, (index) => {
    if (lightboxId.value !== null && index === -1) {
        lightboxHistory.close();
    }
});

/** The lightbox shows a photo that is about to leave: show a neighbour. */
function stepAwayFrom(ids: string[]): void {
    if (lightboxId.value === null || !ids.includes(lightboxId.value)) {
        return;
    }

    const list = items.value;
    const at = indexById.value.get(lightboxId.value) ?? -1;
    const gone = new Set(ids);
    const after = list.slice(at + 1).find((p) => !gone.has(p.id));
    const before = list
        .slice(0, Math.max(0, at))
        .reverse()
        .find((p) => !gone.has(p.id));
    const neighbour = after ?? before ?? null;

    if (neighbour) {
        lightboxId.value = neighbour.id;
        lightboxHistory.moved(neighbour.id);
    } else {
        lightboxHistory.close();
    }
}

function showInFolder(photo: Photo): void {
    lightboxHistory.abandon();
    router.visit(locationHref({ id: photo.id, parent_id: photo.parent_id }));
}

// ── Album changes ───────────────────────────────────────────────────────

const working = ref(false);

/** Takes items out of the album (the files are not touched); undoable. */
async function removeItems(ids: string[]): Promise<void> {
    if (ids.length === 0 || working.value) {
        return;
    }

    const previousCover = albumState.value.cover_file_id;

    working.value = true;
    stepAwayFrom(ids);
    setRemoved(ids, true);
    selection.clear();

    try {
        const result = await removeFromAlbum(albumState.value.id, ids);

        albumState.value = result.album;
        toast.success(t('albums.removed', Math.max(1, result.removed)), {
            action: {
                label: t('albums.undo'),
                onClick: () => void undoRemove(ids, previousCover),
            },
        });
    } catch (error) {
        setRemoved(ids, false);
        toast.error(t(albumErrorKey(error)));
    } finally {
        working.value = false;
    }
}

async function undoRemove(
    ids: string[],
    previousCover: string | null,
): Promise<void> {
    try {
        const result = await addToAlbum(albumState.value.id, ids);
        let album = result.album;

        // The cover went with the removed items: give it back.
        if (previousCover && ids.includes(previousCover)) {
            album = await setAlbumCover(album.id, previousCover).catch(
                () => album,
            );
        }

        albumState.value = album;
        setRemoved(ids, false);
        toast.success(
            t(
                'albums.restoredToAlbum',
                Math.max(1, result.added + result.already),
            ),
        );
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    }
}

async function chooseCover(photo: Photo | null): Promise<void> {
    if (working.value) {
        return;
    }

    working.value = true;

    try {
        albumState.value = await setAlbumCover(
            albumState.value.id,
            photo?.id ?? null,
        );
        toast.success(photo ? t('albums.coverSet') : t('albums.coverReset'));

        if (photo) {
            selection.clear();
        }
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    } finally {
        working.value = false;
    }
}

/** The album's own actions in the viewer's menu, for the item on screen. */
function albumActions(photo: Photo): ViewerAction[] {
    if (isAuto.value) {
        return [];
    }

    const isCover = coverId.value === photo.id;

    return [
        {
            id: 'cover',
            icon: 'photo_album',
            fill: isCover,
            label: isCover ? t('albums.isCover') : t('albums.setCover'),
            disabled: working.value || isCover,
            run: () => void chooseCover(photo),
        },
        {
            id: 'remove',
            icon: 'hide_image',
            label: t('albums.remove'),
            disabled: working.value,
            run: () => void removeItems([photo.id]),
        },
    ];
}

const renaming = ref(false);
const deleting = ref(false);

// The confirmation (ConfirmDialog) keeps the focus inside while open and
// gives it back to the Delete button when it closes.

async function rename(name: string): Promise<void> {
    if (working.value) {
        return;
    }

    working.value = true;

    try {
        albumState.value = await renameAlbum(albumState.value.id, name);
        renaming.value = false;
        toast.success(t('albums.renamed'));
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    } finally {
        working.value = false;
    }
}

async function destroyAlbum(): Promise<void> {
    if (working.value) {
        return;
    }

    working.value = true;

    const name = albumState.value.name;

    try {
        await deleteAlbum(albumState.value.id);
        deleting.value = false;
        toast.success(t('albums.deleted', { name }));
        router.visit(albumsIndex.url());
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    } finally {
        working.value = false;
    }
}

// ── Trash and star (as in the gallery) ──────────────────────────────────

/** Partial reload after a change: the album summary, never the pages. */
const ALBUM_ONLY = ['album'];

function trash(ids: string[]): void {
    if (ids.length === 0) {
        return;
    }

    stepAwayFrom(ids);
    setRemoved(ids, true);
    selection.clear();

    let succeeded = false;

    router.post(
        '/files/bulk',
        { action: 'trash', ids },
        {
            preserveScroll: true,
            preserveState: true,
            only: ALBUM_ONLY,
            onSuccess: () => {
                succeeded = true;
                toast.success(t('photos.trashed', ids.length), {
                    action: {
                        label: t('photos.undo'),
                        onClick: () => restore(ids),
                    },
                });
            },
            onFinish: () => {
                if (!succeeded) {
                    setRemoved(ids, false);
                    toast.error(t('photos.trashFailed'));
                }
            },
        },
    );
}

function restore(ids: string[]): void {
    let succeeded = false;

    router.post(
        '/files/bulk',
        { action: 'restore', ids },
        {
            preserveScroll: true,
            preserveState: true,
            only: ALBUM_ONLY,
            onSuccess: () => {
                succeeded = true;
                setRemoved(ids, false);
                toast.success(t('photos.restored', ids.length));
            },
            onFinish: () => {
                if (!succeeded) {
                    toast.error(t('photos.restoreFailed'));
                }
            },
        },
    );
}

function setStar(photo: Photo, starred: boolean): void {
    const next = new Map(starOverrides.value);

    next.set(photo.id, starred);
    starOverrides.value = next;
}

function toggleStar(photo: Photo): void {
    const before = photo.is_starred;
    const after = !before;
    let succeeded = false;

    setStar(photo, after);

    router.patch(
        `/files/${photo.id}`,
        { is_starred: after },
        {
            preserveScroll: true,
            preserveState: true,
            only: ALBUM_ONLY,
            onSuccess: () => {
                succeeded = true;
            },
            onFinish: () => {
                if (!succeeded) {
                    setStar(photo, before);
                    toast.error(t('photos.starFailed'));
                }
            },
        },
    );
}

const headerButton =
    'flex items-center gap-1.5 rounded-xl border border-outline-variant px-3 py-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-on-surface disabled:opacity-50';
</script>

<template>
    <Head :title="albumState.name" />

    <Teleport to="body">
        <Lightbox
            v-if="lightboxIndex >= 0"
            v-model:index="lightboxIndex"
            :items="items"
            :has-more="hasMore"
            :loading-more="loadingMore"
            :total="albumState.count"
            :album-id="isAuto ? null : albumState.id"
            :extra-actions="albumActions"
            @close="lightboxHistory.close()"
            @need-more="loadMore"
            @trash="(photo) => trash([photo.id])"
            @star="toggleStar"
            @show-in-folder="showInFolder"
        />
    </Teleport>

    <AddToAlbumDialog
        v-if="albumIds"
        :ids="albumIds"
        @done="albumAdded"
        @close="albumIds = null"
    />

    <AlbumNameDialog
        v-if="naming"
        :title="t('gallery.auto.saveTitle')"
        :submit-label="t('albums.create')"
        :initial="albumState.name"
        :busy="savingAuto"
        allow-unchanged
        @submit="saveAsAlbum"
        @close="naming = false"
    />

    <AlbumNameDialog
        v-if="renaming"
        :title="t('albums.renameTitle')"
        :submit-label="t('albums.save')"
        :initial="albumState.name"
        :busy="working"
        @submit="rename"
        @close="renaming = false"
    />

    <ConfirmDialog
        v-model:open="deleting"
        destructive
        :busy="working"
        :title="t('albums.deleteTitle', { name: albumState.name })"
        :description="t('albums.deleteBody')"
        :cancel-label="t('albums.cancel')"
        :confirm-label="t('albums.deleteConfirm')"
        :confirm-attrs="{ 'data-album-delete-confirm': '' }"
        @confirm="destroyAlbum"
    />

    <div class="p-4 sm:p-6 md:p-8">
        <!-- Header -->
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <Link
                    :href="backHref"
                    class="mb-1 inline-flex items-center gap-1 rounded-md text-[13px] text-on-surface-variant transition-colors hover:text-on-surface"
                    data-album-back
                >
                    <Icon name="arrow_back" :size="16" />
                    {{ isAuto ? t('gallery.auto.back') : t('albums.back') }}
                </Link>
                <h1
                    class="truncate text-[28px] font-bold tracking-[-0.01em] text-on-surface"
                    :title="albumState.name"
                >
                    {{ albumState.name }}
                </h1>
                <p
                    class="mt-0.5 text-[14px] text-on-surface-variant"
                    data-album-count
                >
                    {{ t('albums.count', albumState.count) }}
                    <template v-if="dateRange"> · {{ dateRange }}</template>
                </p>
            </div>

            <div v-if="isAuto" class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="flex items-center gap-1.5 rounded-xl bg-primary px-4 py-2 text-[13px] font-medium text-on-primary transition-opacity hover:opacity-90 disabled:opacity-50"
                    :disabled="savingAuto || albumState.count === 0"
                    :title="
                        auto && albumState.count > auto.save_max
                            ? t('gallery.auto.saveLimit', { n: auto.save_max })
                            : t('gallery.auto.readOnly')
                    "
                    data-auto-save
                    @click="naming = true"
                >
                    <Icon name="library_add" :size="18" />
                    {{ t('gallery.auto.save') }}
                </button>
            </div>

            <div v-else class="flex flex-wrap items-center gap-2">
                <Link
                    :href="photosIndex.url()"
                    :class="headerButton"
                    :title="t('albums.addPhotosHint')"
                >
                    <Icon name="add_photo_alternate" :size="18" />
                    {{ t('albums.addPhotos') }}
                </Link>
                <button
                    type="button"
                    :class="headerButton"
                    :disabled="working"
                    data-album-rename
                    @click="renaming = true"
                >
                    <Icon name="edit" :size="18" />
                    {{ t('albums.rename') }}
                </button>
                <button
                    v-if="albumState.cover_file_id"
                    type="button"
                    :class="headerButton"
                    :title="t('albums.resetCoverHint')"
                    :disabled="working"
                    data-album-reset-cover
                    @click="chooseCover(null)"
                >
                    <Icon name="auto_awesome" :size="18" />
                    {{ t('albums.resetCover') }}
                </button>
                <button
                    type="button"
                    class="flex items-center gap-1.5 rounded-xl border border-outline-variant px-3 py-2 text-[13px] font-medium text-error transition-colors hover:bg-error-container disabled:opacity-50"
                    :disabled="working"
                    data-album-delete
                    @click="deleting = true"
                >
                    <Icon name="delete" :size="18" />
                    {{ t('albums.delete') }}
                </button>
            </div>
        </div>

        <!-- Bulk action bar -->
        <div
            v-if="selected.size > 0"
            class="sticky top-2 z-20 mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-primary/30 bg-secondary-container/90 px-4 py-2.5 backdrop-blur-sm"
        >
            <span class="text-[13px] font-medium text-primary">{{
                t('photos.selectedCount', selected.size)
            }}</span>
            <div class="flex-1"></div>
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-on-surface transition-colors hover:bg-surface-container-low"
                @click="bulkDownload"
            >
                <Icon name="download" :size="17" />
                {{ t('photos.download') }}
            </button>
            <button
                v-if="isAuto"
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-on-surface transition-colors hover:bg-surface-container-low"
                data-auto-add-to-album
                @click="openAddToAlbum([...selected], true)"
            >
                <Icon name="photo_album" :size="17" />
                {{ t('albums.add.action') }}
            </button>
            <button
                v-if="!isAuto && selectedPhoto && selectedPhoto.id !== coverId"
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-on-surface transition-colors hover:bg-surface-container-low disabled:opacity-50"
                :disabled="working"
                data-album-set-cover
                @click="chooseCover(selectedPhoto)"
            >
                <Icon name="photo_album" :size="17" />
                {{ t('albums.setCover') }}
            </button>
            <button
                v-if="!isAuto"
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-on-surface transition-colors hover:bg-surface-container-low disabled:opacity-50"
                :disabled="working"
                data-album-remove
                @click="removeItems([...selected])"
            >
                <Icon name="hide_image" :size="17" />
                {{ t('albums.remove') }}
            </button>
            <button
                type="button"
                class="flex items-center rounded-lg p-1.5 text-on-surface-variant transition-colors hover:bg-surface-container-low"
                :title="t('photos.clearSelection')"
                :aria-label="t('photos.clearSelection')"
                @click="selection.clear"
            >
                <Icon name="close" :size="17" />
            </button>
        </div>

        <!-- Empty state -->
        <div
            v-if="!items.length && !hasMore && !loadingMore"
            class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-outline-variant p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-surface-container-highest text-secondary"
            >
                <Icon name="photo_album" :size="32" />
            </div>
            <h3 class="mb-2 text-[18px] font-semibold text-on-surface">
                {{ t('albums.emptyAlbumTitle') }}
            </h3>
            <p
                v-if="!isAuto"
                class="max-w-md text-[14px] text-on-surface-variant"
            >
                {{ t('albums.emptyAlbumHint') }}
            </p>
            <Link
                :href="photosIndex.url()"
                class="mt-4 rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container-low"
            >
                {{ t('albums.goToGallery') }}
            </Link>
        </div>

        <!-- Month groups, a page at a time -->
        <InfiniteScroll
            ref="scroller"
            data="photos"
            only-next
            preserve-url
            :buffer="1200"
            class="space-y-8"
        >
            <PhotoGrid
                :items="items"
                :selected="selected"
                :cover-id="coverId"
                @tile-click="onPhotoClick"
                @tile-open="(photo) => lightboxHistory.open(photo.id)"
                @tile-toggle="onCheckboxClick"
                @toggle-month="toggleMonth"
            />

            <!-- The next page: placeholder tiles where its photos will
                 appear, so nothing moves when they do -->
            <template #next="{ loading, hasMore: more, fetch }">
                <PhotoGridSkeleton
                    v-if="loading"
                    class="mt-1"
                    :label="t('photos.loadingMore')"
                />
                <div
                    v-else-if="more"
                    class="flex justify-center py-8"
                    data-photos-more
                >
                    <button
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container-low"
                        @click="fetch"
                    >
                        {{ t('photos.loadMore') }}
                    </button>
                </div>
            </template>
        </InfiniteScroll>
    </div>
</template>
