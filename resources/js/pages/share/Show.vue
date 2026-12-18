<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import PreviewBody from '@/components/preview/PreviewBody.vue';
import { formatBytes } from '@/composables/useFormat';
import { fileIcon, iconColor } from '@/lib/files';

/**
 * The public page of a share link. Three views share it:
 *  - a shared folder (or a folder inside it): breadcrumbs and a list or
 *    grid of its items;
 *  - a file inside a shared folder (?file=): breadcrumbs, the preview,
 *    previous / next among the files of its folder;
 *  - a shared file: its preview.
 *
 * Every item is a real link (?folder= / ?file=), so the browser's Back
 * returns from a preview to the listing it was opened from. Previous /
 * next replace the history entry for the same reason.
 *
 * The 'view' permission only hides the download buttons: the content is
 * still sent inline to be shown, so it is advisory.
 */

interface SharedItem {
    id: string;
    name: string;
    type: 'file' | 'folder';
    mime_type: string | null;
    /** Readable size from the server (the client formats size_raw). */
    size: string;
    size_raw: number | null;
    is_image: boolean;
    has_thumb: boolean;
    /** Changes with the thumbnail or the content (cache key). */
    thumb_v: string | null;
    /** Parent relative to the share: null directly below the shared item. */
    parent_id: string | null;
    /** Folder whose content is above the public ZIP cap (download refused). */
    zip_too_large?: boolean;
}

interface Breadcrumb {
    id: string | null;
    name: string;
}

interface Neighbours {
    previous: string | null;
    next: string | null;
    index: number;
    total: number;
}

type ViewMode = 'list' | 'grid';

const props = withDefaults(
    defineProps<{
        token: string;
        permission: 'view' | 'download';
        /** The shared item. */
        file: SharedItem;
        /** The folder being listed or the file being previewed. */
        current: SharedItem;
        children: SharedItem[] | null;
        /** The folder has more items than the page lists. */
        truncated?: boolean;
        listingCap?: number;
        breadcrumbs: Breadcrumb[];
        neighbours?: Neighbours | null;
        /** The previewed image has a mid-size rendition. */
        hasRendition?: boolean;
        /** The folder being shown is above the public ZIP cap. */
        zipTooLarge?: boolean;
        /** Translated explanation of the cap, set when some folder on the page is above it. */
        zipLimitMessage?: string | null;
    }>(),
    {
        truncated: false,
        listingCap: 2000,
        neighbours: null,
        hasRendition: false,
        zipTooLarge: false,
        zipLimitMessage: null,
    },
);

const { t } = useI18n();

const isFolder = computed(() => props.current.type === 'folder');
const items = computed(() => props.children ?? []);
const canDownload = computed(() => props.permission === 'download');
const zipBlocked = computed(() => isFolder.value && props.zipTooLarge);
const showCrumbs = computed(
    () => isFolder.value || props.breadcrumbs.length > 1,
);

// ── URLs ─────────────────────────────────────────────────────────────────

const base = computed(() => `/s/${encodeURIComponent(props.token)}`);

function query(params: Record<string, string | null | undefined>): string {
    const search = new URLSearchParams();

    for (const [key, value] of Object.entries(params)) {
        if (value) {
            search.set(key, value);
        }
    }

    const text = search.toString();

    return text ? `?${text}` : '';
}

const rawUrl = (id: string) => `${base.value}/raw${query({ file: id })}`;
const downloadUrl = (id: string) =>
    `${base.value}/download${query({ file: id })}`;
const folderUrl = (id: string | null) =>
    `${base.value}${query({ folder: id })}`;
const fileUrl = (id: string) => `${base.value}${query({ file: id })}`;
const itemUrl = (item: SharedItem) =>
    item.type === 'folder' ? folderUrl(item.id) : fileUrl(item.id);
const thumbUrl = (item: SharedItem) =>
    `${base.value}/thumb${query({ file: item.id, v: item.thumb_v })}`;

/** What the preview loads: the mid-size rendition of a large image when there is one. */
const previewSrc = computed(() =>
    props.hasRendition
        ? `${base.value}/thumb${query({ file: props.current.id, size: 'preview' })}`
        : rawUrl(props.current.id),
);

// ── Thumbnails ───────────────────────────────────────────────────────────

/** Thumbnails that failed to load: their items show the icon instead. */
const brokenThumbs = reactive(new Set<string>());

function showsThumb(item: SharedItem): boolean {
    return item.type === 'file' && item.has_thumb && !brokenThumbs.has(item.id);
}

// ── List / grid ──────────────────────────────────────────────────────────

const VIEW_KEY = 'cloudspace.share.view';

function storedView(): ViewMode | null {
    try {
        const value = window.localStorage.getItem(VIEW_KEY);

        return value === 'list' || value === 'grid' ? value : null;
    } catch {
        return null;
    }
}

/**
 * The visitor's own choice when they made one; otherwise a folder that is
 * mostly pictures opens as a grid.
 */
function defaultView(): ViewMode {
    const files = items.value.filter((item) => item.type === 'file');

    if (files.length === 0) {
        return 'list';
    }

    const withThumb = files.filter((item) => item.has_thumb).length;

    return withThumb * 2 >= files.length ? 'grid' : 'list';
}

const chosenView = ref<ViewMode | null>(storedView());
const view = computed<ViewMode>(() => chosenView.value ?? defaultView());

function setView(mode: ViewMode) {
    chosenView.value = mode;

    try {
        window.localStorage.setItem(VIEW_KEY, mode);
    } catch {
        // Private window or blocked storage: the choice lasts for this page.
    }
}

function sizeOf(item: SharedItem): string {
    if (item.type === 'folder') {
        return '';
    }

    return typeof item.size_raw === 'number'
        ? formatBytes(item.size_raw)
        : item.size;
}

// ── Previous / next ──────────────────────────────────────────────────────

const parentCrumb = computed<Breadcrumb | null>(() =>
    !isFolder.value && props.breadcrumbs.length > 1
        ? props.breadcrumbs[props.breadcrumbs.length - 2]
        : null,
);

function step(id: string | null | undefined) {
    if (!id) {
        return;
    }

    router.visit(fileUrl(id), { replace: true, preserveScroll: true });
}

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT', 'VIDEO', 'AUDIO'].includes(
                target.tagName,
            ))
    );
}

function onKeydown(event: KeyboardEvent) {
    if (
        isFolder.value ||
        !props.neighbours ||
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        isTyping(event.target)
    ) {
        return;
    }

    if (event.key === 'ArrowLeft' && props.neighbours.previous) {
        event.preventDefault();
        step(props.neighbours.previous);
    } else if (event.key === 'ArrowRight' && props.neighbours.next) {
        event.preventDefault();
        step(props.neighbours.next);
    }
}

onMounted(() => document.addEventListener('keydown', onKeydown));
onUnmounted(() => document.removeEventListener('keydown', onKeydown));

// Thumbnails that failed in another folder are tried again in the next one.
watch(
    () => props.current.id,
    () => brokenThumbs.clear(),
);
</script>

<template>
    <Head :title="current.name" />

    <div
        class="flex min-h-screen flex-col bg-background font-sans text-on-background antialiased"
    >
        <!-- Top bar -->
        <header
            class="flex h-16 shrink-0 items-center justify-between gap-3 border-b border-outline-variant bg-surface px-4 sm:px-6"
        >
            <Link
                :href="folderUrl(null)"
                class="flex min-w-0 items-center gap-3"
            >
                <img
                    src="/favicon.svg"
                    alt=""
                    width="36"
                    height="36"
                    class="h-9 w-9 shrink-0"
                    aria-hidden="true"
                    draggable="false"
                />
                <div class="min-w-0">
                    <div
                        class="text-[17px] leading-none font-bold text-primary"
                    >
                        Tidebox
                    </div>
                    <div
                        class="mt-0.5 truncate text-[11px] text-on-surface-variant"
                    >
                        {{ t('share.sharedWithYou') }}
                    </div>
                </div>
            </Link>
            <a
                v-if="canDownload && !zipBlocked"
                :href="downloadUrl(current.id)"
                class="flex shrink-0 items-center gap-1.5 rounded-xl bg-primary px-4 py-2 text-[13px] font-medium text-on-primary shadow-sm transition-colors hover:bg-primary-hover"
                data-action="download-current"
            >
                <Icon name="download" :size="17" />
                {{ isFolder ? t('share.downloadZip') : t('share.download') }}
            </a>
            <span
                v-else-if="canDownload"
                aria-disabled="true"
                :title="zipLimitMessage ?? t('share.zipUnavailable')"
                class="flex shrink-0 cursor-not-allowed items-center gap-1.5 rounded-xl bg-surface-container-high px-4 py-2 text-[13px] font-medium text-on-surface-variant"
            >
                <Icon name="block" :size="17" />
                {{ t('share.downloadZip') }}
            </span>
        </header>

        <main
            class="mx-auto flex w-full flex-1 flex-col p-4 sm:p-6 md:p-8"
            :class="isFolder ? 'max-w-5xl' : 'max-w-6xl'"
        >
            <!-- Breadcrumbs -->
            <nav
                v-if="showCrumbs"
                class="mb-5 flex min-w-0 flex-wrap items-center gap-1 text-[14px]"
                :aria-label="t('share.location')"
            >
                <template
                    v-for="(crumb, i) in breadcrumbs"
                    :key="crumb.id ?? 'root'"
                >
                    <Icon
                        v-if="i > 0"
                        name="chevron_right"
                        :size="16"
                        class="text-on-surface-variant/50"
                    />
                    <span
                        v-if="i === breadcrumbs.length - 1"
                        class="max-w-full truncate rounded px-1 py-0.5 font-medium text-on-surface"
                        aria-current="page"
                        >{{ crumb.name }}</span
                    >
                    <Link
                        v-else
                        :href="folderUrl(crumb.id)"
                        class="max-w-full truncate rounded px-1 py-0.5 font-medium text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary"
                        >{{ crumb.name }}</Link
                    >
                </template>
            </nav>

            <!-- ── Folder ── -->
            <template v-if="isFolder">
                <div
                    v-if="canDownload && zipBlocked && zipLimitMessage"
                    role="status"
                    class="mb-4 flex items-start gap-2 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3 text-[13px] text-on-surface-variant"
                >
                    <Icon
                        name="info"
                        :size="18"
                        class="shrink-0 text-primary"
                    />
                    <span>{{ zipLimitMessage }}</span>
                </div>

                <div
                    v-if="truncated"
                    role="status"
                    class="mb-4 flex items-start gap-2 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3 text-[13px] text-on-surface-variant"
                    data-notice="truncated"
                >
                    <Icon
                        name="info"
                        :size="18"
                        class="shrink-0 text-primary"
                    />
                    <span>
                        {{ t('share.truncated', { n: listingCap }) }}
                        <template v-if="canDownload && !zipBlocked">
                            {{ t('share.truncatedDownload') }}
                        </template>
                    </span>
                </div>

                <div
                    v-if="!items.length"
                    class="rounded-2xl border-2 border-dashed border-outline-variant p-16 text-center"
                >
                    <Icon
                        name="folder_open"
                        :size="40"
                        class="mb-2 block text-on-surface-variant"
                    />
                    <p class="text-[14px] text-on-surface-variant">
                        {{ t('share.emptyFolder') }}
                    </p>
                </div>

                <template v-else>
                    <!-- Count and view switch -->
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <p
                            class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-on-surface-variant"
                        >
                            <span>{{ t('share.items', items.length) }}</span>
                            <span
                                v-if="!canDownload"
                                class="flex items-center gap-1 text-[12px]"
                                data-notice="view-only"
                            >
                                <Icon name="visibility" :size="15" />
                                {{ t('share.viewOnlyNotice') }}
                            </span>
                        </p>
                        <div
                            class="flex items-center rounded-xl border border-outline-variant p-0.5"
                            role="group"
                        >
                            <button
                                type="button"
                                class="flex h-8 w-9 items-center justify-center rounded-lg transition-colors"
                                :class="
                                    view === 'list'
                                        ? 'bg-secondary-container text-on-secondary-container'
                                        : 'text-on-surface-variant hover:bg-surface-container'
                                "
                                :aria-pressed="view === 'list'"
                                :title="t('share.viewList')"
                                :aria-label="t('share.viewList')"
                                data-view="list"
                                @click="setView('list')"
                            >
                                <Icon name="view_list" :size="20" />
                            </button>
                            <button
                                type="button"
                                class="flex h-8 w-9 items-center justify-center rounded-lg transition-colors"
                                :class="
                                    view === 'grid'
                                        ? 'bg-secondary-container text-on-secondary-container'
                                        : 'text-on-surface-variant hover:bg-surface-container'
                                "
                                :aria-pressed="view === 'grid'"
                                :title="t('share.viewGrid')"
                                :aria-label="t('share.viewGrid')"
                                data-view="grid"
                                @click="setView('grid')"
                            >
                                <Icon name="grid_view" :size="20" />
                            </button>
                        </div>
                    </div>

                    <!-- List -->
                    <div
                        v-if="view === 'list'"
                        class="overflow-hidden rounded-xl border border-outline-variant"
                    >
                        <table class="w-full table-fixed text-[14px]">
                            <thead
                                class="border-b border-outline-variant bg-surface-container-low"
                            >
                                <tr>
                                    <th
                                        class="px-4 py-3 text-left font-medium text-on-surface-variant"
                                    >
                                        {{ t('share.name') }}
                                    </th>
                                    <th
                                        class="hidden w-32 px-4 py-3 text-left font-medium text-on-surface-variant sm:table-cell"
                                    >
                                        {{ t('share.size') }}
                                    </th>
                                    <th
                                        v-if="canDownload"
                                        class="w-14 px-2 py-3"
                                    >
                                        <span class="sr-only">{{
                                            t('share.download')
                                        }}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-outline-variant bg-surface-container-lowest"
                            >
                                <tr
                                    v-for="item in items"
                                    :key="item.id"
                                    class="group transition-colors hover:bg-surface-container-low"
                                    :data-item-id="item.id"
                                    :data-item-type="item.type"
                                >
                                    <td class="p-0">
                                        <Link
                                            :href="itemUrl(item)"
                                            class="flex min-w-0 items-center gap-3 px-4 py-2.5"
                                        >
                                            <span
                                                class="flex h-8 w-8 shrink-0 items-center justify-center overflow-hidden rounded-md"
                                            >
                                                <img
                                                    v-if="showsThumb(item)"
                                                    :src="thumbUrl(item)"
                                                    alt=""
                                                    loading="lazy"
                                                    decoding="async"
                                                    class="h-8 w-8 rounded-md object-cover"
                                                    @error="
                                                        brokenThumbs.add(
                                                            item.id,
                                                        )
                                                    "
                                                />
                                                <Icon
                                                    v-else
                                                    :name="fileIcon(item)"
                                                    :fill="
                                                        item.type === 'folder'
                                                    "
                                                    :size="22"
                                                    :class="iconColor(item)"
                                                />
                                            </span>
                                            <span class="min-w-0 flex-1">
                                                <span
                                                    class="block truncate font-medium text-on-surface"
                                                    :title="item.name"
                                                    >{{ item.name }}</span
                                                >
                                                <span
                                                    v-if="item.type === 'file'"
                                                    class="block text-[12px] text-on-surface-variant sm:hidden"
                                                    >{{ sizeOf(item) }}</span
                                                >
                                            </span>
                                        </Link>
                                    </td>
                                    <td
                                        class="hidden px-4 py-2.5 text-on-surface-variant sm:table-cell"
                                    >
                                        {{
                                            item.type === 'folder'
                                                ? '—'
                                                : sizeOf(item)
                                        }}
                                    </td>
                                    <td
                                        v-if="canDownload"
                                        class="px-2 py-2.5 text-right"
                                    >
                                        <span
                                            v-if="item.zip_too_large"
                                            aria-disabled="true"
                                            :title="
                                                zipLimitMessage ??
                                                t('share.zipUnavailable')
                                            "
                                            class="inline-flex cursor-not-allowed rounded-lg p-1.5 text-on-surface-variant/50"
                                        >
                                            <Icon
                                                name="file_download_off"
                                                :size="18"
                                            />
                                        </span>
                                        <a
                                            v-else
                                            :href="downloadUrl(item.id)"
                                            class="inline-flex rounded-lg p-1.5 text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary"
                                            :title="
                                                t('share.downloadItem', {
                                                    name: item.name,
                                                })
                                            "
                                            :aria-label="
                                                t('share.downloadItem', {
                                                    name: item.name,
                                                })
                                            "
                                            data-action="download"
                                        >
                                            <Icon name="download" :size="18" />
                                        </a>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Grid -->
                    <ul
                        v-else
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5"
                    >
                        <li
                            v-for="item in items"
                            :key="item.id"
                            class="group relative overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest transition-shadow hover:shadow-md"
                            :data-item-id="item.id"
                            :data-item-type="item.type"
                        >
                            <Link :href="itemUrl(item)" class="block">
                                <div
                                    class="flex aspect-square items-center justify-center overflow-hidden bg-surface-container-low"
                                >
                                    <img
                                        v-if="showsThumb(item)"
                                        :src="thumbUrl(item)"
                                        :alt="item.name"
                                        loading="lazy"
                                        decoding="async"
                                        class="h-full w-full object-cover transition-transform duration-200 group-hover:scale-[1.03]"
                                        data-thumb
                                        @error="brokenThumbs.add(item.id)"
                                    />
                                    <Icon
                                        v-else
                                        :name="fileIcon(item)"
                                        :fill="item.type === 'folder'"
                                        :size="48"
                                        :class="iconColor(item)"
                                    />
                                </div>
                                <div class="px-3 py-2">
                                    <p
                                        class="truncate text-[13px] font-medium text-on-surface"
                                        :title="item.name"
                                    >
                                        {{ item.name }}
                                    </p>
                                    <p
                                        class="truncate text-[12px] text-on-surface-variant"
                                    >
                                        {{
                                            item.type === 'folder'
                                                ? t('share.folder')
                                                : sizeOf(item)
                                        }}
                                    </p>
                                </div>
                            </Link>
                            <a
                                v-if="canDownload && !item.zip_too_large"
                                :href="downloadUrl(item.id)"
                                class="absolute top-2 right-2 flex h-8 w-8 items-center justify-center rounded-full bg-surface/90 text-on-surface-variant shadow-sm transition-opacity hover:text-primary focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100"
                                :title="
                                    t('share.downloadItem', { name: item.name })
                                "
                                :aria-label="
                                    t('share.downloadItem', { name: item.name })
                                "
                                data-action="download"
                            >
                                <Icon name="download" :size="18" />
                            </a>
                        </li>
                    </ul>
                </template>
            </template>

            <!-- ── File ── -->
            <div
                v-else
                class="flex flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-sm"
            >
                <!-- File header -->
                <div
                    class="flex items-center gap-3 border-b border-outline-variant bg-surface px-4 py-3 sm:px-6"
                >
                    <Icon
                        :name="fileIcon(current)"
                        :size="26"
                        :class="iconColor(current)"
                        class="shrink-0"
                    />
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate text-[15px] font-semibold text-on-surface"
                            :title="current.name"
                        >
                            {{ current.name }}
                        </p>
                        <p class="text-[12px] text-on-surface-variant">
                            {{ sizeOf(current) }}
                            <template v-if="neighbours && neighbours.total > 1">
                                ·
                                {{
                                    t('share.position', {
                                        index: neighbours.index + 1,
                                        total: neighbours.total,
                                    })
                                }}
                            </template>
                        </p>
                    </div>
                    <a
                        v-if="hasRendition"
                        :href="rawUrl(current.id)"
                        target="_blank"
                        rel="noopener"
                        class="hidden items-center gap-1.5 rounded-lg px-2 py-1 text-[13px] font-medium text-primary hover:bg-surface-container-low sm:flex"
                        data-action="open-original"
                    >
                        <Icon name="open_in_new" :size="15" />
                        {{ t('share.openOriginal') }}
                    </a>
                    <div
                        v-if="neighbours && neighbours.total > 1"
                        class="flex shrink-0 items-center gap-1"
                    >
                        <button
                            type="button"
                            class="flex h-9 w-9 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container disabled:opacity-40 disabled:hover:bg-transparent"
                            :disabled="!neighbours.previous"
                            :title="t('share.previous')"
                            :aria-label="t('share.previous')"
                            data-action="previous"
                            @click="step(neighbours.previous)"
                        >
                            <Icon name="chevron_left" :size="22" />
                        </button>
                        <button
                            type="button"
                            class="flex h-9 w-9 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container disabled:opacity-40 disabled:hover:bg-transparent"
                            :disabled="!neighbours.next"
                            :title="t('share.next')"
                            :aria-label="t('share.next')"
                            data-action="next"
                            @click="step(neighbours.next)"
                        >
                            <Icon name="chevron_right" :size="22" />
                        </button>
                    </div>
                </div>

                <!-- Preview: the editor limit never applies here, so the
                     default TEXT_MAX of PreviewBody is kept. -->
                <div class="h-[calc(100dvh-16rem)] min-h-[320px]">
                    <PreviewBody
                        :key="current.id"
                        :name="current.name"
                        :mime="current.mime_type"
                        :size="current.size_raw"
                        :src="previewSrc"
                        :editable="false"
                        :download-url="
                            canDownload ? downloadUrl(current.id) : null
                        "
                    />
                </div>

                <!-- Footer -->
                <div
                    class="flex flex-wrap items-center justify-center gap-3 border-t border-outline-variant bg-surface px-4 py-3 sm:px-6"
                >
                    <Link
                        v-if="parentCrumb"
                        :href="folderUrl(parentCrumb.id)"
                        class="flex items-center gap-1.5 rounded-xl px-3 py-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-primary"
                        data-action="back-to-folder"
                    >
                        <Icon name="arrow_back" :size="17" />
                        <span class="max-w-[16rem] truncate">{{
                            t('share.backToFolder', { name: parentCrumb.name })
                        }}</span>
                    </Link>
                    <a
                        v-if="canDownload"
                        :href="downloadUrl(current.id)"
                        class="flex items-center gap-2 rounded-xl bg-primary px-6 py-2.5 text-[14px] font-medium text-on-primary shadow-sm transition-colors hover:bg-primary-hover"
                        data-action="download"
                    >
                        <Icon name="download" :size="18" />
                        {{ t('share.downloadFile') }}
                    </a>
                    <span
                        v-else
                        class="flex items-center gap-1.5 text-[12px] text-on-surface-variant"
                        data-notice="view-only"
                    >
                        <Icon name="visibility" :size="15" />
                        {{ t('share.viewOnlyNotice') }}
                    </span>
                </div>
            </div>
        </main>

        <footer class="flex items-center justify-center pb-6">
            <Link
                href="/"
                class="flex items-center gap-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:text-primary"
            >
                <img
                    src="/favicon.svg"
                    alt=""
                    width="24"
                    height="24"
                    class="h-6 w-6 shrink-0"
                    aria-hidden="true"
                    draggable="false"
                />
                {{ t('share.poweredBy') }}
            </Link>
        </footer>
    </div>
</template>
