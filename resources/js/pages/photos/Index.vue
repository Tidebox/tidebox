<script setup lang="ts">
import type { InfiniteScrollRef } from '@inertiajs/core';
import { Head, InfiniteScroll, Link, router, usePage } from '@inertiajs/vue3';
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
import { toast } from 'vue-sonner';
import FolderModeSwitch from '@/components/files/FolderModeSwitch.vue';
import Icon from '@/components/Icon.vue';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';
import {
    galleryCountsKey,
    rememberCounts,
    rememberedCounts,
} from '@/components/photos/galleryCounts';
import type { GalleryCounts } from '@/components/photos/galleryCounts';
import Lightbox from '@/components/photos/Lightbox.vue';
import PhotoDateRail from '@/components/photos/PhotoDateRail.vue';
import type { RailMonth } from '@/components/photos/PhotoDateRail.vue';
import PhotoGrid from '@/components/photos/PhotoGrid.vue';
import PhotoGridSkeleton from '@/components/photos/PhotoGridSkeleton.vue';
import PhotoSearchField from '@/components/photos/PhotoSearchField.vue';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type {
    GalleryFolder,
    Photo,
    PhotoChip,
    PhotoPage,
} from '@/components/photos/types';
import { useLightboxHistory } from '@/components/photos/useLightboxHistory';
import { Button } from '@/components/ui/button';
import { useSelection } from '@/composables/useSelection';
import { locationHref } from '@/files/actions/location';
import { downloadAsZip } from '@/lib/zipDownload';

const props = defineProps<{
    photos: PhotoPage;
    /** Dated photos and videos of this gallery (deferred). */
    total?: number;
    /** Photos and videos without a capture date yet (with the page). */
    undated?: number;
    folder: GalleryFolder | null;
    subfolders: boolean;
    /** The type chip shown (?kind=). */
    kind?: PhotoChip;
    /** Dated items per chip (deferred). */
    kindCounts?: Partial<Record<PhotoChip, number>>;
    /** Every month of the chip shown, for the date rail (with the page). */
    months: RailMonth[];
    /** Search by content is offered (optional ML service). */
    contentSearch?: boolean;
}>();

const { t } = useI18n();
const page = usePage();

// ── Loaded items ────────────────────────────────────────────────────────
// The pages merged by <InfiniteScroll>, minus what was moved to the trash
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

// ── Counts (deferred) ───────────────────────────────────────────────────
// They arrive in a second request after the first tiles. Until then the
// counts last seen for this gallery stand in (a return visit, a jump on
// the date rail), so the chips and the notice are there at once. The
// months of the date rail come with the page itself.

// The chip counts and the undated notice belong to the gallery, the total
// to the chip shown.
const galleryKey = computed(() =>
    galleryCountsKey(props.folder?.id ?? null, props.subfolders),
);
const chipKey = computed(() =>
    galleryCountsKey(
        props.folder?.id ?? null,
        props.subfolders,
        props.kind ?? 'all',
    ),
);

const counts = computed<GalleryCounts>(() => {
    const gallery = rememberedCounts(galleryKey.value);
    const chip = rememberedCounts(chipKey.value);

    return {
        total: props.total ?? chip.total,
        undated: props.undated ?? gallery.undated,
        kindCounts: props.kindCounts ?? gallery.kindCounts,
    };
});

watch(
    () => [props.total, props.undated, props.kindCounts],
    () => {
        rememberCounts(galleryKey.value, {
            undated: props.undated,
            kindCounts: props.kindCounts,
        });
        rememberCounts(chipKey.value, { total: props.total });
    },
    { immediate: true },
);

const undatedShown = computed(() => counts.value.undated ?? 0);

// ── Header ──────────────────────────────────────────────────────────────

const title = computed(() => props.folder?.name ?? t('photos.title'));

/** The number of dated items (deferred; refreshed after every trash or restore). */
const totalShown = computed<number | null>(() => counts.value.total ?? null);

const countLabel = computed(() => {
    if (totalShown.value !== null) {
        return t('photos.count', totalShown.value);
    }

    return items.value.length > 0 ? t('photos.counting') : '';
});

function galleryHref(include: boolean, chip: PhotoChip): string {
    const params = new URLSearchParams();

    if (props.folder) {
        params.set('folder', props.folder.id);
    }

    if (include) {
        params.set('subfolders', '1');
    }

    if (chip !== 'all') {
        params.set('kind', chip);
    }

    const query = params.toString();

    return query === '' ? '/photos' : `/photos?${query}`;
}

function subfoldersHref(include: boolean): string {
    return galleryHref(include, props.kind ?? 'all');
}

// ── Date rail ───────────────────────────────────────────────────────────
// The month at the top of the screen is marked on the rail; a click on
// the rail scrolls to a loaded month, or opens the gallery at a month not
// loaded yet (its cursor), from where newer pages load while scrolling up.

const currentMonth = ref<string | null>(null);
const opensAtCursor = ref(
    new URLSearchParams(window.location.search).has('cursor'),
);
let monthObserver: IntersectionObserver | null = null;
const visibleMonths = new Map<Element, number>();

function observeMonths(): void {
    monthObserver?.disconnect();
    visibleMonths.clear();
    monthObserver = new IntersectionObserver(
        (entries) => {
            for (const entry of entries) {
                if (entry.isIntersecting) {
                    visibleMonths.set(
                        entry.target,
                        entry.boundingClientRect.top,
                    );
                } else {
                    visibleMonths.delete(entry.target);
                }
            }

            // The topmost month still on screen.
            let top: Element | null = null;

            for (const [element] of visibleMonths) {
                if (
                    !top ||
                    element.compareDocumentPosition(top) &
                        Node.DOCUMENT_POSITION_FOLLOWING
                ) {
                    top = element;
                }
            }

            currentMonth.value =
                (top as HTMLElement | null)?.dataset.month ??
                currentMonth.value;
        },
        // A month counts while it covers the band below the sticky header.
        { rootMargin: '-80px 0px -60% 0px' },
    );

    const sections = document.querySelectorAll<HTMLElement>(
        '[data-photos-month]',
    );

    sections.forEach((element) => monthObserver?.observe(element));
    // Until the first scroll, the month on top is the first one.
    currentMonth.value ??= sections[0]?.dataset.month ?? null;
}

watch(
    () => items.value.length,
    () => nextTick(observeMonths),
);
onMounted(observeMonths);
onBeforeUnmount(() => monthObserver?.disconnect());

function monthElement(month: string): HTMLElement | null {
    return document.querySelector<HTMLElement>(
        `[data-photos-month][data-month="${month}"]`,
    );
}

function jumpTo(month: RailMonth): void {
    const loaded = monthElement(month.month);

    if (loaded) {
        loaded.scrollIntoView({ behavior: 'smooth', block: 'start' });

        return;
    }

    const params = new URLSearchParams(window.location.search);

    params.set('cursor', month.cursor);
    router.visit(`/photos?${params.toString()}`, {
        reset: ['photos'],
        preserveState: true,
        onSuccess: () => {
            opensAtCursor.value = true;
            nextTick(() =>
                monthElement(month.month)?.scrollIntoView({ block: 'start' }),
            );
        },
    });
}

// ── Type chips ──────────────────────────────────────────────────────────

const CHIPS: PhotoChip[] = [
    'all',
    'photo',
    'video',
    'screenshot',
    'selfie',
    'panorama',
    'raw',
];

const activeChip = computed<PhotoChip>(() => props.kind ?? 'all');

/** Chips with nothing in them are hidden once the counts arrived (except the active one). */
const chips = computed(() =>
    CHIPS.filter(
        (chip) =>
            chip === 'all' ||
            chip === activeChip.value ||
            counts.value.kindCounts === undefined ||
            (counts.value.kindCounts[chip] ?? 0) > 0,
    ).map((chip) => ({
        key: chip,
        href: galleryHref(props.subfolders, chip),
        count: counts.value.kindCounts?.[chip],
    })),
);

// ── Selection ───────────────────────────────────────────────────────────
// Shift-click selects a range from the last touched item, ctrl/cmd-click
// toggles one item on top of the current selection. Ranges walk the
// loaded items in order, not the month grouping used to render them.

const selection = useSelection(items);
const selected = selection.selected;

// Items that leave the list (trashed) leave the selection too.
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
    // POSTed as a hidden form (ids in the body, up to the server's limit),
    // so a large selection never runs into the request-line length limit.
    void downloadAsZip([...selected.value]);
}

// ── Trash and star (the grid keeps its place) ───────────────────────────

/** Partial reload after a change: the counts, never the loaded pages. */
const COUNTS_ONLY = ['total', 'undated', 'kindCounts'];

function setRemoved(ids: string[], gone: boolean): void {
    const next = new Set(removed.value);

    ids.forEach((id) => (gone ? next.add(id) : next.delete(id)));
    removed.value = next;
}

function trash(ids: string[]): void {
    if (ids.length === 0) {
        return;
    }

    // A trashed photo on screen gives way to its neighbour.
    if (lightboxId.value !== null && ids.includes(lightboxId.value)) {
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

    setRemoved(ids, true);
    selection.clear();

    let succeeded = false;

    router.post(
        '/files/bulk',
        { action: 'trash', ids },
        {
            preserveScroll: true,
            preserveState: true,
            only: COUNTS_ONLY,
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
            only: COUNTS_ONLY,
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
            // Any small prop: the point is not to reload the photos.
            only: ['subfolders'],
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

// ── Undated photos ──────────────────────────────────────────────────────

const dating = ref(false);

function dateUndated(): void {
    if (dating.value) {
        return;
    }

    dating.value = true;

    router.post(
        '/photos/dates',
        {},
        {
            preserveState: true,
            preserveScroll: true,
            only: COUNTS_ONLY,
            // The newly dated photos land anywhere in the timeline: load it
            // again from the top.
            reset: ['photos'],
            onSuccess: (response) => {
                const flashed = (
                    response.flash as Record<string, unknown> | undefined
                )?.photoDates as
                    | { dated?: number; failed?: number; remaining?: number }
                    | undefined;
                const dated = flashed?.dated ?? 0;
                const failed = flashed?.failed ?? 0;
                const remaining = flashed?.remaining ?? 0;

                selection.clear();

                if (failed > 0) {
                    toast.warning(t('photos.undated.failed', failed));
                } else if (remaining > 0) {
                    toast.info(
                        t('photos.undated.partial', {
                            dated,
                            remaining,
                        }),
                    );
                } else {
                    toast.success(t('photos.undated.done', dated));
                }
            },
            onError: () => {
                toast.error(t('photos.undated.error'));
            },
            onFinish: () => {
                dating.value = false;
            },
        },
    );
}

// ── Albums ──────────────────────────────────────────────────────────
// "Add to album" for the selection (bulk bar) or the photo on screen
// (lightbox). The photos stay where they are.

/** Ids the "Add to album" dialog is open for; null while it is closed. */
const albumIds = ref<string[] | null>(null);
/** The dialog was opened from the selection, which is cleared after. */
let albumFromSelection = false;

function openAddToAlbum(ids: string[], fromSelection: boolean): void {
    if (ids.length === 0) {
        return;
    }

    albumFromSelection = fromSelection;
    albumIds.value = ids;
}

function albumAdded(): void {
    if (albumFromSelection) {
        selection.clear();
    }
}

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

function showInFolder(photo: Photo): void {
    lightboxHistory.abandon();
    router.visit(locationHref({ id: photo.id, parent_id: photo.parent_id }));
}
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
            :total="totalShown"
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

    <div class="p-4 sm:p-6 md:p-8">
        <!-- Header -->
        <div
            class="flex flex-wrap items-end justify-between gap-3"
            :class="folder ? 'mb-6' : 'mb-4'"
        >
            <div class="min-w-0">
                <p
                    v-if="folder"
                    class="mb-1 flex items-center gap-1 type-label-large text-on-surface-variant"
                >
                    <Icon name="photo_library" :size="16" />
                    {{ t('photos.folderGallery') }}
                </p>
                <h1 class="truncate type-headline-medium text-on-surface">
                    {{ title }}
                </h1>
                <p
                    v-if="countLabel"
                    class="mt-0.5 type-body-medium text-on-surface-variant"
                    data-photos-count
                >
                    {{ countLabel }}
                </p>
            </div>

            <PhotoSearchField
                v-if="!folder && contentSearch"
                class="w-full sm:w-80"
            />

            <div v-if="folder" class="flex flex-wrap items-center gap-2">
                <Link
                    :href="subfoldersHref(!subfolders)"
                    class="flex h-10 items-center gap-1.5 rounded-full border px-3.5 type-label-large transition-colors"
                    :class="
                        subfolders
                            ? 'border-primary/40 bg-secondary-container/60 text-primary'
                            : 'border-outline-variant text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface'
                    "
                    role="switch"
                    :aria-checked="subfolders"
                >
                    <Icon
                        :name="
                            subfolders ? 'check_box' : 'check_box_outline_blank'
                        "
                        :size="18"
                    />
                    {{ t('photos.includeSubfolders') }}
                </Link>
                <FolderModeSwitch
                    :folder-id="folder.id"
                    active="gallery"
                    :subfolders="subfolders"
                />
                <Link
                    href="/photos"
                    class="flex h-10 items-center gap-1.5 rounded-full border border-outline px-3.5 type-label-large text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-on-surface"
                >
                    <Icon name="photo_library" :size="18" />
                    {{ t('photos.allPhotos') }}
                </Link>
            </div>
        </div>

        <PhotosTabs v-if="!folder" active="photos" />

        <!-- Type chips, on one line that scrolls (its height never changes):
             the empty ones fade out when the counts arrive and the others
             slide into place -->
        <TransitionGroup
            v-if="chips.length > 1"
            tag="nav"
            class="relative -mx-4 mb-4 scrollbar-none flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:px-0"
            :aria-label="t('gallery.chips.label')"
            data-photos-chips
            move-class="transition-transform duration-300 ease-out motion-reduce:transition-none"
            leave-active-class="absolute transition-opacity duration-200 motion-reduce:transition-none"
            leave-to-class="opacity-0"
        >
            <Link
                v-for="chip in chips"
                :key="chip.key"
                :href="chip.href"
                class="flex h-8 shrink-0 items-center gap-1.5 rounded-full border px-3 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    activeChip === chip.key
                        ? 'border-transparent bg-secondary-container ps-2 text-on-secondary-container'
                        : 'border-outline-variant text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                "
                :aria-current="activeChip === chip.key ? 'true' : undefined"
                :data-chip="chip.key"
                preserve-scroll
            >
                <Icon v-if="activeChip === chip.key" name="check" :size="18" />
                {{ t(`gallery.chips.${chip.key}`) }}
                <span
                    v-if="chip.count !== undefined"
                    class="animate-in tabular-nums opacity-70 duration-300 fade-in motion-reduce:animate-none"
                    >{{ chip.count }}</span
                >
                <span
                    v-else
                    class="h-3 w-5 animate-pulse rounded-full bg-on-surface/10 motion-reduce:animate-none"
                    aria-hidden="true"
                />
            </Link>
        </TransitionGroup>

        <!-- Photos without a capture date: opens out instead of pushing
             the grid down in one jump -->
        <Transition
            enter-from-class="grid-rows-[0fr] opacity-0"
            enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none"
            leave-active-class="transition-[grid-template-rows,opacity] duration-200 ease-in motion-reduce:transition-none"
            leave-to-class="grid-rows-[0fr] opacity-0"
        >
            <div v-if="undatedShown > 0" class="grid grid-rows-[1fr]">
                <div class="min-h-0 overflow-hidden">
                    <div class="pb-4">
                        <div
                            class="flex flex-wrap items-center gap-3 rounded-3xl bg-surface-container-low py-3 ps-4 pe-3"
                            role="status"
                        >
                            <span
                                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                            >
                                <Icon name="event_busy" :size="20" />
                            </span>
                            <p
                                class="min-w-0 flex-1 basis-52 type-body-medium text-on-surface"
                            >
                                {{ t('photos.undated.notice', undatedShown) }}
                            </p>
                            <Button
                                variant="tonal"
                                :disabled="dating"
                                @click="dateUndated"
                            >
                                <Icon
                                    v-if="dating"
                                    name="progress_activity"
                                    :size="18"
                                    class="animate-spin"
                                />
                                {{
                                    dating
                                        ? t('photos.undated.working')
                                        : t('photos.undated.action')
                                }}
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Bulk action bar -->
        <div
            v-if="selected.size > 0"
            class="sticky top-2 z-20 mb-4 flex flex-wrap items-center gap-1 rounded-full bg-secondary-container py-1.5 ps-2 pe-3 text-on-secondary-container shadow-elevation-2"
        >
            <button
                type="button"
                class="flex size-10 items-center justify-center rounded-full transition-colors hover:bg-on-secondary-container/8"
                :title="t('photos.clearSelection')"
                :aria-label="t('photos.clearSelection')"
                @click="selection.clear"
            >
                <Icon name="close" :size="20" />
            </button>
            <span class="type-title-small">{{
                t('photos.selectedCount', selected.size)
            }}</span>
            <div class="flex-1"></div>
            <button
                type="button"
                class="flex h-10 items-center gap-2 rounded-full px-3 type-label-large transition-colors hover:bg-on-secondary-container/8"
                @click="bulkDownload"
            >
                <Icon name="download" :size="20" />
                {{ t('photos.download') }}
            </button>
            <button
                type="button"
                class="flex h-10 items-center gap-2 rounded-full px-3 type-label-large transition-colors hover:bg-on-secondary-container/8"
                data-photos-album
                @click="openAddToAlbum([...selected], true)"
            >
                <Icon name="photo_album" :size="20" />
                {{ t('albums.add.action') }}
            </button>
            <button
                type="button"
                class="flex h-10 items-center gap-2 rounded-full px-3 type-label-large text-error transition-colors hover:bg-error/10"
                data-photos-trash
                @click="trash([...selected])"
            >
                <Icon name="delete" :size="20" />
                {{ t('photos.moveToTrash') }}
            </button>
        </div>

        <!-- Empty state -->
        <div
            v-if="!items.length && !hasMore && !loadingMore"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex size-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="photo_library" :size="32" />
            </div>
            <h3 class="mb-2 type-title-large text-on-surface">
                {{
                    folder
                        ? t('photos.emptyFolderTitle')
                        : t('photos.emptyTitle')
                }}
            </h3>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{
                    folder
                        ? subfolders
                            ? t('photos.emptyTreeHint')
                            : t('photos.emptyFolderHint')
                        : t('photos.emptyHint')
                }}
            </p>
            <Link
                v-if="folder && !subfolders"
                :href="subfoldersHref(true)"
                class="mt-4 flex h-10 items-center rounded-full px-4 type-label-large text-primary transition-colors hover:bg-primary/8"
            >
                {{ t('photos.includeSubfolders') }}
            </Link>
        </div>

        <!-- Month groups, a page at a time, with the date rail beside them.
             InfiniteScroll renders a fragment (loader above, items, loader
             below): its own column keeps the loaders under the grid instead
             of beside it, where they took width and reflowed every tile. -->
        <div class="flex items-start gap-4">
            <div class="min-w-0 flex-1">
                <InfiniteScroll
                    :key="opensAtCursor ? 'cursor' : 'top'"
                    ref="scroller"
                    data="photos"
                    :only-next="!opensAtCursor"
                    preserve-url
                    :buffer="1200"
                    class="space-y-6"
                >
                    <PhotoGrid
                        :items="items"
                        :selected="selected"
                        @tile-click="onPhotoClick"
                        @tile-open="(photo) => lightboxHistory.open(photo.id)"
                        @tile-toggle="onCheckboxClick"
                        @toggle-month="toggleMonth"
                    />

                    <template #previous="{ loading }">
                        <div
                            v-if="loading"
                            class="flex justify-center py-6"
                            role="status"
                        >
                            <Icon
                                name="progress_activity"
                                :size="22"
                                class="animate-spin text-primary"
                            />
                        </div>
                    </template>

                    <!-- The next page: placeholder tiles where its photos
                         will appear, so nothing moves when they do -->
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
                            <Button variant="tonal" @click="fetch">
                                {{ t('photos.loadMore') }}
                            </Button>
                        </div>
                    </template>
                </InfiniteScroll>
            </div>

            <!-- The months come with the page: the rail is drawn in the
                 same frame as the grid and never narrows it afterwards -->
            <aside
                v-if="months.length > 0"
                class="sticky top-4 hidden h-[calc(100dvh-9rem)] w-20 shrink-0 md:block"
            >
                <PhotoDateRail
                    :months="months"
                    :current="currentMonth"
                    @jump="jumpTo"
                />
            </aside>
        </div>
    </div>
</template>
