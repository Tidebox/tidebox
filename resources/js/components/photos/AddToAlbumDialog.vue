<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import {
    ALBUM_NAME_MAX,
    addToAlbum,
    albumErrorKey,
    albumHref,
    cleanAlbumName,
    createAlbum,
    fetchAlbums,
} from '@/components/photos/albums';
import type { AddResult, AlbumSummary } from '@/components/photos/albums';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * "Add to album": pick one of the owner's albums, or name a new one, and
 * the given photos and videos are added to it. Used by the gallery (bulk
 * bar and lightbox) and by the files page (action "Add to album"). The
 * files stay where they are; anything that is not a photo or video of the
 * owner outside the trash is skipped by the server and reported.
 *
 * A modal of its own (above the lightbox): Escape closes it, and no key
 * pressed inside reaches the page or the lightbox behind it.
 */
const props = defineProps<{
    ids: string[];
    /** Album the items are already in (the album page): not offered. */
    excludeAlbumId?: string | null;
}>();

const emit = defineEmits<{
    close: [];
    done: [result: AddResult];
}>();

const { t } = useI18n();

const albums = ref<AlbumSummary[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const busy = ref(false);

const creating = ref(false);
const newName = ref('');
const filter = ref('');

const root = useTemplateRef<HTMLElement>('root');
const nameField = useTemplateRef<{ $el: HTMLInputElement }>('nameField');

let returnFocus: HTMLElement | null = null;

const count = computed(() => new Set(props.ids).size);

/** A search field once the list gets long. */
const FILTER_FROM = 8;

const shown = computed(() => {
    const list = albums.value.filter(
        (album) => album.id !== props.excludeAlbumId,
    );
    const words = filter.value.trim().toLocaleLowerCase();

    if (!words) {
        return list;
    }

    return list.filter((album) =>
        album.name.toLocaleLowerCase().includes(words),
    );
});

const nameValid = computed(() => {
    const name = cleanAlbumName(newName.value);

    return name.length > 0 && name.length <= ALBUM_NAME_MAX;
});

async function load(): Promise<void> {
    loading.value = true;
    loadError.value = null;

    try {
        albums.value = await fetchAlbums();

        // Nothing to pick from yet: go straight to naming a new album.
        if (albums.value.length === 0) {
            startCreating();
        }
    } catch (error) {
        loadError.value = albumErrorKey(error);
    } finally {
        loading.value = false;
    }
}

function startCreating(): void {
    creating.value = true;
    void nextTick(() => nameField.value?.$el.focus());
}

function stopCreating(): void {
    creating.value = false;
    newName.value = '';
    void nextTick(() => root.value?.focus({ preventScroll: true }));
}

function report(result: AddResult): void {
    const name = result.album.name;
    const description =
        result.ignored > 0
            ? t('albums.add.ignored', result.ignored)
            : undefined;
    const open = {
        label: t('albums.open'),
        onClick: () => router.visit(albumHref(result.album.id)),
    };

    if (result.added > 0) {
        toast.success(t('albums.add.added', { name }, result.added), {
            description,
            action: open,
        });
    } else if (result.already > 0) {
        toast.info(t('albums.add.already', { name }, result.already), {
            description,
            action: open,
        });
    } else if (result.ignored > 0) {
        toast.warning(t('albums.add.nothing'), { description });
    } else {
        toast.success(t('albums.created', { name }), { action: open });
    }
}

async function addTo(album: AlbumSummary): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        const result = await addToAlbum(album.id, props.ids);

        report(result);
        emit('done', result);
        emit('close');
    } catch (error) {
        toast.error(t(albumErrorKey(error)));

        // The album was deleted meanwhile: show the list as it is now.
        if (albumErrorKey(error) === 'albums.errors.not_found') {
            void load();
        }
    } finally {
        busy.value = false;
    }
}

async function create(): Promise<void> {
    const name = cleanAlbumName(newName.value);

    if (busy.value || !nameValid.value) {
        return;
    }

    busy.value = true;

    try {
        const result = await createAlbum(name, props.ids);

        report(result);
        emit('done', result);
        emit('close');
    } catch (error) {
        toast.error(t(albumErrorKey(error)));
    } finally {
        busy.value = false;
    }
}

function onKeydown(event: KeyboardEvent): void {
    // Keys typed here are for the dialog only: not for the lightbox or
    // the shortcuts of the page behind it.
    event.stopPropagation();

    if (event.key !== 'Escape') {
        return;
    }

    event.preventDefault();

    if (creating.value && albums.value.length > 0 && !busy.value) {
        stopCreating();

        return;
    }

    if (!busy.value) {
        emit('close');
    }
}

function close(): void {
    if (!busy.value) {
        emit('close');
    }
}

onMounted(() => {
    returnFocus =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    void nextTick(() => root.value?.focus({ preventScroll: true }));
    void load();
});

onBeforeUnmount(() => {
    if (returnFocus?.isConnected) {
        returnFocus.focus({ preventScroll: true });
    }
});
</script>

<template>
    <Teleport to="body">
        <div
            class="fixed inset-0 z-210 flex animate-in items-end justify-center bg-scrim-modal fade-in-0 sm:items-center sm:p-4"
            data-add-to-album
            @click.self="close"
        >
            <div
                ref="root"
                :class="{
                    'h-[85dvh] sm:h-[min(38rem,100%)]':
                        !loading && albums.length >= FILTER_FROM,
                }"
                class="flex max-h-[85dvh] w-full animate-in flex-col rounded-t-dialog bg-surface-container-high text-on-surface shadow-elevation-3 duration-(--cs-duration-medium2) ease-spatial-fast outline-none slide-in-from-bottom-8 sm:max-h-[min(38rem,100%)] sm:max-w-[28rem] sm:rounded-dialog sm:fade-in-0 sm:slide-in-from-bottom-0 sm:zoom-in-90"
                role="dialog"
                aria-modal="true"
                :aria-label="t('albums.add.title')"
                tabindex="-1"
                @keydown="onKeydown"
            >
                <!-- Drag handle on the phone sheet -->
                <span
                    class="mx-auto mt-3 h-1 w-8 shrink-0 rounded-full bg-on-surface-variant/40 sm:hidden"
                    aria-hidden="true"
                ></span>

                <!-- Header -->
                <div
                    class="flex shrink-0 items-center gap-3 px-4 pt-4 pb-3 sm:px-6 sm:pt-6"
                >
                    <span
                        class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="add_photo_alternate" :size="22" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h2
                            class="truncate type-headline-small text-on-surface"
                        >
                            {{ t('albums.add.title') }}
                        </h2>
                        <p
                            class="truncate type-body-medium text-on-surface-variant"
                        >
                            {{ t('albums.add.subtitle', count) }}
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        :title="t('albums.cancel')"
                        :aria-label="t('albums.cancel')"
                        :disabled="busy"
                        @click="close"
                    >
                        <Icon name="close" :size="22" />
                    </Button>
                </div>

                <!-- Filter -->
                <div
                    v-if="!loading && albums.length >= FILTER_FROM"
                    class="shrink-0 px-4 pb-3 sm:px-6"
                >
                    <div class="relative">
                        <Icon
                            name="search"
                            :size="20"
                            class="pointer-events-none absolute top-1/2 left-4 -translate-y-1/2 text-on-surface-variant"
                        />
                        <input
                            v-model="filter"
                            type="search"
                            class="h-12 w-full rounded-full bg-surface-container-highest ps-12 pe-4 type-body-large text-on-surface outline-none placeholder:text-on-surface-variant focus-visible:ring-2 focus-visible:ring-primary"
                            :placeholder="t('albums.filter')"
                            :aria-label="t('albums.filter')"
                            data-album-filter
                        />
                    </div>
                </div>

                <div
                    class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-5 sm:px-6 sm:pb-6"
                >
                    <!-- New album -->
                    <form
                        v-if="creating"
                        class="mb-3 grid gap-3 rounded-3xl bg-surface-container-low p-4"
                        data-album-new-form
                        @submit.prevent="create"
                    >
                        <Label for="add-album-name">{{
                            t('albums.newAlbum')
                        }}</Label>
                        <Input
                            id="add-album-name"
                            ref="nameField"
                            v-model="newName"
                            type="text"
                            :maxlength="ALBUM_NAME_MAX"
                            :placeholder="t('albums.namePlaceholder')"
                            :disabled="busy"
                            autocomplete="off"
                            data-album-name
                        />
                        <div class="flex flex-wrap justify-end gap-2">
                            <Button
                                v-if="albums.length > 0"
                                type="button"
                                variant="text"
                                :disabled="busy"
                                @click="stopCreating"
                            >
                                {{ t('albums.cancel') }}
                            </Button>
                            <Button
                                type="submit"
                                :disabled="busy || !nameValid"
                            >
                                <Icon
                                    :name="busy ? 'progress_activity' : 'add'"
                                    :size="18"
                                    :class="{ 'animate-spin': busy }"
                                />
                                {{ t('albums.create') }}
                            </Button>
                        </div>
                    </form>

                    <!-- Loading, error, empty -->
                    <div
                        v-if="loading"
                        class="flex items-center justify-center gap-2 py-10 type-body-medium text-on-surface-variant"
                        role="status"
                    >
                        <Icon
                            name="progress_activity"
                            :size="20"
                            class="animate-spin"
                        />
                        {{ t('albums.loading') }}
                    </div>
                    <div
                        v-else-if="loadError"
                        class="flex flex-col items-center gap-3 py-8 text-center"
                    >
                        <Icon name="error" :size="28" class="text-error" />
                        <p class="type-body-medium text-error">
                            {{ t(loadError) }}
                        </p>
                        <Button variant="tonal" @click="load">
                            <Icon name="refresh" :size="18" />
                            {{ t('albums.retry') }}
                        </Button>
                    </div>

                    <!-- Albums, "New album" first -->
                    <ul
                        v-else
                        class="overflow-hidden rounded-3xl bg-surface-container-low p-1.5"
                        data-album-list
                    >
                        <li v-if="!creating">
                            <button
                                type="button"
                                class="state-layer flex w-full items-center gap-4 rounded-2xl p-2 text-left focus-ring disabled:opacity-50"
                                :disabled="busy"
                                data-album-new
                                @click="startCreating"
                            >
                                <span
                                    class="flex size-14 shrink-0 items-center justify-center rounded-xl border-2 border-dashed border-outline text-primary"
                                >
                                    <Icon name="add" :size="26" />
                                </span>
                                <span class="type-title-medium text-primary">{{
                                    t('albums.newAlbum')
                                }}</span>
                            </button>
                        </li>
                        <li
                            v-if="!shown.length && (filter.trim() || !creating)"
                            class="px-4 py-6 text-center type-body-medium text-on-surface-variant"
                        >
                            {{
                                filter.trim()
                                    ? t('albums.noMatch')
                                    : t('albums.add.noAlbums')
                            }}
                        </li>
                        <li v-for="album in shown" :key="album.id">
                            <button
                                type="button"
                                class="state-layer flex w-full items-center gap-4 rounded-2xl p-2 text-left focus-ring disabled:opacity-50"
                                :disabled="busy"
                                :data-album-id="album.id"
                                @click="addTo(album)"
                            >
                                <span
                                    class="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-surface-container-highest text-on-surface-variant"
                                >
                                    <img
                                        v-if="album.cover?.thumb_url"
                                        :src="album.cover.thumb_url"
                                        alt=""
                                        class="size-full object-cover"
                                        loading="lazy"
                                        draggable="false"
                                    />
                                    <Icon
                                        v-else
                                        name="photo_album"
                                        :size="24"
                                    />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block truncate type-title-medium text-on-surface"
                                        >{{ album.name }}</span
                                    >
                                    <span
                                        class="block truncate type-body-medium text-on-surface-variant"
                                        >{{
                                            t('albums.count', album.count)
                                        }}</span
                                    >
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </Teleport>
</template>
