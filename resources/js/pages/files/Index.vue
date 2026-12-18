<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, onMounted, onUnmounted, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import BulkActionBar from '@/components/files/BulkActionBar.vue';
import { createFileContext } from '@/components/files/context';
import FileBreadcrumbs from '@/components/files/FileBreadcrumbs.vue';
import FileContextMenu from '@/components/files/FileContextMenu.vue';
import FileEmptyState from '@/components/files/FileEmptyState.vue';
import FileGrid from '@/components/files/FileGrid.vue';
import FileList from '@/components/files/FileList.vue';
import FileOverlayHost from '@/components/files/FileOverlayHost.vue';
import FileToolbar from '@/components/files/FileToolbar.vue';
import FolderDialog from '@/components/files/FolderDialog.vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { useFileDropUpload } from '@/composables/useFileDropUpload';
import { useFileKeyboard } from '@/composables/useFileKeyboard';
import { useFilePrefs } from '@/composables/useFilePrefs';
import { createFileUi, provideFileUi } from '@/composables/useFileUi';
import { createRenderWindow } from '@/composables/useRenderWindow';
import { useUpload } from '@/composables/useUpload';
import {
    bannerExtensions,
    fileActions,
    fileBehaviors,
    footerExtensions,
    overlayComponent,
    panelExtension,
} from '@/files/registry';
import { useContextMenuProvider } from '@/lib/appContextMenu';
import { sortItems } from '@/lib/files';
import type {
    Breadcrumb,
    FileItem,
    FileView,
    FolderRef,
    ItemsMeta,
} from '@/lib/files';
import { NEW_FOLDER_EVENT } from '@/shell/events';

/**
 * The file listing: a folder ('files'), the starred items, the search
 * results or what other accounts shared with the user ('shared'). Only a
 * folder listing takes uploads and new folders, and a folder someone
 * shared only with "Can view" does not (files.canWrite).
 *
 * This page only wires things together. Markup lives in components/files,
 * and features are added as files under resources/js/files (actions,
 * overlays, toolbar, banners, footers, panels, behaviors): see
 * files/registry.ts.
 */
const props = defineProps<{
    folder: FolderRef | null;
    items: FileItem[];
    /** Set when the server cut the listing (see files/banners/TruncationBanner). */
    itemsMeta?: ItemsMeta | null;
    breadcrumbs: Breadcrumb[];
    view?: FileView;
    query?: string;
}>();

const { t, locale } = useI18n();
const view = computed<FileView>(() => props.view ?? 'files');

// ── Order ───────────────────────────────────────────────────────────────────
// The folder and the starred items are sorted here, in the browser, by the
// column chosen in the list header or the toolbar menu. Search results keep
// the order the server ranked them in. Everything below (rendering,
// selection ranges, previous / next in the preview) uses this one array.
const prefs = useFilePrefs();
const sortedItems = computed<FileItem[]>(() =>
    view.value === 'search'
        ? props.items
        : sortItems(
              props.items,
              prefs.sort.value,
              prefs.dir.value,
              locale.value,
          ),
);

// ── Overlays and side panel ─────────────────────────────────────────────────
const ui = createFileUi({
    canPreview: (id) =>
        props.items.some((item) => item.id === id && item.type === 'file'),
    isKnown: (name) => overlayComponent(name) !== null,
});

provideFileUi(ui);

// ── Upload ──────────────────────────────────────────────────────────────────
// Everything goes through the application's upload queue: its panel (in
// AppLayout) shows the progress and refreshes this listing as files land.
const uploads = useUpload();

/** Something is still waiting or going up into the folder on screen. */
const uploading = computed(() => uploads.activeIn(props.folder?.id ?? null));

/** Uploads into the folder shown now. */
function uploadFiles(list: File[]) {
    uploads.enqueue(list, props.folder?.id ?? null);
}

// ── Shared state for the components and the extension files ────────────────
const files = createFileContext({
    items: () => sortedItems.value,
    view: () => view.value,
    folder: () => props.folder,
    query: () => props.query ?? '',
    ui,
    actions: fileActions,
    upload: uploadFiles,
    uploading,
});

// A new order keeps what is selected, but "from here to there" of a
// Shift-click no longer means the same items: the next range starts afresh.
watch([prefs.sort, prefs.dir], () => files.selection.resetAnchor());

// Long listings are rendered a part at a time (see useRenderWindow); the
// components take the rendered part from this window.
const renderWindow = createRenderWindow<FileItem>({
    items: () => files.items.value,
    resetKey: () =>
        [view.value, props.folder?.id ?? '', props.query ?? ''].join('|'),
});

fileBehaviors.forEach((install) => install(files));

// "+ New > New folder" in the sidebar (only offered on a folder listing).
useEventListener(window, NEW_FOLDER_EVENT, () => {
    if (files.canWrite.value) {
        files.newFolderOpen.value = true;
    }
});

// Right click on the page around the items (the items open their own menu):
// what "+ New" offers, then selection and the details panel.
useContextMenuProvider((target) => {
    if (
        !target.closest('[data-files-view]') ||
        target.closest('a, input, textarea, [contenteditable]')
    ) {
        return null;
    }

    const uploadInput = document.querySelector<HTMLInputElement>(
        '[data-upload-input]',
    );
    const create =
        uploadInput && files.canWrite.value
            ? [
                  {
                      key: 'new-folder',
                      icon: 'create_new_folder',
                      label: t('contextMenu.newFolder'),
                      run: () => (files.newFolderOpen.value = true),
                  },
                  {
                      key: 'upload',
                      icon: 'upload_file',
                      label: t('contextMenu.upload'),
                      run: () => uploadInput.click(),
                  },
              ]
            : [];
    const page = [
        ...(files.items.value.length
            ? [
                  {
                      key: 'select-all',
                      icon: 'select_all',
                      label: t('contextMenu.selectAll'),
                      hint: 'Ctrl A',
                      run: () => files.selectAll(),
                  },
              ]
            : []),
        {
            key: 'details',
            icon: 'info',
            label: t('contextMenu.details'),
            run: () => ui.togglePanel('details'),
        },
    ];

    return [create, page];
});

const drop = useFileDropUpload({
    enabled: () => files.canWrite.value && !ui.hasOverlay.value,
    target: () => props.folder?.id ?? null,
    onDrop: (dropped, target) => {
        if (dropped.unreadable > 0) {
            toast.warning(t('upload.dropUnreadable', dropped.unreadable));
        }

        uploads.enqueue(dropped.entries, target, {
            emptyFolders: dropped.emptyFolders,
        });
    },
});

const banners = computed(() => bannerExtensions(view.value));
const footers = computed(() => footerExtensions(view.value));
const panel = computed(() => panelExtension(ui.panel.value, view.value));

const title = computed(() => {
    if (view.value === 'starred') {
        return t('files.starredTitle');
    }

    if (view.value === 'shared') {
        return t('sharedWithMe.title');
    }

    if (view.value === 'search') {
        // Without a query (filters or sort only) the server names the
        // listing in its root breadcrumb: "Recent", "Filtered files"...
        const root = props.breadcrumbs[0];

        if (!props.query && root?.key) {
            return t(root.key, root.params ?? {});
        }

        return t('files.resultsFor', { q: props.query ?? '' });
    }

    return props.folder?.name ?? t('files.title');
});

// ── Keyboard ────────────────────────────────────────────────────────────────
// Arrows, Space, Enter, Delete, F2, Ctrl+A, Escape and "?" (the list of
// shortcuts): see useFileKeyboard.
useFileKeyboard({ files, ui, renderWindow });

onMounted(() => {
    ui.start();
});

onUnmounted(() => {
    ui.dispose();
});
</script>

<template>
    <Head :title="title" />

    <!-- overflow-x clip: the side panel slides in from the right without a
         passing horizontal scrollbar (clip, unlike hidden, keeps sticky). -->
    <div class="flex min-h-full overflow-x-clip" :data-files-view="view">
        <div class="flex min-w-0 flex-1 flex-col p-4 sm:p-6 md:p-8">
            <!-- Header -->
            <!-- Header: where you are, then the toolbar on its own row so
                 the controls never wrap in among the breadcrumbs. -->
            <div class="mb-6 flex flex-col gap-4">
                <FileBreadcrumbs :breadcrumbs="breadcrumbs" />
                <FileToolbar />
            </div>

            <!-- Notices above the listing (files/banners) -->
            <component
                :is="banner.component"
                v-for="banner in banners"
                :key="banner.name"
            />

            <FolderDialog />

            <FileEmptyState v-if="!items.length && !uploading" />
            <FileGrid v-else-if="files.viewMode.value === 'grid'" />
            <FileList v-else />

            <!-- Content below the listing (files/footers) -->
            <component
                :is="footer.component"
                v-for="footer in footers"
                :key="footer.name"
            />

            <!-- Floating selection actions, last so they stick to the bottom -->
            <BulkActionBar />
        </div>

        <!-- Side panel (files/panels): a floating card beside the listing
             from lg up, a full-screen sheet below. -->
        <aside
            v-if="panel"
            class="fixed inset-0 z-40 flex animate-sheet-in flex-col overflow-y-auto bg-surface lg:sticky lg:top-4 lg:z-auto lg:my-4 lg:me-4 lg:h-[calc(100dvh-6rem-env(safe-area-inset-top))] lg:w-[22rem] lg:shrink-0 lg:animate-panel-in lg:self-start lg:overflow-hidden lg:rounded-3xl lg:bg-surface-container-low"
            :aria-label="panel.titleKey ? t(panel.titleKey) : undefined"
            :data-files-panel="panel.name"
        >
            <div
                class="flex shrink-0 items-center gap-2 ps-4 pe-2 pt-2 lg:hidden"
            >
                <p
                    class="min-w-0 flex-1 truncate type-title-medium text-on-surface"
                >
                    {{ panel.titleKey ? t(panel.titleKey) : '' }}
                </p>
                <Button
                    variant="ghost"
                    size="icon"
                    :title="t('common.close')"
                    :aria-label="t('common.close')"
                    data-action="close-panel"
                    @click="ui.closePanel()"
                >
                    <Icon name="close" :size="20" />
                </Button>
            </div>
            <component :is="panel.component" @close="ui.closePanel()" />
        </aside>
    </div>

    <!-- "Drop to upload": only in the folder listing, files and folders -->
    <div
        v-if="drop.active.value"
        class="pointer-events-none fixed inset-0 z-30 flex items-center justify-center bg-primary/10 backdrop-blur-sm"
        data-drop-overlay
    >
        <div
            class="rounded-2xl border-2 border-dashed border-primary bg-surface-container-lowest px-12 py-8 text-center shadow-xl"
        >
            <Icon
                name="cloud_upload"
                fill
                :size="48"
                class="mb-2 block text-primary"
            />
            <p class="text-[18px] font-semibold text-on-surface">
                {{ t('files.dropToUpload') }}
            </p>
        </div>
    </div>

    <FileContextMenu />
    <FileOverlayHost />
</template>
