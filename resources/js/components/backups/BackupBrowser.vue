<script setup lang="ts">
import axios, { isAxiosError } from 'axios';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    entries as entriesRoute,
    store as startRoute,
} from '@/actions/App/Http/Controllers/Settings/BackupFilesController';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    formatBytes,
    formatDate,
    formatDateTime,
    formatNumber,
} from '@/composables/useFormat';
import { fileIcon } from '@/lib/files';
import BackupErrorNote from './BackupErrorNote.vue';
import { actionError } from './errors';
import type {
    ActionError,
    BackupEntries,
    BackupEntry,
    RecoverStatus,
} from './types';

/**
 * The signed-in person's files as one backup holds them: folder by folder,
 * by name, or only what is gone since. What is ticked (a folder stands for
 * everything in it) is recovered into a new folder.
 */
const props = defineProps<{
    destinationId: number;
    backup: { id: string; time: string };
    /** A recovery goes on: another one has to wait. */
    recovering: boolean;
}>();

const emit = defineEmits<{
    change: [];
    /** The list was put away meanwhile: it has to be opened again. */
    closed: [];
    started: [status: RecoverStatus];
}>();

const { t } = useI18n();

const folder = ref('');
const text = ref('');
const onlyGone = ref(false);
const page = shallowRef<BackupEntries | null>(null);
const loading = ref(false);
const error = ref<ActionError | null>(null);

// ── Reading ─────────────────────────────────────────────────────────────────
let request = 0;
let typing: ReturnType<typeof setTimeout> | undefined;

async function load(more = false): Promise<void> {
    const mine = ++request;
    const shown = more ? (page.value?.entries ?? []) : [];

    loading.value = true;
    error.value = null;

    try {
        const response = await axios.get<BackupEntries>(entriesRoute.url(), {
            params: {
                destination: props.destinationId,
                backup: props.backup.id,
                offset: shown.length,
                ...(text.value.trim() !== ''
                    ? { q: text.value.trim() }
                    : onlyGone.value
                      ? { gone: 1 }
                      : { folder: folder.value || undefined }),
            },
        });

        if (mine === request) {
            page.value = {
                ...response.data,
                entries: [...shown, ...response.data.entries],
            };
        }
    } catch (failure) {
        if (mine !== request) {
            return;
        }

        if (isAxiosError(failure) && failure.response?.status === 409) {
            emit('closed');

            return;
        }

        error.value = actionError(failure);
    } finally {
        if (mine === request) {
            loading.value = false;
        }
    }
}

function go(id: string): void {
    clearTimeout(typing);
    folder.value = id;
    text.value = '';
    onlyGone.value = false;
    void load();
}

function onType(): void {
    clearTimeout(typing);
    typing = setTimeout(() => void load(), 250);
}

function clearSearch(): void {
    clearTimeout(typing);
    text.value = '';
    void load();
}

function toggleGone(): void {
    clearTimeout(typing);
    onlyGone.value = !onlyGone.value;
    text.value = '';
    void load();
}

onBeforeUnmount(() => {
    clearTimeout(typing);
    request++;
});

const flat = computed(() => text.value.trim() !== '' || onlyGone.value);
const entries = computed(() => page.value?.entries ?? []);
const crumbs = computed(() => (flat.value ? [] : (page.value?.crumbs ?? [])));
const left = computed(() => (page.value?.total ?? 0) - entries.value.length);

const emptyText = computed(() => {
    if (text.value.trim() !== '') {
        return t('backup.recover.noResults');
    }

    return onlyGone.value
        ? t('backup.recover.nothingGone')
        : t('backup.recover.folderEmpty');
});

// ── Choosing ────────────────────────────────────────────────────────────────
/** What is ticked, by its path; nothing in it lies inside another one. */
const picked = shallowRef(new Map<string, BackupEntry>());

watch(
    () => props.backup.id,
    () => {
        picked.value = new Map();
        go('');
    },
    { immediate: true },
);

/** As many as the server takes in one go. */
const MAX_PICKED = 2000;
const tooMany = computed(() => picked.value.size > MAX_PICKED);

/**
 * Names cannot hold a slash, so a path stands for one item only. The rows
 * stay while the next ones load: their folder is the one of their page.
 */
function pathOf(entry: BackupEntry): string {
    const above =
        entry.path ?? (page.value?.crumbs ?? []).map((crumb) => crumb.name);

    return [...above, entry.name].join('/');
}

/** Inside a folder that is ticked: comes back with it. */
function isInside(path: string, among: Map<string, BackupEntry>): boolean {
    for (
        let end = path.lastIndexOf('/');
        end > 0;
        end = path.lastIndexOf('/', end - 1)
    ) {
        if (among.has(path.slice(0, end))) {
            return true;
        }
    }

    return false;
}

function pick(next: Map<string, BackupEntry>, entry: BackupEntry): void {
    const path = pathOf(entry);

    if (isInside(path, next)) {
        return;
    }

    if (entry.type === 'folder') {
        for (const other of [...next.keys()]) {
            if (other.startsWith(`${path}/`)) {
                next.delete(other);
            }
        }
    }

    next.set(path, entry);
}

/** How the rows on screen stand: ticked, or inside something ticked. */
const rows = computed(() =>
    entries.value.map((entry) => {
        const path = pathOf(entry);
        const inside = isInside(path, picked.value);

        return { entry, path, inside, on: inside || picked.value.has(path) };
    }),
);

function toggle(entry: BackupEntry): void {
    const path = pathOf(entry);

    if (isInside(path, picked.value)) {
        return;
    }

    const next = new Map(picked.value);

    if (!next.delete(path)) {
        pick(next, entry);
    }

    picked.value = next;
}

const allInside = computed(() => rows.value.every((row) => row.inside));
const allPicked = computed<boolean | 'indeterminate'>(() => {
    const count = rows.value.filter((row) => row.on).length;

    return count === 0
        ? false
        : count === rows.value.length
          ? true
          : 'indeterminate';
});

function toggleAll(): void {
    const next = new Map(picked.value);
    const add = allPicked.value !== true;

    for (const { entry, path } of rows.value) {
        if (add) {
            pick(next, entry);
        } else {
            next.delete(path);
        }
    }

    picked.value = next;
}

const pickedFiles = computed(() =>
    [...picked.value.values()].reduce((sum, e) => sum + e.files, 0),
);
const pickedBytes = computed(() =>
    [...picked.value.values()].reduce((sum, e) => sum + e.size, 0),
);

// ── Recovering ──────────────────────────────────────────────────────────────
const starting = ref(false);
const startError = ref<ActionError | null>(null);

watch(picked, () => (startError.value = null));

async function start(): Promise<void> {
    if (starting.value || picked.value.size === 0 || tooMany.value) {
        return;
    }

    starting.value = true;
    startError.value = null;

    try {
        const response = await axios.post<RecoverStatus>(startRoute.url(), {
            destination: props.destinationId,
            backup: props.backup.id,
            items: [...picked.value.values()].map((entry) => entry.id),
        });

        picked.value = new Map();
        emit('started', response.data);
    } catch (failure) {
        const problem = actionError(failure);

        if (problem.code === 'closed') {
            emit('closed');
        } else {
            startError.value = problem;
        }
    } finally {
        starting.value = false;
    }
}

// ── Rows ────────────────────────────────────────────────────────────────────
const NOW: Record<string, { key: string; tone: string }> = {
    gone: {
        key: 'backup.recover.now.gone',
        tone: 'bg-error-container text-on-error-container',
    },
    trash: {
        key: 'backup.recover.now.trash',
        tone: 'bg-surface-container-highest text-on-surface-variant',
    },
    changed: {
        key: 'backup.recover.now.changed',
        tone: 'bg-tertiary-container text-on-tertiary-container',
    },
};

function icon(entry: BackupEntry): string {
    return fileIcon({
        type: entry.type,
        name: entry.name,
        mime_type: entry.mime,
        is_image: entry.mime?.startsWith('image/') ?? false,
    });
}

function filesLabel(count: number): string {
    return t('backup.recover.files', { n: formatNumber(count) }, count);
}

function detail(entry: BackupEntry): string {
    const parts =
        entry.type === 'folder'
            ? [
                  filesLabel(entry.files),
                  entry.files > 0 ? formatBytes(entry.size) : '',
              ]
            : [formatBytes(entry.size), formatDate(entry.modified_at)];

    if (entry.path?.length) {
        parts.push(t('backup.recover.in', { path: entry.path.join(' › ') }));
    }

    return parts.filter((part) => part !== '').join(' · ');
}

function open(entry: BackupEntry): void {
    if (entry.type === 'folder') {
        go(entry.id);
    } else {
        toggle(entry);
    }
}
</script>

<template>
    <div class="grid gap-3" data-backup-browser>
        <section
            class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-3xl bg-surface-container-low py-3 ps-5 pe-3"
        >
            <Icon
                name="history"
                :size="22"
                class="shrink-0 text-on-surface-variant"
            />
            <div class="grid min-w-0 flex-1 basis-44 gap-0.5">
                <h2 class="type-body-large text-on-surface">
                    {{
                        t('backup.recover.opened', {
                            date: formatDateTime(backup.time),
                        })
                    }}
                </h2>
                <p v-if="page" class="type-body-medium text-on-surface-variant">
                    {{
                        t('backup.recover.holds', {
                            files: formatNumber(page.summary.files),
                            size: formatBytes(page.summary.bytes),
                        })
                    }}
                </p>
            </div>
            <Button
                variant="text"
                data-action="change-backup"
                @click="$emit('change')"
            >
                {{ t('backup.recover.change') }}
            </Button>
        </section>

        <div class="flex flex-wrap items-center gap-2">
            <div
                class="flex h-11 min-w-0 flex-1 basis-60 items-center gap-2 rounded-full bg-surface-container-high ps-4 pe-1.5 transition-shadow focus-within:ring-2 focus-within:ring-primary"
            >
                <Icon
                    name="search"
                    :size="20"
                    class="shrink-0 text-on-surface-variant"
                />
                <input
                    v-model="text"
                    type="search"
                    enterkeyhint="search"
                    maxlength="200"
                    class="min-w-0 flex-1 bg-transparent type-body-large text-on-surface outline-none placeholder:text-on-surface-variant [&::-webkit-search-cancel-button]:hidden"
                    :placeholder="t('backup.recover.search')"
                    :aria-label="t('backup.recover.search')"
                    data-recover-search
                    @input="onType"
                    @keydown.esc.stop="clearSearch"
                />
                <button
                    v-if="text !== ''"
                    type="button"
                    class="flex size-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :aria-label="t('backup.recover.clear')"
                    @click="clearSearch"
                >
                    <Icon name="close" :size="18" />
                </button>
            </div>
            <button
                v-if="page"
                type="button"
                class="flex h-11 items-center gap-2 rounded-full border px-4 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    onlyGone
                        ? 'border-transparent bg-secondary-container text-on-secondary-container'
                        : 'border-outline-variant text-on-surface-variant hover:bg-on-surface/8'
                "
                :aria-pressed="onlyGone"
                data-action="only-gone"
                @click="toggleGone"
            >
                <Icon
                    :name="onlyGone ? 'check' : 'delete_history'"
                    :size="18"
                />
                {{ t('backup.recover.gone') }}
                <span v-if="page.summary.gone > 0">
                    ({{ formatNumber(page.summary.gone) }})
                </span>
            </button>
        </div>

        <nav
            v-if="!flat"
            class="scrollbar-none flex min-w-0 items-center gap-1 overflow-x-auto px-3 type-body-medium whitespace-nowrap"
            :aria-label="t('backup.recover.crumbs')"
        >
            <template
                v-for="(crumb, index) in [
                    { id: '', name: t('backup.recover.root') },
                    ...crumbs,
                ]"
                :key="crumb.id"
            >
                <span
                    v-if="index > 0"
                    class="text-on-surface-variant"
                    aria-hidden="true"
                    >›</span
                >
                <span
                    v-if="index === crumbs.length"
                    class="max-w-60 truncate px-1 py-1 font-medium text-on-surface"
                    aria-current="page"
                    >{{ crumb.name }}</span
                >
                <button
                    v-else
                    type="button"
                    class="max-w-40 truncate rounded px-1 py-1 font-medium text-on-surface-variant transition-colors hover:text-primary focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :data-crumb="crumb.id"
                    @click="go(crumb.id)"
                >
                    {{ crumb.name }}
                </button>
            </template>
        </nav>

        <BackupErrorNote
            v-if="error"
            :code="error.code"
            :message="t('backup.recover.loadFailed')"
        />

        <section
            v-if="page"
            class="overflow-hidden rounded-3xl bg-surface-container-low transition-opacity"
            :class="{ 'opacity-60': loading }"
            :aria-busy="loading"
        >
            <template v-if="entries.length">
                <label
                    class="flex cursor-pointer items-center gap-4 px-5 py-3 type-label-large text-on-surface-variant"
                >
                    <Checkbox
                        :model-value="allPicked"
                        :disabled="allInside"
                        data-action="pick-all"
                        @update:model-value="toggleAll"
                    />
                    {{
                        left > 0
                            ? t('backup.recover.selectShown', {
                                  n: formatNumber(entries.length),
                              })
                            : t('backup.recover.selectAll')
                    }}
                </label>
                <div
                    v-for="{ entry, inside, on } in rows"
                    :key="entry.id"
                    class="flex items-center gap-4 border-t border-outline-variant/60 px-5 transition-colors"
                    :class="
                        on
                            ? 'bg-secondary-container/50'
                            : 'hover:bg-on-surface/4'
                    "
                    data-entry
                    :data-type="entry.type"
                    :data-now="entry.now"
                >
                    <Checkbox
                        :model-value="on"
                        :disabled="inside"
                        :aria-label="
                            t('backup.recover.select', { name: entry.name })
                        "
                        @update:model-value="toggle(entry)"
                    />
                    <button
                        type="button"
                        class="flex min-w-0 flex-1 items-center gap-3 py-2.5 text-start focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none focus-visible:ring-inset"
                        :aria-label="
                            entry.type === 'folder'
                                ? t('backup.recover.openFolder', {
                                      name: entry.name,
                                  })
                                : t('backup.recover.select', {
                                      name: entry.name,
                                  })
                        "
                        @click="open(entry)"
                    >
                        <Icon
                            :name="icon(entry)"
                            :fill="entry.type === 'folder'"
                            :size="24"
                            class="shrink-0"
                            :class="
                                entry.type === 'folder'
                                    ? 'text-primary'
                                    : 'text-on-surface-variant'
                            "
                        />
                        <span class="grid min-w-0 flex-1 gap-0.5">
                            <span
                                class="flex flex-wrap items-center gap-x-2 gap-y-1"
                            >
                                <span
                                    class="min-w-0 type-body-large wrap-anywhere text-on-surface"
                                    >{{ entry.name }}</span
                                >
                                <span
                                    v-if="NOW[entry.now]"
                                    class="shrink-0 rounded-full px-2.5 py-0.5 type-label-small"
                                    :class="NOW[entry.now].tone"
                                    >{{ t(NOW[entry.now].key) }}</span
                                >
                            </span>
                            <span
                                class="type-body-medium wrap-anywhere text-on-surface-variant"
                                >{{ detail(entry) }}</span
                            >
                        </span>
                        <Icon
                            v-if="entry.type === 'folder'"
                            name="chevron_right"
                            :size="22"
                            class="shrink-0 text-on-surface-variant"
                        />
                    </button>
                </div>
                <div
                    v-if="left > 0"
                    class="border-t border-outline-variant/60 p-2 text-center"
                >
                    <Button
                        variant="text"
                        :disabled="loading"
                        data-action="more"
                        @click="load(true)"
                    >
                        {{ t('backup.recover.more') }} ({{
                            formatNumber(left)
                        }})
                    </Button>
                </div>
            </template>
            <p
                v-else
                class="px-5 py-8 text-center type-body-medium text-on-surface-variant"
                data-recover-empty
            >
                {{ emptyText }}
            </p>
        </section>
        <div
            v-else-if="loading"
            class="flex justify-center py-10 text-on-surface-variant"
        >
            <Icon name="progress_activity" :size="28" class="animate-spin" />
        </div>

        <!-- What is ticked, always in sight -->
        <div
            v-if="picked.size > 0"
            class="sticky bottom-3 z-10 grid gap-3 rounded-3xl bg-surface-container-highest p-4 shadow-lg"
            data-recover-bar
        >
            <BackupErrorNote
                v-if="startError"
                :code="startError.code"
                :message="startError.message"
            />
            <p
                v-if="tooMany"
                class="ps-1 type-body-medium text-error"
                role="alert"
            >
                {{
                    t('backup.recover.tooMany', {
                        n: formatNumber(MAX_PICKED),
                    })
                }}
            </p>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
                <div class="grid min-w-0 flex-1 basis-52 gap-0.5 ps-1">
                    <p class="type-title-medium text-on-surface">
                        {{
                            t(
                                'backup.recover.picked',
                                { n: formatNumber(picked.size) },
                                picked.size,
                            )
                        }}
                    </p>
                    <p class="type-body-medium text-on-surface-variant">
                        {{
                            t('backup.recover.pickedSize', {
                                files: filesLabel(pickedFiles),
                                size: formatBytes(pickedBytes),
                            })
                        }}. {{ t('backup.recover.startHint') }}
                    </p>
                </div>
                <div class="flex flex-1 justify-end gap-2 sm:flex-none">
                    <Button
                        variant="text"
                        data-action="unpick"
                        @click="picked = new Map()"
                    >
                        {{ t('backup.recover.unpick') }}
                    </Button>
                    <Button
                        :disabled="starting || recovering || tooMany"
                        data-action="recover"
                        @click="start"
                    >
                        <Icon
                            :name="
                                starting
                                    ? 'progress_activity'
                                    : 'settings_backup_restore'
                            "
                            :size="20"
                            :class="{ 'animate-spin': starting }"
                        />
                        {{
                            starting
                                ? t('backup.recover.starting')
                                : t('backup.recover.start')
                        }}
                    </Button>
                </div>
            </div>
        </div>
    </div>
</template>
