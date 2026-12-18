<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import {
    computed,
    nextTick,
    onMounted,
    onUnmounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    destroy,
    destroyAll,
    download,
    index,
    restore,
} from '@/actions/App/Http/Controllers/FileVersionsController';
import { index as storageSettings } from '@/actions/App/Http/Controllers/Settings/StorageController';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import { Button, buttonVariants } from '@/components/ui/button';
import {
    dialogDescriptionClass,
    dialogFooterClass,
    dialogHeaderClass,
    dialogOverlayClass,
    dialogSurfaceClass,
    dialogTitleClass,
} from '@/components/ui/dialog/styles';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useFileUi } from '@/composables/useFileUi';
import {
    formatBytes,
    formatDate,
    formatDateTime,
    formatRelative,
} from '@/composables/useFormat';
import { canDo, fileIcon, iconColor, isOwn } from '@/lib/files';
import { cn } from '@/lib/utils';

/**
 * ui.open('versions', { fileId }): the version history of a file as a
 * sheet on the right (full screen on a phone). Lists the current content
 * and every earlier one, newest first; each can be downloaded, restored or
 * deleted, and the whole history can be dropped at once. Changes reload
 * the listing and the storage figure of the sidebar.
 */
const props = defineProps<{
    payload: { fileId?: string };
}>();

const emit = defineEmits<{
    close: [];
}>();

interface VersionRow {
    id: string;
    version: number;
    size: number;
    mime_type: string | null;
    sha256: string | null;
    modified_at: string | null;
    created_at: string | null;
}

interface VersionsData {
    file: {
        id: string;
        name: string;
        size: number;
        mime_type: string | null;
        modified_at: string | null;
        is_trashed: boolean;
        etag: string;
    };
    keep: number;
    min_interval: number;
    count: number;
    total_size: number;
    truncated: boolean;
    versions: VersionRow[];
}

type ErrorCode =
    | 'trashed'
    | 'not_found'
    | 'blob_missing'
    | 'forbidden'
    | 'network'
    | 'unknown';

const KNOWN_CODES: ErrorCode[] = ['trashed', 'not_found', 'blob_missing'];

const NAME = 'versions';

const { t } = useI18n();
const files = useFileContext();
const ui = useFileUi();

const fileId = computed(() => props.payload.fileId ?? '');
const item = computed(
    () =>
        files.items.value.find((candidate) => candidate.id === fileId.value) ??
        null,
);
const isTop = computed(() => ui.top.value?.name === NAME);

// In a folder someone shared: restoring takes "Can edit", deleting versions
// is the owner's (their storage, their history).
const mayRestore = computed(() => !item.value || canDo(item.value, 'edit'));
const mayDelete = computed(() => !item.value || isOwn(item.value));

// ── Loading ─────────────────────────────────────────────────────────────────
const data = shallowRef<VersionsData | null>(null);
const state = ref<'loading' | 'ready' | 'error'>('loading');
let request = 0;

// The item may leave the listing (trashed, or moved from another tab): the
// history of something that is no longer on screen is closed.
watch([item, isTop], ([current, top]) => {
    if (!current && top) {
        void ui.close({ force: true });
    }
});

function errorCode(error: unknown): ErrorCode {
    if (!axios.isAxiosError(error)) {
        return 'unknown';
    }

    if (!error.response) {
        return 'network';
    }

    const code = (error.response.data as { code?: unknown } | undefined)?.code;

    if (typeof code === 'string' && (KNOWN_CODES as string[]).includes(code)) {
        return code as ErrorCode;
    }

    switch (error.response.status) {
        case 403:
            return 'forbidden';
        case 404:
            return 'not_found';
        default:
            return 'unknown';
    }
}

/** Only the newest answer is applied: a slow one never overwrites a later one. */
function apply(next: VersionsData, ticket: number): void {
    if (ticket === request) {
        data.value = next;
        state.value = 'ready';
    }
}

async function load(): Promise<void> {
    if (fileId.value === '') {
        state.value = 'error';

        return;
    }

    const ticket = ++request;

    if (!data.value) {
        state.value = 'loading';
    }

    try {
        const response = await axios.get<VersionsData>(index.url(fileId.value));

        apply(response.data, ticket);
    } catch (error) {
        if (ticket !== request) {
            return;
        }

        if (errorCode(error) === 'not_found') {
            // The file itself is gone (deleted for good, or no longer a file).
            toast.error(t('versions.loadError'));
            void ui.close({ force: true });

            return;
        }

        if (data.value) {
            toast.error(t(`versions.errors.${errorCode(error)}`));
        } else {
            state.value = 'error';
        }
    }
}

/** The listing and the sidebar's storage figure follow every change. */
function refreshPage(): void {
    router.reload({ only: ['items', 'storage'] });
}

// ── Display ─────────────────────────────────────────────────────────────────
const fileName = computed(
    () => data.value?.file.name ?? item.value?.name ?? '',
);
const iconSource = computed(() => ({
    name: fileName.value,
    type: 'file' as const,
    mime_type: data.value?.file.mime_type ?? item.value?.mime_type ?? null,
    is_image: item.value?.is_image ?? false,
}));
const versions = computed(() => data.value?.versions ?? []);
const isTrashed = computed(() => data.value?.file.is_trashed === true);
const keepsHistory = computed(() => (data.value?.keep ?? 0) > 0);
const collapseMinutes = computed(() =>
    Math.round((data.value?.min_interval ?? 0) / 60),
);

function versionDate(row: VersionRow): string {
    return formatDateTime(row.modified_at ?? row.created_at);
}

function versionTime(row: VersionRow): string {
    return formatDate(row.modified_at ?? row.created_at, {
        timeStyle: 'short',
    });
}

/** "Today", "Yesterday", "10 December" or "10 December 2025". */
function dayLabel(date: Date, now: Date): string {
    const day = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const days = Math.round((today.getTime() - day.getTime()) / 86_400_000);

    if (days === 0) {
        return t('versions.today');
    }

    if (days === 1) {
        return t('versions.yesterday');
    }

    return formatDate(
        date,
        date.getFullYear() === now.getFullYear()
            ? { day: 'numeric', month: 'long' }
            : { day: 'numeric', month: 'long', year: 'numeric' },
    );
}

type TimelineEntry =
    | {
          kind: 'day';
          key: string;
          label: string;
          before: boolean;
          after: boolean;
      }
    | {
          kind: 'row';
          key: string;
          row: VersionRow;
          first: boolean;
          before: boolean;
          after: boolean;
      };

/**
 * The versions with a heading for each day; before/after say whether the
 * rail line continues above and below the entry.
 */
const timeline = computed<TimelineEntry[]>(() => {
    const now = new Date();
    const entries: TimelineEntry[] = [];
    const rows = versions.value;
    let lastDay = '';

    rows.forEach((row, index) => {
        const raw = row.modified_at ?? row.created_at;
        const date = raw ? new Date(raw) : null;
        const day =
            date && !Number.isNaN(date.getTime())
                ? `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`
                : 'unknown';

        if (day !== lastDay) {
            entries.push({
                kind: 'day',
                key: `day-${day}`,
                label: date && day !== 'unknown' ? dayLabel(date, now) : '',
                before: index > 0,
                after: true,
            });
            lastDay = day;
        }

        entries.push({
            kind: 'row',
            key: row.id,
            row,
            first: index === 0,
            before: index > 0,
            after: index < rows.length - 1,
        });
    });

    return entries;
});

function replacedLabel(row: VersionRow): string {
    return row.created_at ? formatDateTime(row.created_at) : '';
}

function downloadHref(row: VersionRow): string {
    return download.url({ file: fileId.value, version: row.id });
}

// ── Actions ─────────────────────────────────────────────────────────────────
/** Id of the version being restored or deleted, 'all' for Delete all. */
const busy = ref<string | null>(null);

type Pending =
    | { kind: 'restore'; row: VersionRow }
    | { kind: 'delete'; row: VersionRow }
    | { kind: 'deleteAll' };

const pending = shallowRef<Pending | null>(null);
const confirmButton = ref<HTMLButtonElement | null>(null);

const confirmText = computed(() => {
    const current = pending.value;

    if (!current || !data.value) {
        return null;
    }

    switch (current.kind) {
        case 'restore':
            return {
                title: t('versions.confirm.restoreTitle'),
                message: keepsHistory.value
                    ? t('versions.confirm.restoreText', {
                          date: versionDate(current.row),
                      })
                    : t('versions.confirm.restoreTextNoHistory', {
                          date: versionDate(current.row),
                      }),
                confirm: t('versions.confirm.restoreConfirm'),
                icon: 'history',
                danger: !keepsHistory.value,
            };
        case 'delete':
            return {
                title: t('versions.confirm.deleteTitle'),
                message: t('versions.confirm.deleteText', {
                    date: versionDate(current.row),
                    size: formatBytes(current.row.size),
                }),
                confirm: t('versions.confirm.deleteConfirm'),
                icon: 'delete',
                danger: true,
            };
        default:
            return {
                title: t('versions.confirm.deleteAllTitle', {
                    name: fileName.value,
                }),
                message: t(
                    'versions.confirm.deleteAllText',
                    {
                        n: data.value.count,
                        size: formatBytes(data.value.total_size),
                    },
                    data.value.count,
                ),
                confirm: t('versions.confirm.deleteAllConfirm'),
                icon: 'delete_sweep',
                danger: true,
            };
    }
});

async function ask(next: Pending): Promise<void> {
    if (busy.value) {
        return;
    }

    pending.value = next;
    await nextTick();
    confirmButton.value?.focus();
}

function cancel(): void {
    if (!busy.value) {
        pending.value = null;
    }
}

async function confirm(): Promise<void> {
    const current = pending.value;

    if (!current || busy.value) {
        return;
    }

    busy.value = current.kind === 'deleteAll' ? 'all' : current.row.id;

    // Mutations invalidate any listing request still on its way.
    const ticket = ++request;

    try {
        if (current.kind === 'restore') {
            const response = await axios.post<VersionsData>(
                restore.url({ file: fileId.value, version: current.row.id }),
            );

            apply(response.data, ticket);
            toast.success(
                keepsHistory.value
                    ? t('versions.restored')
                    : t('versions.restoredNoHistory'),
            );
        } else if (current.kind === 'delete') {
            const response = await axios.delete<VersionsData>(
                destroy.url({ file: fileId.value, version: current.row.id }),
            );

            apply(response.data, ticket);
            toast.success(t('versions.deleted'));
        } else {
            const response = await axios.delete<
                VersionsData & { deleted: number }
            >(destroyAll.url(fileId.value));

            apply(response.data, ticket);
            toast.success(t('versions.deletedAll', response.data.deleted ?? 0));
        }

        refreshPage();
    } catch (error) {
        const code = errorCode(error);

        toast.error(t(`versions.errors.${code}`));

        // The list on screen is out of date: fetch it again.
        if (
            code === 'not_found' ||
            code === 'trashed' ||
            code === 'blob_missing'
        ) {
            void load();
        }
    } finally {
        busy.value = null;
        pending.value = null;
    }
}

// ── Keyboard and focus ──────────────────────────────────────────────────────
const sheet = ref<HTMLElement | null>(null);

// Escape over a confirmation cancels only the confirmation; the page's own
// handler (which closes the top overlay) must not see the key.
function onKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || !pending.value) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();
    cancel();
}

// Closing in the middle of a restore or delete would hide its outcome.
ui.setCloseGuard(() => busy.value === null, NAME);

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    sheet.value?.focus({ preventScroll: true });
    void load();
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown, true);
    request++;
});
</script>

<template>
    <div
        class="fixed inset-0 z-210 flex justify-end bg-scrim-modal"
        data-overlay="versions"
        @click.self="emit('close')"
    >
        <aside
            ref="sheet"
            class="flex h-full w-full animate-in flex-col bg-surface-container-low shadow-elevation-1 duration-(--cs-duration-medium2) ease-spatial-fast fade-in-0 outline-none slide-in-from-right-8 sm:max-w-md sm:rounded-s-dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="versions-title"
            tabindex="-1"
        >
            <!-- Header -->
            <div
                class="flex shrink-0 items-center gap-4 px-4 pt-5 pb-3 sm:px-6"
            >
                <div
                    class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                >
                    <Icon name="history" :size="24" />
                </div>
                <div class="min-w-0 flex-1">
                    <h2
                        id="versions-title"
                        class="type-title-large text-on-surface"
                    >
                        {{ t('versions.title') }}
                    </h2>
                    <p
                        class="truncate type-body-medium text-on-surface-variant"
                        :title="fileName"
                    >
                        {{ fileName }}
                    </p>
                </div>
                <Button
                    variant="ghost"
                    size="icon"
                    :title="t('versions.close')"
                    :aria-label="t('versions.close')"
                    data-action="close"
                    @click="emit('close')"
                >
                    <Icon name="close" :size="22" />
                </Button>
            </div>

            <!-- Body -->
            <div class="min-h-0 flex-1 overflow-y-auto" :data-state="state">
                <div
                    v-if="state === 'loading'"
                    class="flex h-full flex-col items-center justify-center gap-3 p-8 text-on-surface-variant"
                    role="status"
                >
                    <Icon
                        name="progress_activity"
                        :size="36"
                        class="animate-spin text-primary"
                    />
                    <p class="type-body-medium">{{ t('versions.loading') }}</p>
                </div>

                <div
                    v-else-if="state === 'error'"
                    class="flex h-full flex-col items-center justify-center gap-4 p-8 text-center"
                    role="alert"
                >
                    <div
                        class="flex size-14 items-center justify-center rounded-2xl bg-error-container text-on-error-container"
                    >
                        <Icon name="error" :size="28" />
                    </div>
                    <p class="type-body-large text-on-surface">
                        {{ t('versions.loadError') }}
                    </p>
                    <Button variant="tonal" data-action="retry" @click="load">
                        <Icon name="refresh" :size="18" />
                        {{ t('versions.retry') }}
                    </Button>
                </div>

                <template v-else-if="data">
                    <p
                        v-if="isTrashed"
                        class="mx-4 mt-1 mb-3 flex items-start gap-3 rounded-2xl bg-error-container px-4 py-3 type-body-medium text-on-error-container sm:mx-6"
                        role="note"
                    >
                        <Icon name="delete" :size="20" class="shrink-0" />
                        {{ t('versions.inTrash') }}
                    </p>

                    <!-- The content the file has now -->
                    <div
                        class="mx-4 mt-1 flex items-center gap-4 rounded-3xl bg-primary-container px-4 py-3.5 text-on-primary-container sm:mx-6"
                        data-version="current"
                    >
                        <div
                            class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-surface-container-lowest"
                        >
                            <Icon
                                :name="fileIcon(iconSource)"
                                :size="22"
                                :class="iconColor(iconSource)"
                            />
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="type-title-medium">
                                {{ t('versions.current') }}
                            </p>
                            <p class="truncate type-body-medium opacity-80">
                                {{ formatDateTime(data.file.modified_at) }} ·
                                {{ formatBytes(data.file.size) }}
                            </p>
                        </div>
                    </div>

                    <!-- Earlier contents, newest first, by day -->
                    <ol
                        v-if="versions.length > 0"
                        class="px-4 pt-3 pb-2 sm:px-6"
                        data-versions-list
                    >
                        <li
                            v-for="entry in timeline"
                            :key="entry.key"
                            class="flex gap-3"
                            :class="
                                entry.kind === 'row' && busy === entry.row.id
                                    ? 'opacity-60'
                                    : ''
                            "
                            :data-version="
                                entry.kind === 'row'
                                    ? entry.row.version
                                    : undefined
                            "
                            :data-versions-day="
                                entry.kind === 'day' ? '' : undefined
                            "
                        >
                            <!-- Rail -->
                            <div
                                class="relative w-4 shrink-0"
                                aria-hidden="true"
                            >
                                <span
                                    v-if="entry.before"
                                    class="absolute start-[7px] top-0 w-0.5 bg-outline-variant"
                                    :class="
                                        entry.kind === 'row'
                                            ? 'h-5'
                                            : entry.after
                                              ? 'bottom-0'
                                              : 'h-0'
                                    "
                                />
                                <span
                                    v-if="entry.kind === 'row' && entry.after"
                                    class="absolute start-[7px] top-5 bottom-0 w-0.5 bg-outline-variant"
                                />
                                <span
                                    v-if="entry.kind === 'row'"
                                    class="absolute start-0.5 top-3.5 size-3 rounded-full border-2 border-primary"
                                    :class="
                                        entry.first
                                            ? 'bg-primary'
                                            : 'bg-surface-container-low'
                                    "
                                />
                            </div>

                            <p
                                v-if="entry.kind === 'day'"
                                class="pt-3 pb-1 type-label-large text-on-surface-variant"
                            >
                                {{ entry.label }}
                            </p>

                            <div
                                v-else
                                class="flex min-w-0 flex-1 items-center gap-1 py-1.5"
                            >
                                <div class="min-w-0 flex-1 pe-1">
                                    <p class="type-title-small text-on-surface">
                                        {{ versionTime(entry.row) }}
                                    </p>
                                    <p
                                        class="truncate type-body-small text-on-surface-variant"
                                        :title="replacedLabel(entry.row)"
                                    >
                                        {{ formatBytes(entry.row.size) }} ·
                                        {{
                                            t('versions.versionTag', {
                                                n: entry.row.version,
                                            })
                                        }}
                                        <template v-if="entry.row.created_at">
                                            ·
                                            {{
                                                formatRelative(
                                                    entry.row.created_at,
                                                )
                                            }}
                                        </template>
                                    </p>
                                </div>
                                <Button
                                    v-if="mayRestore"
                                    variant="tonal"
                                    size="sm"
                                    :title="t('versions.restore')"
                                    :aria-label="t('versions.restore')"
                                    :disabled="busy !== null || isTrashed"
                                    data-action="restore-version"
                                    @click="
                                        ask({ kind: 'restore', row: entry.row })
                                    "
                                >
                                    <Icon
                                        :name="
                                            busy === entry.row.id
                                                ? 'progress_activity'
                                                : 'restore'
                                        "
                                        :size="16"
                                        :class="{
                                            'animate-spin':
                                                busy === entry.row.id,
                                        }"
                                    />
                                    {{ t('versions.restoreShort') }}
                                </Button>
                                <DropdownMenu>
                                    <DropdownMenuTrigger as-child>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            :title="t('versions.more')"
                                            :aria-label="t('versions.more')"
                                            data-action="version-menu"
                                        >
                                            <Icon name="more_vert" :size="20" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="end"
                                        class="z-230 min-w-56"
                                    >
                                        <DropdownMenuItem as-child>
                                            <a
                                                :href="downloadHref(entry.row)"
                                                data-action="download-version"
                                            >
                                                <Icon
                                                    name="download"
                                                    :size="20"
                                                />
                                                {{ t('versions.download') }}
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator
                                            v-if="mayDelete"
                                        />
                                        <DropdownMenuItem
                                            v-if="mayDelete"
                                            variant="destructive"
                                            :disabled="busy !== null"
                                            data-action="delete-version"
                                            @select="
                                                ask({
                                                    kind: 'delete',
                                                    row: entry.row,
                                                })
                                            "
                                        >
                                            <Icon name="delete" :size="20" />
                                            {{ t('versions.delete') }}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        </li>
                    </ol>

                    <div
                        v-else
                        class="flex flex-col items-center px-8 pt-8 pb-10 text-center"
                        data-versions-empty
                    >
                        <div
                            class="mb-4 flex size-14 items-center justify-center rounded-2xl bg-surface-container-highest text-on-surface-variant"
                        >
                            <Icon name="history_toggle_off" :size="28" />
                        </div>
                        <p class="type-title-medium text-on-surface">
                            {{ t('versions.empty') }}
                        </p>
                        <p
                            class="mt-1 max-w-xs type-body-medium text-on-surface-variant"
                        >
                            {{
                                keepsHistory
                                    ? t('versions.emptyHint')
                                    : t('versions.versioningOff')
                            }}
                        </p>
                    </div>

                    <p
                        v-if="data.truncated"
                        class="px-4 pb-3 type-body-small text-on-surface-variant sm:px-6"
                    >
                        {{
                            t('versions.truncated', {
                                shown: versions.length,
                                total: data.count,
                            })
                        }}
                    </p>
                    <!-- Summary and settings, after the list -->
                    <div
                        class="mx-4 mt-2 mb-4 rounded-3xl bg-surface-container px-4 pt-3.5 pb-2 sm:mx-6 sm:mb-6"
                    >
                        <p
                            class="type-title-small text-on-surface"
                            data-versions-summary
                        >
                            {{
                                t(
                                    'versions.summary',
                                    {
                                        n: data.count,
                                        size: formatBytes(data.total_size),
                                    },
                                    data.count,
                                )
                            }}
                        </p>
                        <div
                            v-if="keepsHistory"
                            class="mt-1 space-y-1 type-body-small text-on-surface-variant"
                        >
                            <p>
                                {{ t('versions.keepPolicy', { n: data.keep }) }}
                            </p>
                            <p>
                                {{
                                    collapseMinutes > 0
                                        ? t('versions.collapseNote', {
                                              minutes: collapseMinutes,
                                          })
                                        : t('versions.collapseNoteOff')
                                }}
                            </p>
                        </div>
                        <div
                            class="-mx-3 mt-1 flex flex-wrap items-center justify-between gap-1"
                        >
                            <Button
                                v-if="mayDelete"
                                variant="text"
                                size="sm"
                                as-child
                            >
                                <Link :href="storageSettings.url()">
                                    <Icon name="settings" :size="16" />
                                    {{ t('versions.manageAll') }}
                                </Link>
                            </Button>
                            <Button
                                v-if="mayDelete"
                                variant="text"
                                size="sm"
                                class="text-error"
                                :disabled="data.count === 0 || busy !== null"
                                data-action="delete-all-versions"
                                @click="ask({ kind: 'deleteAll' })"
                            >
                                <Icon
                                    :name="
                                        busy === 'all'
                                            ? 'progress_activity'
                                            : 'delete_sweep'
                                    "
                                    :size="16"
                                    :class="{ 'animate-spin': busy === 'all' }"
                                />
                                {{ t('versions.deleteAll') }}
                            </Button>
                        </div>
                    </div>
                </template>
            </div>
        </aside>

        <!-- Confirmation, in front of the sheet: the look of the shared
             ConfirmDialog, inline like ShareConfirmModal (it lives in the
             data-overlay stack of the files view). -->
        <div
            v-if="pending && confirmText"
            :class="
                cn(
                    dialogOverlayClass,
                    'z-220 flex animate-in items-center justify-center p-4 fade-in-0',
                )
            "
            data-overlay="versions-confirm"
            @click.self="cancel"
        >
            <div
                :class="
                    cn(
                        dialogSurfaceClass,
                        'w-full max-w-[28rem] animate-in duration-(--cs-duration-medium2) ease-spatial-fast fade-in-0 zoom-in-90',
                    )
                "
                role="alertdialog"
                aria-modal="true"
                :aria-label="confirmText.title"
            >
                <div :class="cn(dialogHeaderClass, 'items-center text-center')">
                    <Icon
                        :name="confirmText.icon"
                        :size="24"
                        :class="
                            confirmText.danger ? 'text-error' : 'text-secondary'
                        "
                    />
                    <h3 :class="cn(dialogTitleClass, 'break-words')">
                        {{ confirmText.title }}
                    </h3>
                    <p :class="cn(dialogDescriptionClass, 'break-words')">
                        {{ confirmText.message }}
                    </p>
                </div>
                <div :class="dialogFooterClass">
                    <button
                        type="button"
                        :class="buttonVariants({ variant: 'text' })"
                        :disabled="busy !== null"
                        data-action="cancel"
                        @click="cancel"
                    >
                        {{ t('common.cancel') }}
                    </button>
                    <button
                        ref="confirmButton"
                        type="button"
                        :class="
                            buttonVariants({
                                variant: confirmText.danger
                                    ? 'destructive'
                                    : 'default',
                            })
                        "
                        :disabled="busy !== null"
                        data-action="confirm"
                        @click="confirm"
                    >
                        <Icon
                            v-if="busy !== null"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ confirmText.confirm }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
