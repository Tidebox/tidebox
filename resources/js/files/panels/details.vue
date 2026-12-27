<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    titleKey: 'details.title',
};
</script>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { useCopyText } from '@/composables/useCopyText';
import {
    WIDE_QUERY,
    detailsSignature,
    markImplicitSelection,
    rememberDetailsPanel,
    takeImplicitSelection,
    useFileDetails,
    useSelectionSummary,
} from '@/composables/useFileDetails';
import type {
    DetailsShare,
    DetailsTarget,
    FileDetails,
} from '@/composables/useFileDetails';
import { useFileUi } from '@/composables/useFileUi';
import {
    formatBytes,
    formatDate,
    formatDateTime,
    formatNumber,
    formatRelative,
} from '@/composables/useFormat';
import { REVEAL_PARAM } from '@/files/actions/location';
import { fileKindLabel } from '@/lib/fileKindLabel';
import type { FileItem } from '@/lib/files';
import { fileIcon, folderUrl, iconColor } from '@/lib/files';
import { folderTintClass } from '@/lib/folderAppearance';
import { personInitial } from '@/lib/shares';

/**
 * ui.togglePanel('details'): what an item is, where it lives, how big it
 * is, its checksum, its public links and its versions, next to the
 * listing (a 320 px column from lg up, a full-screen sheet below).
 *
 * It follows the selection: one selected item shows that item, several
 * show their number and total size, none shows the folder on screen (or a
 * hint at the root and in the starred and search listings).
 *
 * On a phone the sheet registers itself as the overlay 'details-sheet'
 * (files/overlays/details-sheet.vue), which gives it a history entry, so
 * Back and Escape close it. On a wide screen Escape closes it when nothing
 * is selected, and it reopens by itself in the next folder.
 */
defineEmits<{
    close: [];
}>();

const PANEL = 'details';
const SHEET = 'details-sheet';
/** Selected items listed by name in the multiple-selection view. */
const NAMES_SHOWN = 8;

const { t } = useI18n();
const files = useFileContext();
const ui = useFileUi();
const { copyText, copiedKey, failedKey } = useCopyText();

// ── Wide column or phone sheet ──────────────────────────────────────────────
const media =
    typeof window !== 'undefined' && typeof window.matchMedia === 'function'
        ? window.matchMedia(WIDE_QUERY)
        : null;
const wide = ref(media?.matches ?? true);

function onMediaChange(event: MediaQueryListEvent) {
    wide.value = event.matches;
}

function hasSheetEntry(): boolean {
    return ui.overlays.value.some((entry) => entry.name === SHEET);
}

function openSheetEntry(): void {
    if (!hasSheetEntry()) {
        ui.open(SHEET, {});
    }
}

/** Removes the history entry of the sheet, if it is the top layer. */
function closeSheetEntry(): void {
    if (ui.top.value?.name === SHEET) {
        void ui.close({ force: true });
    }
}

watch(
    wide,
    (isWide) => {
        if (isWide) {
            closeSheetEntry();
            rememberDetailsPanel(true);
        } else {
            openSheetEntry();
        }
    },
    { immediate: true },
);

// Closed by the owner (button, Escape, Back, toolbar toggle). Synchronous:
// the panel is unmounted in the same update and a queued watcher would
// never run.
watch(
    () => ui.panel.value,
    (name) => {
        if (name === PANEL) {
            return;
        }

        if (wide.value) {
            rememberDetailsPanel(false);
        }

        closeSheetEntry();

        const implicit = takeImplicitSelection();
        const selected = files.selection.selected.value;

        if (implicit && selected.size === 1 && selected.has(implicit)) {
            files.selection.clear();
        }
    },
    { flush: 'sync' },
);

// A selection the owner changed is no longer the one "Details" made.
watch(
    () => files.selection.selected.value,
    (selected) => {
        const implicit = takeImplicitSelection();

        if (implicit && selected.size === 1 && selected.has(implicit)) {
            markImplicitSelection(implicit);
        }
    },
);

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

// Wide screens: Escape closes the column once nothing else would react to
// it (menu, dialog, rename, selection). On a phone the sheet entry is an
// overlay, which the page already closes with Escape.
function onKeydown(event: KeyboardEvent) {
    if (
        event.key !== 'Escape' ||
        event.defaultPrevented ||
        !wide.value ||
        ui.hasOverlay.value ||
        files.contextMenu.value ||
        files.renamingId.value ||
        files.selection.selected.value.size > 0 ||
        isTyping(event.target) ||
        (event.target instanceof Element &&
            event.target.closest('[role="menu"]') !== null)
    ) {
        return;
    }

    event.preventDefault();
    ui.closePanel();
}

onMounted(() => {
    media?.addEventListener('change', onMediaChange);
    // Capture: decided before the page's own handler clears the selection.
    window.addEventListener('keydown', onKeydown, true);
});

onUnmounted(() => {
    media?.removeEventListener('change', onMediaChange);
    window.removeEventListener('keydown', onKeydown, true);
});

// ── What is shown ───────────────────────────────────────────────────────────
type Mode = 'item' | 'folder' | 'multi' | 'none';

const selected = computed(() => files.selectedItems.value);

const mode = computed<Mode>(() => {
    if (selected.value.length > 1) {
        return 'multi';
    }

    if (selected.value.length === 1) {
        return 'item';
    }

    return files.isFilesView.value && files.folder.value ? 'folder' : 'none';
});

/** The listing row of the shown item, for an instant header. */
const listed = computed<FileItem | null>(() =>
    mode.value === 'item' ? (selected.value[0] ?? null) : null,
);

const target = computed<DetailsTarget | null>(() => {
    if (mode.value === 'item' && listed.value) {
        return {
            id: listed.value.id,
            signature: detailsSignature(listed.value),
        };
    }

    if (mode.value === 'folder' && files.folder.value) {
        return {
            id: files.folder.value.id,
            signature: files.folder.value.name,
        };
    }

    return null;
});

const { details, state, error, refreshing, reload } = useFileDetails(
    () => target.value,
    ui,
);

const multi = useSelectionSummary(() =>
    mode.value === 'multi' ? selected.value : [],
);

/** The answer, only when it belongs to what is asked now. */
const shown = computed<FileDetails | null>(() =>
    details.value && details.value.id === target.value?.id
        ? details.value
        : null,
);

const isFolder = computed(
    () =>
        (shown.value?.type ?? listed.value?.type) === 'folder' ||
        mode.value === 'folder',
);

/** Header data: the answer when there is one, else the listing row. */
const header = computed(() => {
    const source = shown.value ?? listed.value;

    if (source) {
        return {
            name: source.name,
            type: source.type,
            mime_type: source.mime_type,
            is_image: source.is_image,
            thumb_url: source.thumb_url,
        };
    }

    if (mode.value === 'folder' && files.folder.value) {
        return {
            name: files.folder.value.name,
            type: 'folder' as const,
            mime_type: null,
            is_image: false,
            thumb_url: null,
        };
    }

    return null;
});

const thumbFailed = ref(false);

watch(
    () => header.value?.thumb_url,
    () => {
        thumbFailed.value = false;
    },
);

const thumb = computed(() =>
    thumbFailed.value ? null : (header.value?.thumb_url ?? null),
);

// ── Formatting ──────────────────────────────────────────────────────────────
function kindLabel(source: {
    name: string;
    type: 'file' | 'folder';
    mime_type: string | null;
    is_image: boolean;
}): string {
    return fileKindLabel(t, source);
}

function exactBytes(bytes: number): string {
    return t('details.bytesExact', { n: formatNumber(bytes) }, bytes);
}

function contentsLabel(stats: {
    files: number;
    folders: number;
    bytes: number;
}): string {
    if (stats.files === 0 && stats.folders === 0) {
        return t('details.emptyFolder');
    }

    return t('details.contents', {
        files: t('details.countFiles', { n: stats.files }, stats.files),
        folders: t('details.countFolders', { n: stats.folders }, stats.folders),
        size: formatBytes(stats.bytes),
    });
}

function dateLine(value: string | null): string {
    return value ? formatDateTime(value) : '';
}

function relativeLine(value: string | null): string {
    return value ? formatRelative(value) : '';
}

/** Root first, each step revealing the next one in its folder. */
const crumbs = computed(() => {
    const data = shown.value;

    if (!data) {
        return [];
    }

    // Someone else's item: the path starts at the folder they shared.
    const sharedRoot = !!data.shared;
    const steps = [
        {
            id: null as string | null,
            name: sharedRoot ? t('sharedWithMe.title') : t('files.myFiles'),
        },
        ...data.path.map((step) => ({
            id: step.id as string | null,
            name: step.name,
        })),
    ];

    return steps.map((step, index) => {
        const next = data.path[index]?.id ?? data.id;
        const params = new URLSearchParams({ [REVEAL_PARAM]: next });

        return {
            key: step.id ?? 'root',
            name: step.name,
            href:
                sharedRoot && step.id === null
                    ? '/shared'
                    : `${folderUrl(step.id)}?${params.toString()}`,
        };
    });
});

function shareState(share: DetailsShare): string {
    if (share.is_expired) {
        return t('details.shares.expired');
    }

    return share.expires_at
        ? t('details.shares.expires', { date: formatDate(share.expires_at) })
        : t('details.shares.never');
}

// ── Multiple selection ──────────────────────────────────────────────────────
const selectedFiles = computed(
    () => selected.value.filter((item) => item.type === 'file').length,
);
const selectedFolders = computed(
    () => selected.value.length - selectedFiles.value,
);
const namesShown = computed(() => selected.value.slice(0, NAMES_SHOWN));

/** "2 files, 1 folder"; a kind that is not selected is left out. */
const madeOf = computed(() => {
    const parts: string[] = [];

    if (selectedFiles.value > 0) {
        parts.push(
            t(
                'details.countFiles',
                { n: selectedFiles.value },
                selectedFiles.value,
            ),
        );
    }

    if (selectedFolders.value > 0) {
        parts.push(
            t(
                'details.countFolders',
                { n: selectedFolders.value },
                selectedFolders.value,
            ),
        );
    }

    return parts.length === 2
        ? t('details.multi.made', { files: parts[0], folders: parts[1] })
        : (parts[0] ?? '');
});

// ── Actions ─────────────────────────────────────────────────────────────────
/** The share and version dialogs work on items of the listing. */
const canOpenDialogs = computed(
    () => mode.value === 'item' && listed.value !== null,
);

function openShare() {
    if (listed.value) {
        ui.open('share', { fileId: listed.value.id });
    }
}

function openPeople() {
    if (listed.value) {
        ui.open('share', { fileId: listed.value.id, tab: 'people' });
    }
}

function openVersions() {
    if (listed.value) {
        ui.open('versions', { fileId: listed.value.id });
    }
}

function copy(key: string, value: string, event: MouseEvent) {
    const container =
        event.currentTarget instanceof HTMLElement
            ? event.currentTarget.closest('aside')
            : null;

    void copyText(
        key,
        value,
        container instanceof HTMLElement ? container : null,
    );
}

function copyLabel(key: string, idle: string): string {
    if (copiedKey.value === key) {
        return t('details.copied');
    }

    return failedKey.value === key ? t('details.copyFailed') : idle;
}

// Long picture text is cut to a few lines until the owner asks for all.
const pictureTextOpen = ref(false);

watch(
    () => shown.value?.id,
    () => {
        pictureTextOpen.value = false;
    },
);

const pictureTextLong = computed(() => {
    const text = shown.value?.picture_text ?? '';

    return text.split('\n').length > 8 || text.length > 600;
});

function copyIcon(key: string): string {
    if (copiedKey.value === key) {
        return 'check';
    }

    return failedKey.value === key ? 'error' : 'content_copy';
}

// ── Nothing selected: what the listing on screen holds ─────────────────────
const overview = computed(() => {
    const items = files.items.value;
    const folders = items.filter((item) => item.type === 'folder').length;
    const filesOnly = items.length - folders;
    const bytes = items.reduce(
        (total, item) =>
            total + (item.type === 'file' ? (item.size_raw ?? 0) : 0),
        0,
    );

    return {
        title:
            files.view.value === 'files'
                ? t('files.myFiles')
                : t(`details.views.${files.view.value}`),
        icon:
            files.view.value === 'starred'
                ? 'star'
                : files.view.value === 'search'
                  ? 'search'
                  : null,
        contents:
            items.length === 0
                ? t('details.emptyFolder')
                : t('details.contentsShort', {
                      files: t(
                          'details.countFiles',
                          { n: filesOnly },
                          filesOnly,
                      ),
                      folders: t(
                          'details.countFolders',
                          { n: folders },
                          folders,
                      ),
                  }),
        bytes,
    };
});

/** Colour and icon of the folder shown (the answer, the row or the page). */
const appearance = computed(() => {
    if (shown.value) {
        return {
            color: shown.value.color ?? null,
            icon: shown.value.icon ?? null,
        };
    }

    if (listed.value) {
        return {
            color: listed.value.color ?? null,
            icon: listed.value.icon ?? null,
        };
    }

    const folder = mode.value === 'folder' ? files.folder.value : null;

    return { color: folder?.color ?? null, icon: folder?.icon ?? null };
});

const sectionTitle =
    'mb-3 flex items-center gap-2 type-title-small text-on-surface';
const chip =
    'inline-flex h-7 items-center gap-1 rounded-lg border border-outline-variant px-2.5 type-label-medium text-on-surface-variant';
const listBlock =
    'divide-y divide-outline-variant/60 overflow-hidden rounded-2xl bg-surface-container';
const row = 'flex items-start gap-3 px-4 py-3';
const rowIcon = 'mt-0.5 shrink-0 text-on-surface-variant';
const rowLabel = 'type-label-medium text-on-surface-variant';
const rowValue = 'type-body-medium break-words text-on-surface';
const rowHint = 'block type-body-small text-on-surface-variant';
</script>

<template>
    <div
        class="flex min-h-0 flex-1 flex-col"
        data-details-panel
        :data-details-mode="mode"
        :data-details-id="target?.id"
    >
        <!-- Title row of the card (the phone sheet has the page's own) -->
        <div class="hidden shrink-0 items-center gap-2 ps-5 pe-2 pt-3 lg:flex">
            <p
                class="min-w-0 flex-1 truncate type-title-medium text-on-surface"
            >
                {{ t('details.title') }}
            </p>
            <span
                v-if="refreshing || multi.state.value === 'loading'"
                class="size-4 animate-spin rounded-full border-2 border-primary/30 border-t-primary"
                role="status"
                :aria-label="t('details.loading')"
            ></span>
            <Button
                variant="ghost"
                size="icon"
                :title="t('details.close')"
                :aria-label="t('details.close')"
                data-action="close-details"
                @click="ui.closePanel()"
            >
                <Icon name="close" :size="20" />
            </Button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto px-4 pt-3 pb-5">
            <!-- Nothing selected: the listing on screen -->
            <div v-if="mode === 'none'" data-details-empty>
                <div
                    class="flex h-36 items-center justify-center rounded-3xl"
                    :class="
                        overview.icon
                            ? 'bg-surface-container'
                            : folderTintClass(null)
                    "
                >
                    <Icon
                        v-if="overview.icon"
                        :name="overview.icon"
                        :fill="overview.icon === 'star'"
                        :size="56"
                        class="text-primary"
                    />
                    <FolderGlyph v-else :size="64" />
                </div>
                <h2 class="mt-4 type-title-large break-words text-on-surface">
                    {{ overview.title }}
                </h2>
                <p class="mt-1 type-body-medium text-on-surface-variant">
                    {{ overview.contents }}
                    <template v-if="overview.bytes > 0">
                        · {{ formatBytes(overview.bytes) }}
                    </template>
                </p>
                <p
                    class="mt-5 flex items-start gap-3 rounded-2xl bg-surface-container px-4 py-3 type-body-medium text-on-surface-variant"
                >
                    <Icon name="touch_app" :size="20" class="shrink-0" />
                    {{ t('details.empty') }}
                </p>
            </div>

            <!-- Several items -->
            <div v-else-if="mode === 'multi'" data-details-multi>
                <div
                    class="flex h-36 items-center justify-center rounded-3xl bg-secondary-container text-on-secondary-container"
                >
                    <Icon name="library_add_check" :size="56" />
                </div>
                <h2
                    class="mt-4 type-title-large text-on-surface"
                    data-details-count
                >
                    {{
                        t(
                            'details.multi.title',
                            { n: selected.length },
                            selected.length,
                        )
                    }}
                </h2>
                <p class="mt-1 type-body-medium text-on-surface-variant">
                    {{ madeOf }}
                </p>

                <dl :class="[listBlock, 'mt-5']">
                    <div :class="row">
                        <Icon name="data_usage" :size="20" :class="rowIcon" />
                        <div class="min-w-0 flex-1">
                            <dt :class="rowLabel">
                                {{ t('details.multi.totalSize') }}
                            </dt>
                            <dd :class="rowValue" data-details-total>
                                <template v-if="multi.summary.value">
                                    {{ formatBytes(multi.summary.value.bytes) }}
                                    <span :class="rowHint">
                                        {{
                                            exactBytes(
                                                multi.summary.value.bytes,
                                            )
                                        }}
                                    </span>
                                </template>
                                <span
                                    v-else-if="multi.state.value === 'error'"
                                    class="flex items-center gap-2 text-on-surface-variant"
                                >
                                    {{ t('details.multi.error') }}
                                    <Button
                                        variant="text"
                                        size="sm"
                                        @click="multi.reload()"
                                    >
                                        {{ t('details.retry') }}
                                    </Button>
                                </span>
                                <span v-else class="text-on-surface-variant">
                                    {{ t('details.multi.counting') }}
                                </span>
                            </dd>
                        </div>
                    </div>

                    <div
                        v-if="selectedFolders > 0 && multi.summary.value"
                        :class="row"
                    >
                        <Icon name="folder_open" :size="20" :class="rowIcon" />
                        <div class="min-w-0 flex-1">
                            <dt :class="rowLabel">
                                {{ t('details.multi.contents') }}
                            </dt>
                            <dd :class="rowValue">
                                {{
                                    t('details.contentsShort', {
                                        files: t(
                                            'details.countFiles',
                                            { n: multi.summary.value.files },
                                            multi.summary.value.files,
                                        ),
                                        folders: t(
                                            'details.countFolders',
                                            { n: multi.summary.value.folders },
                                            multi.summary.value.folders,
                                        ),
                                    })
                                }}
                            </dd>
                        </div>
                    </div>
                </dl>

                <ul class="mt-5 grid gap-1">
                    <li
                        v-for="item in namesShown"
                        :key="item.id"
                        class="flex items-center gap-3 rounded-xl px-2 py-1.5 type-body-medium text-on-surface"
                    >
                        <FolderGlyph
                            v-if="item.type === 'folder'"
                            :color="item.color"
                            :icon="item.icon"
                            :size="20"
                        />
                        <Icon
                            v-else
                            :name="fileIcon(item)"
                            :size="20"
                            :class="iconColor(item)"
                        />
                        <span class="min-w-0 flex-1 truncate">{{
                            item.name
                        }}</span>
                    </li>
                    <li
                        v-if="selected.length > NAMES_SHOWN"
                        class="ps-10 type-body-small text-on-surface-variant"
                    >
                        {{
                            t(
                                'details.multi.more',
                                { n: selected.length - NAMES_SHOWN },
                                selected.length - NAMES_SHOWN,
                            )
                        }}
                    </li>
                </ul>
            </div>

            <!-- One item, or the folder on screen -->
            <div v-else data-details-item>
                <!-- Picture or glyph -->
                <div
                    class="flex h-44 items-center justify-center overflow-hidden rounded-3xl"
                    :class="
                        thumb
                            ? 'bg-surface-container-highest'
                            : isFolder
                              ? folderTintClass(appearance.color)
                              : 'bg-surface-container'
                    "
                >
                    <img
                        v-if="thumb"
                        :src="thumb"
                        alt=""
                        class="h-full w-full object-contain"
                        loading="lazy"
                        @error="thumbFailed = true"
                    />
                    <FolderGlyph
                        v-else-if="header && isFolder"
                        :color="appearance.color"
                        :icon="appearance.icon"
                        :size="72"
                    />
                    <Icon
                        v-else-if="header"
                        :name="fileIcon(header)"
                        :size="64"
                        :class="iconColor(header)"
                    />
                </div>

                <div v-if="header" class="mt-4">
                    <p
                        v-if="mode === 'folder'"
                        class="mb-1 type-label-medium text-primary"
                    >
                        {{ t('details.currentFolder') }}
                    </p>
                    <h2
                        class="type-title-large break-words text-on-surface"
                        data-details-name
                    >
                        {{ header.name }}
                    </h2>
                    <div
                        v-if="
                            shown &&
                            (!isFolder || shown.is_starred || shown.is_trashed)
                        "
                        class="mt-3 flex flex-wrap gap-2"
                    >
                        <span v-if="!isFolder" :class="chip">{{
                            kindLabel(shown)
                        }}</span>
                        <span v-if="!isFolder" :class="chip">
                            {{ formatBytes(shown.size ?? 0) }}
                        </span>
                        <span v-if="shown.is_starred" :class="chip">
                            <Icon
                                name="star"
                                fill
                                :size="16"
                                class="text-tertiary"
                            />
                            {{ t('details.starred') }}
                        </span>
                        <span
                            v-if="shown.is_trashed"
                            :class="[chip, 'border-error/40 text-error']"
                        >
                            <Icon name="delete" :size="16" />
                            {{ t('details.inTrash') }}
                        </span>
                    </div>
                </div>

                <!-- Loading and errors of the first answer -->
                <div
                    v-if="!shown && state === 'loading'"
                    class="flex items-center gap-2 py-6 type-body-medium text-on-surface-variant"
                    role="status"
                >
                    <span
                        class="size-4 animate-spin rounded-full border-2 border-primary/30 border-t-primary"
                    ></span>
                    {{ t('details.loading') }}
                </div>

                <div
                    v-else-if="!shown && state === 'error'"
                    class="mt-4 rounded-2xl bg-surface-container p-4 type-body-medium text-on-surface-variant"
                    role="alert"
                >
                    <p class="mb-3">
                        {{
                            error === 'not_found'
                                ? t('details.notFound')
                                : error === 'network'
                                  ? t('details.networkError')
                                  : t('details.loadError')
                        }}
                    </p>
                    <Button
                        v-if="error !== 'not_found'"
                        variant="tonal"
                        size="sm"
                        @click="reload()"
                    >
                        <Icon name="refresh" :size="18" />
                        {{ t('details.retry') }}
                    </Button>
                </div>

                <template v-else-if="shown">
                    <!-- Quick actions -->
                    <div
                        v-if="canOpenDialogs"
                        class="mt-4 flex flex-wrap gap-2"
                    >
                        <Button
                            v-if="!shown.is_trashed && !shown.shared"
                            variant="tonal"
                            size="sm"
                            data-action="details-share"
                            @click="openShare"
                        >
                            <Icon
                                :name="shown.shares_count ? 'link' : 'share'"
                                :size="18"
                            />
                            {{
                                shown.shares_count
                                    ? t('details.shares.manage')
                                    : t('details.shares.create')
                            }}
                        </Button>
                        <Button
                            v-if="
                                shown.type === 'file' &&
                                (!shown.shared || shown.shared.can?.edit)
                            "
                            variant="outlined"
                            size="sm"
                            data-action="details-versions"
                            @click="openVersions"
                        >
                            <Icon name="history" :size="18" />
                            {{ t('details.versions.open') }}
                        </Button>
                    </div>

                    <!-- Facts -->
                    <dl :class="[listBlock, 'mt-5']">
                        <div :class="row">
                            <Icon name="category" :size="20" :class="rowIcon" />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.type') }}
                                </dt>
                                <dd :class="rowValue" data-details-type>
                                    {{ kindLabel(shown) }}
                                    <span
                                        v-if="shown.mime_type && !isFolder"
                                        :class="[rowHint, 'font-mono']"
                                    >
                                        {{ shown.mime_type }}
                                    </span>
                                </dd>
                            </div>
                        </div>

                        <div :class="row">
                            <Icon
                                :name="isFolder ? 'folder_open' : 'data_usage'"
                                :size="20"
                                :class="rowIcon"
                            />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{
                                        isFolder
                                            ? t('details.fields.contents')
                                            : t('details.fields.size')
                                    }}
                                </dt>
                                <dd :class="rowValue" data-details-size>
                                    <template v-if="shown.folder_stats">
                                        {{ contentsLabel(shown.folder_stats) }}
                                        <span
                                            v-if="shown.folder_stats.bytes > 0"
                                            :class="rowHint"
                                        >
                                            {{
                                                exactBytes(
                                                    shown.folder_stats.bytes,
                                                )
                                            }}
                                        </span>
                                    </template>
                                    <template v-else>
                                        {{ formatBytes(shown.size ?? 0) }}
                                        <span
                                            v-if="(shown.size ?? 0) >= 1024"
                                            :class="rowHint"
                                        >
                                            {{ exactBytes(shown.size ?? 0) }}
                                        </span>
                                    </template>
                                </dd>
                            </div>
                        </div>

                        <div :class="row">
                            <Icon name="folder" :size="20" :class="rowIcon" />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.location') }}
                                </dt>
                                <dd data-details-location>
                                    <nav
                                        class="-ms-1 flex flex-wrap items-center gap-y-1 type-body-medium"
                                        :aria-label="
                                            t('details.fields.location')
                                        "
                                    >
                                        <template
                                            v-for="(crumb, index) in crumbs"
                                            :key="crumb.key"
                                        >
                                            <Icon
                                                v-if="index > 0"
                                                name="chevron_right"
                                                :size="16"
                                                class="text-on-surface-variant"
                                            />
                                            <Link
                                                :href="crumb.href"
                                                :replace="!wide"
                                                class="max-w-full truncate rounded-md px-1 text-primary focus-ring hover:underline"
                                                :title="crumb.name"
                                            >
                                                {{ crumb.name }}
                                            </Link>
                                        </template>
                                    </nav>
                                </dd>
                            </div>
                        </div>

                        <div :class="row">
                            <Icon
                                name="calendar_add_on"
                                :size="20"
                                :class="rowIcon"
                            />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{
                                        isFolder
                                            ? t('details.fields.created')
                                            : t('details.fields.uploaded')
                                    }}
                                </dt>
                                <dd :class="rowValue" data-details-created>
                                    {{ dateLine(shown.created_at) }}
                                    <span :class="rowHint">
                                        {{ relativeLine(shown.created_at) }}
                                    </span>
                                </dd>
                            </div>
                        </div>

                        <div
                            v-if="
                                !isFolder &&
                                shown.modified_at &&
                                shown.modified_at !== shown.created_at
                            "
                            :class="row"
                        >
                            <Icon
                                name="edit_calendar"
                                :size="20"
                                :class="rowIcon"
                            />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.modified') }}
                                </dt>
                                <dd :class="rowValue" data-details-modified>
                                    {{ dateLine(shown.modified_at) }}
                                    <span :class="rowHint">
                                        {{ relativeLine(shown.modified_at) }}
                                    </span>
                                </dd>
                            </div>
                        </div>

                        <div v-if="shown.taken_at" :class="row">
                            <Icon
                                name="photo_camera"
                                :size="20"
                                :class="rowIcon"
                            />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.taken') }}
                                </dt>
                                <dd :class="rowValue">
                                    {{ dateLine(shown.taken_at) }}
                                </dd>
                            </div>
                        </div>

                        <div
                            v-if="shown.description"
                            :class="row"
                            data-details-description
                        >
                            <Icon name="notes" :size="20" :class="rowIcon" />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.description') }}
                                </dt>
                                <dd
                                    class="wrap-anywhere whitespace-pre-line"
                                    :class="rowValue"
                                >
                                    {{ shown.description }}
                                </dd>
                            </div>
                        </div>

                        <div
                            v-if="shown.is_trashed && shown.trashed_at"
                            :class="row"
                        >
                            <Icon name="delete" :size="20" :class="rowIcon" />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.trashed') }}
                                </dt>
                                <dd :class="rowValue">
                                    {{ dateLine(shown.trashed_at) }}
                                </dd>
                            </div>
                        </div>

                        <div v-if="!isFolder" :class="row">
                            <Icon
                                name="fingerprint"
                                :size="20"
                                :class="rowIcon"
                            />
                            <div class="min-w-0 flex-1">
                                <dt :class="rowLabel">
                                    {{ t('details.fields.checksum') }}
                                </dt>
                                <dd
                                    v-if="shown.sha256"
                                    class="flex items-start gap-1"
                                    data-details-checksum
                                >
                                    <code
                                        class="min-w-0 flex-1 py-1.5 font-mono text-[11px] leading-relaxed break-all text-on-surface select-all"
                                        >{{ shown.sha256 }}</code
                                    >
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :title="
                                            copyLabel(
                                                'sha',
                                                t('details.copyChecksum'),
                                            )
                                        "
                                        :aria-label="
                                            copyLabel(
                                                'sha',
                                                t('details.copyChecksum'),
                                            )
                                        "
                                        data-action="copy-checksum"
                                        @click="
                                            copy('sha', shown.sha256, $event)
                                        "
                                    >
                                        <Icon
                                            :name="copyIcon('sha')"
                                            :size="18"
                                        />
                                    </Button>
                                </dd>
                                <dd v-else :class="rowValue">
                                    <span class="text-on-surface-variant">
                                        {{ t('details.checksumPending') }}
                                    </span>
                                    <span :class="rowHint">
                                        {{ t('details.checksumPendingHint') }}
                                    </span>
                                </dd>
                            </div>
                        </div>
                    </dl>

                    <!-- Text the ML service read in the picture -->
                    <section
                        v-if="shown.picture_text"
                        class="mt-6"
                        data-details-picture-text
                    >
                        <h3 :class="sectionTitle">
                            <Icon
                                name="document_scanner"
                                :size="20"
                                class="text-primary"
                            />
                            <span class="flex-1">
                                {{ t('details.pictureText.title') }}
                            </span>
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                :title="
                                    copyLabel(
                                        'text',
                                        t('details.pictureText.copy'),
                                    )
                                "
                                :aria-label="
                                    copyLabel(
                                        'text',
                                        t('details.pictureText.copy'),
                                    )
                                "
                                data-action="copy-picture-text"
                                @click="
                                    copy('text', shown.picture_text, $event)
                                "
                            >
                                <Icon :name="copyIcon('text')" :size="18" />
                            </Button>
                        </h3>
                        <div class="rounded-2xl bg-surface-container px-4 py-3">
                            <p
                                class="type-body-medium break-words whitespace-pre-line text-on-surface select-text"
                                :class="
                                    pictureTextLong && !pictureTextOpen
                                        ? 'line-clamp-8'
                                        : ''
                                "
                            >
                                {{ shown.picture_text }}
                            </p>
                            <button
                                v-if="pictureTextLong"
                                type="button"
                                class="mt-2 type-label-large text-primary hover:underline"
                                @click="pictureTextOpen = !pictureTextOpen"
                            >
                                {{
                                    pictureTextOpen
                                        ? t('details.pictureText.less')
                                        : t('details.pictureText.more')
                                }}
                            </button>
                        </div>
                        <p class="mt-2 type-body-small text-on-surface-variant">
                            {{ t('details.pictureText.hint') }}
                        </p>
                    </section>

                    <!-- Shared with the user by someone else -->
                    <section
                        v-if="shown.shared"
                        class="mt-6"
                        data-details-shared-with-me
                    >
                        <h3 :class="sectionTitle">
                            <Icon
                                name="folder_shared"
                                :size="20"
                                class="text-primary"
                            />
                            {{ t('sharedWithMe.detailsTitle') }}
                        </h3>
                        <p
                            class="rounded-2xl bg-surface-container px-4 py-3 type-body-medium text-on-surface"
                        >
                            {{
                                t('sharedWithMe.ownedBy', {
                                    name: shown.shared.owner_name,
                                })
                            }}
                            ·
                            {{
                                t(
                                    `sharedWithMe.permissions.${shown.shared.permission}`,
                                )
                            }}
                        </p>
                    </section>

                    <!-- People of this server it is shared with -->
                    <section
                        v-if="!shown.shared"
                        class="mt-6"
                        data-details-people
                    >
                        <h3 :class="sectionTitle">
                            <Icon
                                name="group"
                                :size="20"
                                class="text-primary"
                            />
                            {{ t('details.people.title') }}
                            <span
                                v-if="shown.people?.length"
                                class="rounded-full bg-secondary-container px-2 type-label-medium text-on-secondary-container"
                            >
                                {{ shown.people.length }}
                            </span>
                        </h3>
                        <p
                            v-if="!shown.people?.length"
                            class="rounded-2xl bg-surface-container px-4 py-3 type-body-medium text-on-surface-variant"
                        >
                            {{ t('details.people.none') }}
                        </p>
                        <ul v-else :class="listBlock">
                            <li
                                v-for="person in shown.people"
                                :key="person.id"
                                class="flex items-center gap-3 px-4 py-2.5"
                                :data-grant-id="person.id"
                            >
                                <span
                                    class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-container type-label-large text-on-primary-container"
                                    aria-hidden="true"
                                    >{{
                                        personInitial(
                                            person.user.name,
                                            person.user.email,
                                        )
                                    }}</span
                                >
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block truncate type-body-medium text-on-surface"
                                        >{{ person.user.name }}</span
                                    >
                                    <span
                                        class="block truncate type-body-small text-on-surface-variant"
                                        >{{
                                            t(
                                                `sharing.people.permissions.${person.permission}`,
                                            )
                                        }}</span
                                    >
                                </span>
                            </li>
                        </ul>
                        <Button
                            v-if="canOpenDialogs && !shown.is_trashed"
                            variant="outlined"
                            size="sm"
                            class="mt-2"
                            data-action="details-people"
                            @click="openPeople"
                        >
                            <Icon name="person_add" :size="18" />
                            {{ t('details.people.manage') }}
                        </Button>
                    </section>

                    <!-- Public links -->
                    <section
                        v-if="!shown.shared"
                        class="mt-6"
                        data-details-shares
                    >
                        <h3 :class="sectionTitle">
                            <Icon name="link" :size="20" class="text-primary" />
                            {{ t('details.shares.title') }}
                            <span
                                v-if="shown.shares_count"
                                class="rounded-full bg-secondary-container px-2 type-label-medium text-on-secondary-container"
                            >
                                {{ shown.shares_count }}
                            </span>
                        </h3>

                        <p
                            v-if="!shown.shares.length"
                            class="rounded-2xl bg-surface-container px-4 py-3 type-body-medium text-on-surface-variant"
                        >
                            {{ t('details.shares.none') }}
                        </p>

                        <p
                            v-if="shown.is_trashed && shown.shares.length"
                            class="mb-2 type-body-small text-error"
                        >
                            {{ t('details.shares.trashed') }}
                        </p>

                        <ul v-if="shown.shares.length" :class="listBlock">
                            <li
                                v-for="share in shown.shares"
                                :key="share.id"
                                class="px-4 py-3"
                                :class="share.is_expired ? 'opacity-70' : ''"
                                :data-share-id="share.id"
                            >
                                <div class="flex items-center gap-1">
                                    <p
                                        class="min-w-0 flex-1 truncate font-mono text-[12px] text-on-surface"
                                        :title="share.url"
                                    >
                                        {{ share.url }}
                                    </p>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :title="
                                            copyLabel(
                                                `share:${share.id}`,
                                                t('details.shares.copy'),
                                            )
                                        "
                                        :aria-label="
                                            copyLabel(
                                                `share:${share.id}`,
                                                t('details.shares.copy'),
                                            )
                                        "
                                        data-action="copy-share-link"
                                        @click="
                                            copy(
                                                `share:${share.id}`,
                                                share.url,
                                                $event,
                                            )
                                        "
                                    >
                                        <Icon
                                            :name="
                                                copyIcon(`share:${share.id}`)
                                            "
                                            :size="18"
                                        />
                                    </Button>
                                </div>
                                <p
                                    class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 type-body-small text-on-surface-variant"
                                >
                                    <span>{{
                                        t(
                                            `sharing.permissions.${share.permission}`,
                                        )
                                    }}</span>
                                    <span
                                        v-if="share.has_password"
                                        class="flex items-center gap-0.5"
                                    >
                                        <Icon name="lock" :size="14" />
                                        {{ t('details.shares.password') }}
                                    </span>
                                    <span
                                        :class="
                                            share.is_expired ? 'text-error' : ''
                                        "
                                        >{{ shareState(share) }}</span
                                    >
                                    <span>{{
                                        t(
                                            'details.shares.views',
                                            { n: share.access_count },
                                            share.access_count,
                                        )
                                    }}</span>
                                </p>
                            </li>
                        </ul>

                        <p
                            v-if="shown.shares_count > shown.shares.length"
                            class="mt-2 type-body-small text-on-surface-variant"
                        >
                            {{
                                t('details.shares.more', {
                                    shown: shown.shares.length,
                                    total: shown.shares_count,
                                })
                            }}
                        </p>
                    </section>

                    <!-- Versions -->
                    <section
                        v-if="shown.type === 'file' && shown.versions"
                        class="mt-6"
                        data-details-versions
                    >
                        <h3 :class="sectionTitle">
                            <Icon
                                name="history"
                                :size="20"
                                class="text-primary"
                            />
                            {{ t('details.versions.title') }}
                        </h3>

                        <div class="rounded-2xl bg-surface-container px-4 py-3">
                            <p
                                v-if="shown.versions_count"
                                class="type-body-medium text-on-surface"
                            >
                                {{
                                    t(
                                        'details.versions.summary',
                                        {
                                            n: shown.versions_count,
                                            size: formatBytes(
                                                shown.versions_size ?? 0,
                                            ),
                                        },
                                        shown.versions_count,
                                    )
                                }}
                            </p>
                            <p
                                v-else
                                class="type-body-medium text-on-surface-variant"
                            >
                                {{ t('details.versions.none') }}
                            </p>

                            <p
                                class="mt-0.5 type-body-small text-on-surface-variant"
                            >
                                {{
                                    shown.versions_keep
                                        ? t(
                                              'details.versions.keep',
                                              { n: shown.versions_keep },
                                              shown.versions_keep,
                                          )
                                        : t('details.versions.off')
                                }}
                            </p>

                            <ul
                                v-if="shown.versions.length"
                                class="mt-3 grid gap-1"
                            >
                                <li
                                    v-for="version in shown.versions"
                                    :key="version.id"
                                    class="flex items-center gap-2 type-body-small"
                                >
                                    <span
                                        class="shrink-0 rounded-md bg-surface-container-highest px-1.5 py-0.5 font-mono text-[11px] text-on-surface-variant"
                                    >
                                        {{
                                            t('details.versions.tag', {
                                                n: version.version,
                                            })
                                        }}
                                    </span>
                                    <span
                                        class="min-w-0 flex-1 truncate text-on-surface"
                                        :title="dateLine(version.modified_at)"
                                    >
                                        {{ dateLine(version.modified_at) }}
                                    </span>
                                    <span
                                        class="shrink-0 text-on-surface-variant"
                                        >{{ formatBytes(version.size) }}</span
                                    >
                                </li>
                            </ul>

                            <p
                                v-if="
                                    (shown.versions_count ?? 0) >
                                    shown.versions.length
                                "
                                class="mt-1 type-body-small text-on-surface-variant"
                            >
                                {{
                                    t('details.versions.more', {
                                        shown: shown.versions.length,
                                        total: shown.versions_count ?? 0,
                                    })
                                }}
                            </p>
                        </div>
                    </section>
                </template>
            </div>
        </div>
    </div>
</template>
