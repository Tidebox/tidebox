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
import {
    index as peopleIndex,
    merge as mergeRoute,
    moveFaces,
    update as personUpdate,
} from '@/actions/App/Http/Controllers/Photos/PeopleController';
import Icon from '@/components/Icon.vue';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';
import Lightbox from '@/components/photos/Lightbox.vue';
import PersonAvatar from '@/components/photos/people/PersonAvatar.vue';
import PersonNameDialog from '@/components/photos/people/PersonNameDialog.vue';
import PersonPickerDialog from '@/components/photos/people/PersonPickerDialog.vue';
import PhotoGrid from '@/components/photos/PhotoGrid.vue';
import PhotoGridSkeleton from '@/components/photos/PhotoGridSkeleton.vue';
import type {
    Person,
    PersonDetails,
    PersonFace,
    Photo,
    PhotoPage,
} from '@/components/photos/types';
import { useLightboxHistory } from '@/components/photos/useLightboxHistory';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useSelection } from '@/composables/useSelection';
import { locationHref } from '@/files/actions/location';
import { downloadAsZip } from '@/lib/zipDownload';

/**
 * One person of People (ML task "faces"): the round face, the name (to
 * give, change or take away), the photos the person is in, newest first,
 * in the gallery grid and lightbox, and the Faces tab, where the faces
 * that are not this person are moved out (to a new person, or to another
 * one: a split). "Merge with…" joins another person; "Hide" takes the
 * person out of People. None of it touches a file.
 */
const props = defineProps<{
    person: PersonDetails;
    photos: PhotoPage;
    /** Loaded when the Faces tab opens. */
    faces?: PersonFace[];
    /** The other people, loaded when a picker opens. */
    others?: Person[];
}>();

const { t } = useI18n();
const page = usePage();

const displayName = computed(() => props.person.name ?? t('people.unnamedOne'));

const notThemLabel = computed(() =>
    props.person.name
        ? t('people.person.notThem', { name: props.person.name })
        : t('people.person.notThisPerson'),
);

const years = computed<string | null>(() => {
    const from = props.person.from?.slice(0, 4);
    const to = props.person.to?.slice(0, 4);

    if (!from || !to) {
        return null;
    }

    return from === to
        ? t('people.person.inYear', { year: from })
        : t('people.person.years', { from, to });
});

type Tab = 'photos' | 'faces';

const tab = ref<Tab>('photos');
const facesLoading = ref(false);

function loadFaces(): void {
    facesLoading.value = true;
    router.reload({
        only: ['faces'],
        onFinish: () => (facesLoading.value = false),
    });
}

watch(tab, (value) => {
    if (value === 'faces' && props.faces === undefined) {
        loadFaces();
    }

    faceSelection.value = new Set();
});

// ── Photos: loaded pages, selection, lightbox ───────────────────────────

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

const selection = useSelection(items);
const selected = selection.selected;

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

    if (index === undefined || selection.handleClick(photo, index, event)) {
        return;
    }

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
    } else {
        selection.toggle(photo.id, index);
    }
}

function toggleMonth(photos: Photo[], select: boolean): void {
    const next = new Set(selected.value);

    photos.forEach((photo) =>
        select ? next.add(photo.id) : next.delete(photo.id),
    );
    selected.value = next;
}

const albumIds = ref<string[] | null>(null);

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

watch(lightboxIndex, (index) => {
    if (lightboxId.value !== null && index === -1) {
        lightboxHistory.close();
    }
});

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

function setRemoved(ids: string[], gone: boolean): void {
    const next = new Set(removed.value);

    ids.forEach((id) => (gone ? next.add(id) : next.delete(id)));
    removed.value = next;
}

/** Partial reload after a change: the person, never the pages. */
const PERSON_ONLY = ['person'];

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
            only: PERSON_ONLY,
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
            only: PERSON_ONLY,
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

function toggleStar(photo: Photo): void {
    const before = photo.is_starred;
    const after = !before;
    let succeeded = false;
    const next = new Map(starOverrides.value);

    next.set(photo.id, after);
    starOverrides.value = next;

    router.patch(
        `/files/${photo.id}`,
        { is_starred: after },
        {
            preserveScroll: true,
            preserveState: true,
            only: PERSON_ONLY,
            onSuccess: () => {
                succeeded = true;
            },
            onFinish: () => {
                if (!succeeded) {
                    const back = new Map(starOverrides.value);

                    back.set(photo.id, before);
                    starOverrides.value = back;
                    toast.error(t('photos.starFailed'));
                }
            },
        },
    );
}

// ── Faces tab: select, move out, cover ──────────────────────────────────

const faceSelection = ref<Set<number>>(new Set());

function toggleFace(face: PersonFace): void {
    const next = new Set(faceSelection.value);

    if (next.has(face.id)) {
        next.delete(face.id);
    } else {
        next.add(face.id);
    }

    faceSelection.value = next;
}

// ── Person changes ──────────────────────────────────────────────────────

const busy = ref(false);
const naming = ref(false);
const pickingMerge = ref(false);
const pickingMove = ref(false);

function failed(): void {
    toast.error(t('people.saveError'));
}

function openPicker(which: 'merge' | 'move'): void {
    if (props.others === undefined) {
        router.reload({ only: ['others'] });
    }

    if (which === 'merge') {
        pickingMerge.value = true;
    } else {
        pickingMove.value = true;
    }
}

function update(
    data: Record<string, string | boolean | number | null>,
    message: string,
    after?: () => void,
): void {
    if (busy.value) {
        return;
    }

    busy.value = true;
    router.patch(personUpdate.url(props.person.id), data, {
        preserveScroll: true,
        preserveState: true,
        only: PERSON_ONLY,
        onSuccess: () => {
            after?.();
            toast.success(message);
        },
        onError: failed,
        onFinish: () => (busy.value = false),
    });
}

function rename(name: string): void {
    update({ name }, t('people.person.renamed'), () => (naming.value = false));
}

function removeName(): void {
    update({ name: null }, t('people.person.nameRemoved'));
}

function setHidden(hidden: boolean): void {
    update(
        { hidden },
        hidden
            ? t('people.person.hiddenDone', { name: displayName.value })
            : t('people.person.shownDone', { name: displayName.value }),
    );
}

function setCover(): void {
    const [id] = [...faceSelection.value];

    if (id !== undefined) {
        update({ cover_face_id: id }, t('people.person.coverSet'), () => {
            faceSelection.value = new Set();
        });
    }
}

/**
 * Merges with another person. The one with a name stays (this one when
 * both have one) and the page goes to it.
 */
function mergeWith(other: Person | null): void {
    if (!other || busy.value) {
        return;
    }

    const keepOther = props.person.name === null && other.name !== null;
    const into = keepOther ? other.id : props.person.id;
    const from = keepOther ? props.person.id : other.id;

    busy.value = true;
    router.post(
        mergeRoute.url(),
        { into, people: [from], open: true },
        {
            onSuccess: () => {
                pickingMerge.value = false;
                naming.value = false;
                tab.value = 'photos';
                toast.success(t('people.person.mergedDone'));
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
}

/** Moves the faces selected to another person, or to a new one (null). */
function moveSelected(to: Person | null): void {
    const ids = [...faceSelection.value];

    if (!ids.length || busy.value) {
        return;
    }

    busy.value = true;
    router.post(
        moveFaces.url(props.person.id),
        { faces: ids, to: to?.id ?? null },
        {
            preserveScroll: true,
            onSuccess: () => {
                pickingMove.value = false;
                faceSelection.value = new Set();
                // Optional props are not part of the reloaded page.
                loadFaces();
                toast.success(
                    to?.name
                        ? t(
                              'people.person.movedTo',
                              { name: to.name },
                              ids.length,
                          )
                        : t('people.person.moved', ids.length),
                );
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
}

const tabClass = (active: boolean) =>
    [
        '-mb-px flex items-center gap-1.5 border-b-2 px-3 py-2 text-[14px] font-medium whitespace-nowrap transition-colors',
        active
            ? 'border-primary text-primary'
            : 'border-transparent text-on-surface-variant hover:text-on-surface',
    ].join(' ');

const barButton =
    'flex h-9 items-center gap-1.5 rounded-full px-3 type-label-large transition-colors hover:bg-on-secondary-container/8 disabled:opacity-50';
</script>

<template>
    <Head :title="displayName" />

    <Teleport to="body">
        <Lightbox
            v-if="lightboxIndex >= 0"
            v-model:index="lightboxIndex"
            :items="items"
            :has-more="hasMore"
            :loading-more="loadingMore"
            :total="person.photos"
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
        @done="selection.clear()"
        @close="albumIds = null"
    />

    <PersonNameDialog
        v-if="naming"
        :cover-url="person.cover_url"
        :initial="person.name"
        :busy="busy"
        :others="others ?? []"
        @submit="rename"
        @merge="mergeWith"
        @close="naming = false"
    />

    <PersonPickerDialog
        v-if="pickingMerge"
        :title="t('people.person.mergeTitle', { name: displayName })"
        :description="t('people.person.mergeText')"
        :confirm-label="t('people.mergeConfirm')"
        :people="others ?? null"
        :busy="busy"
        @pick="mergeWith"
        @close="pickingMerge = false"
    />

    <PersonPickerDialog
        v-if="pickingMove"
        :title="t('people.person.moveTitle', faceSelection.size)"
        :description="t('people.person.moveText')"
        :confirm-label="t('people.person.move')"
        :people="others ?? null"
        :busy="busy"
        allow-new
        @pick="moveSelected"
        @close="pickingMove = false"
    />

    <div class="p-4 sm:p-6 md:p-8">
        <Link
            :href="peopleIndex.url()"
            class="mb-3 inline-flex items-center gap-1 rounded-md text-[13px] text-on-surface-variant transition-colors hover:text-on-surface"
            data-person-back
        >
            <Icon name="arrow_back" :size="16" />
            {{ t('people.person.back') }}
        </Link>

        <!-- Header -->
        <div class="mb-2 flex flex-wrap items-center gap-4 sm:gap-5">
            <span class="w-20 shrink-0 sm:w-28">
                <PersonAvatar :url="person.cover_url" :icon-size="40" />
            </span>
            <div class="min-w-[12rem] flex-1">
                <div class="flex min-w-0 items-center gap-1">
                    <h1
                        class="truncate type-headline-medium sm:type-headline-large"
                        :class="
                            person.name
                                ? 'text-on-surface'
                                : 'text-on-surface-variant'
                        "
                        :title="displayName"
                        data-person-name-title
                    >
                        {{ displayName }}
                    </h1>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        :title="
                            person.name
                                ? t('people.person.rename')
                                : t('people.addName')
                        "
                        :aria-label="
                            person.name
                                ? t('people.person.rename')
                                : t('people.addName')
                        "
                        data-person-rename
                        @click="
                            naming = true;
                            others === undefined &&
                                router.reload({ only: ['others'] });
                        "
                    >
                        <Icon name="edit" :size="20" />
                    </Button>
                </div>
                <p
                    class="mt-0.5 type-body-medium text-on-surface-variant"
                    data-person-count
                >
                    {{ t('people.photos', person.photos) }}
                    <template v-if="years"> · {{ years }}</template>
                    <template v-if="person.hidden">
                        ·
                        <span
                            class="inline-flex items-center gap-1 rounded-full bg-surface-container-high px-2 py-0.5 type-label-small"
                        >
                            <Icon name="visibility_off" :size="14" />
                            {{ t('people.person.hiddenBadge') }}
                        </span>
                    </template>
                </p>
            </div>
            <div class="flex w-full items-center gap-2 sm:w-auto">
                <Button
                    variant="tonal"
                    class="min-w-0 flex-1 sm:flex-none"
                    :disabled="busy"
                    data-person-merge
                    @click="openPicker('merge')"
                >
                    <Icon name="join" :size="18" />
                    {{ t('people.person.mergeWith') }}
                </Button>
                <Button
                    variant="outlined"
                    class="min-w-0 flex-1 sm:flex-none"
                    :disabled="busy"
                    data-person-hide
                    @click="setHidden(!person.hidden)"
                >
                    <Icon
                        :name="person.hidden ? 'visibility' : 'visibility_off'"
                        :size="18"
                    />
                    {{ person.hidden ? t('people.unhide') : t('people.hide') }}
                </Button>
                <DropdownMenu v-if="person.name">
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            size="icon"
                            :title="t('people.person.more')"
                            :aria-label="t('people.person.more')"
                            data-person-menu
                        >
                            <Icon name="more_vert" :size="20" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-56">
                        <DropdownMenuItem
                            data-person-remove-name
                            @select="removeName"
                        >
                            <Icon name="label_off" :size="20" />
                            {{ t('people.person.removeName') }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>

        <!-- Photos / Faces -->
        <nav
            class="mt-4 mb-5 flex gap-1 border-b border-outline-variant"
            :aria-label="t('people.person.tabsLabel')"
        >
            <button
                type="button"
                :class="tabClass(tab === 'photos')"
                :aria-current="tab === 'photos' ? 'page' : undefined"
                data-person-tab="photos"
                @click="tab = 'photos'"
            >
                <Icon
                    name="photo_library"
                    :size="18"
                    :fill="tab === 'photos'"
                />
                {{ t('people.person.photosTab') }}
            </button>
            <button
                type="button"
                :class="tabClass(tab === 'faces')"
                :aria-current="tab === 'faces' ? 'page' : undefined"
                data-person-tab="faces"
                @click="tab = 'faces'"
            >
                <Icon name="face" :size="18" :fill="tab === 'faces'" />
                {{ t('people.person.facesTab', { n: person.faces }) }}
            </button>
        </nav>

        <!-- Photos -->
        <template v-if="tab === 'photos'">
            <div
                v-if="selected.size > 0"
                class="sticky top-2 z-20 mb-4 flex flex-wrap items-center gap-1 rounded-full bg-secondary-container py-1.5 ps-5 pe-1.5 text-on-secondary-container shadow-elevation-1"
            >
                <span class="type-label-large">{{
                    t('photos.selectedCount', selected.size)
                }}</span>
                <div class="flex-1"></div>
                <button
                    type="button"
                    :class="barButton"
                    @click="downloadAsZip([...selected])"
                >
                    <Icon name="download" :size="18" />
                    {{ t('photos.download') }}
                </button>
                <button
                    type="button"
                    :class="barButton"
                    @click="albumIds = [...selected]"
                >
                    <Icon name="photo_album" :size="18" />
                    {{ t('albums.add.action') }}
                </button>
                <button
                    type="button"
                    class="flex size-9 items-center justify-center rounded-full transition-colors hover:bg-on-secondary-container/8"
                    :title="t('photos.clearSelection')"
                    :aria-label="t('photos.clearSelection')"
                    @click="selection.clear"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>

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
                    @tile-click="onPhotoClick"
                    @tile-open="(photo) => lightboxHistory.open(photo.id)"
                    @tile-toggle="onCheckboxClick"
                    @toggle-month="toggleMonth"
                />

                <template #next="{ loading, hasMore: more, fetch }">
                    <PhotoGridSkeleton
                        v-if="loading"
                        class="mt-1"
                        :label="t('photos.loadingMore')"
                    />
                    <div v-else-if="more" class="flex justify-center py-8">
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
        </template>

        <!-- Faces -->
        <template v-else>
            <div
                v-if="faceSelection.size > 0"
                class="sticky top-2 z-20 mb-4 flex flex-wrap items-center gap-1 rounded-full bg-secondary-container py-1.5 ps-5 pe-1.5 text-on-secondary-container shadow-elevation-1"
                data-faces-selection
            >
                <span class="type-label-large">{{
                    t('people.person.facesSelected', faceSelection.size)
                }}</span>
                <div class="flex-1"></div>
                <button
                    type="button"
                    :class="barButton"
                    :disabled="busy"
                    :title="notThemLabel"
                    data-faces-not-them
                    @click="moveSelected(null)"
                >
                    <Icon name="person_remove" :size="18" />
                    <span class="max-sm:sr-only">{{ notThemLabel }}</span>
                </button>
                <button
                    type="button"
                    :class="barButton"
                    :disabled="busy"
                    :title="t('people.person.moveTo')"
                    data-faces-move
                    @click="openPicker('move')"
                >
                    <Icon name="drive_file_move" :size="18" />
                    <span class="max-sm:sr-only">{{
                        t('people.person.moveTo')
                    }}</span>
                </button>
                <button
                    v-if="faceSelection.size === 1"
                    type="button"
                    :class="barButton"
                    :disabled="busy"
                    :title="t('people.person.setCover')"
                    data-faces-cover
                    @click="setCover"
                >
                    <Icon name="account_circle" :size="18" />
                    <span class="max-sm:sr-only">{{
                        t('people.person.setCover')
                    }}</span>
                </button>
                <button
                    type="button"
                    class="flex size-9 items-center justify-center rounded-full transition-colors hover:bg-on-secondary-container/8"
                    :title="t('people.clearSelection')"
                    :aria-label="t('people.clearSelection')"
                    @click="faceSelection = new Set()"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>

            <p v-else class="mb-4 type-body-medium text-on-surface-variant">
                {{
                    person.name
                        ? t('people.person.facesHint', { name: person.name })
                        : t('people.person.facesHintUnnamed')
                }}
            </p>

            <div
                v-if="faces === undefined || facesLoading"
                class="flex items-center justify-center py-16 text-on-surface-variant"
            >
                <Icon
                    name="progress_activity"
                    :size="28"
                    class="animate-spin"
                />
            </div>

            <ul
                v-else
                class="grid grid-cols-4 gap-2 sm:grid-cols-[repeat(auto-fill,minmax(96px,1fr))] sm:gap-3"
                data-person-faces
            >
                <li v-for="face in faces" :key="face.id">
                    <button
                        type="button"
                        class="relative block aspect-square w-full overflow-hidden rounded-[20px] bg-surface-container-high outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :class="
                            faceSelection.has(face.id)
                                ? 'ring-[3px] ring-primary ring-inset'
                                : ''
                        "
                        :aria-pressed="faceSelection.has(face.id)"
                        :aria-label="t('people.person.face')"
                        :data-face-id="face.id"
                        @click="toggleFace(face)"
                    >
                        <img
                            :src="face.url"
                            alt=""
                            class="absolute inset-0 h-full w-full object-cover"
                            :class="
                                faceSelection.has(face.id)
                                    ? 'scale-90 rounded-2xl'
                                    : ''
                            "
                            loading="lazy"
                            decoding="async"
                            draggable="false"
                        />
                        <span
                            class="absolute start-1.5 top-1.5 flex size-[22px] items-center justify-center rounded-full border-2"
                            :class="
                                faceSelection.has(face.id)
                                    ? 'border-primary bg-primary text-on-primary'
                                    : 'border-on-media bg-media/30'
                            "
                            aria-hidden="true"
                        >
                            <Icon
                                v-if="faceSelection.has(face.id)"
                                name="check"
                                :size="14"
                            />
                        </span>
                        <span
                            v-if="face.id === person.cover_face_id"
                            class="absolute end-1.5 bottom-1.5 flex size-[22px] items-center justify-center rounded-full bg-primary text-on-primary"
                            :title="t('people.person.isCover')"
                        >
                            <Icon name="account_circle" :size="14" />
                        </span>
                    </button>
                </li>
            </ul>
        </template>
    </div>
</template>
