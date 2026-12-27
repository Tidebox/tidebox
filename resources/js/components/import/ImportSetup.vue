<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import {
    computed,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import {
    folder as folderRoute,
    store as storeRoute,
} from '@/actions/App/Http/Controllers/Settings/ImportsController';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { useFileDropUpload } from '@/composables/useFileDropUpload';
import { formatBytes, formatDate, formatNumber } from '@/composables/useFormat';
import { useUpload } from '@/composables/useUpload';
import type { UploadItem } from '@/composables/useUpload';
import ImportNote from './ImportNote.vue';
import PickArchivesDialog from './PickArchivesDialog.vue';
import { failureCode, reasonKey } from './reasons';
import type {
    Archive,
    ImportDraft,
    ImportSource,
    ImportView,
    PastImport,
} from './types';

/**
 * Step one: where the archives come from, how to get them, and the
 * archives themselves. They go up with the upload queue of the whole
 * application into a folder of their own, so an upload goes on while the
 * person looks at something else and resumes after a lost connection.
 */
const props = defineProps<{
    /** Archives in that folder that no import has had yet. */
    waiting: Archive[];
    /** That folder, once there is one. */
    folder: string | null;
    past: PastImport[];
    draft: ImportDraft | null;
    /** Why what was asked for on the page did not work. */
    error: string | null;
}>();

const emit = defineEmits<{
    created: [view: ImportView];
    look: [id: string];
}>();

const { t, te } = useI18n();
const page = usePage();
const uploads = useUpload();

// ── Where from ──────────────────────────────────────────────────────────────

const SOURCES: { key: ImportSource; icon: string }[] = [
    { key: 'google', icon: 'photo_library' },
    { key: 'icloud', icon: 'cloud' },
    { key: 'zip', icon: 'folder_zip' },
];

const source = ref<ImportSource>(props.draft?.source ?? 'google');

const NAMES: Record<ImportSource, string> = {
    google: 'import.source.google.name',
    icloud: 'import.source.icloud.name',
    zip: 'import.source.zip.name',
};

const HINTS: Record<ImportSource, string> = {
    google: 'import.source.google.hint',
    icloud: 'import.source.icloud.hint',
    zip: 'import.source.zip.hint',
};

// ── The archives ────────────────────────────────────────────────────────────

const folderId = ref<string | null>(props.folder);
const picked = shallowRef<Archive[]>(props.draft?.archives ?? []);
/** Taken off the list here; they stay where they are. */
const removed = ref(new Set<string>());
const hidden = ref(new Set<number>());
const pickOpen = ref(false);

/** What goes up, or went up, into the folder of the archives. */
const items = computed<UploadItem[]>(() =>
    folderId.value === null
        ? []
        : uploads.items.value.filter(
              (item) =>
                  item.parentId === folderId.value &&
                  item.relativePath === null &&
                  isZip(item.name) &&
                  item.status !== 'canceled' &&
                  !hidden.value.has(item.id),
          ),
);

/**
 * Uploads that ended and that the server has been asked about since: from
 * then on `waiting` says whether they are still to be imported. The queue
 * keeps them for a while longer, also after an import has had them.
 */
const settled = shallowRef(
    new Set(
        uploads.items.value
            .filter((item) => item.status === 'done')
            .map((item) => item.id),
    ),
);

const chosen = computed<Archive[]>(() => {
    const all = new Map<string, Archive>();

    for (const archive of [...picked.value, ...props.waiting]) {
        all.set(archive.id, archive);
    }

    // Here before the list of the server says so.
    for (const item of items.value) {
        if (
            item.status === 'done' &&
            item.fileId !== null &&
            !settled.value.has(item.id) &&
            !all.has(item.fileId)
        ) {
            all.set(item.fileId, {
                id: item.fileId,
                name: item.storedName ?? item.name,
                size: item.size,
                folder: '',
                modified_at: null,
            });
        }
    }

    return [...all.values()]
        .filter((archive) => !removed.value.has(archive.id))
        .sort((a, b) =>
            a.name.localeCompare(b.name, undefined, { numeric: true }),
        );
});

/** Those in the folder of the archives; the others say where they are. */
const uploaded = computed(
    () =>
        new Set([
            ...props.waiting.map((archive) => archive.id),
            ...items.value.map((item) => item.fileId),
        ]),
);

const going = computed(() =>
    items.value.filter(
        (item) =>
            item.status !== 'done' &&
            !(
                item.status === 'skipped' &&
                chosen.value.some((archive) => archive.name === item.name)
            ),
    ),
);

const uploading = computed(() =>
    going.value.some(
        (item) => item.status !== 'error' && item.status !== 'skipped',
    ),
);

const done = computed(
    () => items.value.filter((item) => item.status === 'done').length,
);

let refreshing = false;
let again = false;

/** One at a time, so that an older answer never comes after a newer one. */
function refresh(): void {
    if (refreshing) {
        again = true;

        return;
    }

    const ended = items.value
        .filter((item) => item.status === 'done')
        .map((item) => item.id);

    refreshing = true;
    router.reload({
        only: ['waiting', 'folder', 'storage'],
        onSuccess: () => {
            settled.value = new Set([...settled.value, ...ended]);
        },
        onFinish: () => {
            refreshing = false;

            if (again) {
                again = false;
                refresh();
            }
        },
    });
}

watch(done, (now, before) => {
    if (now > before) {
        refresh();
    }
});

onMounted(() => {
    // One may have ended between the answer of the server and now.
    if (done.value > 0) {
        refresh();
    }
});

const total = computed(() =>
    chosen.value.reduce((sum, archive) => sum + archive.size, 0),
);

function percent(item: UploadItem): number {
    return item.size > 0
        ? Math.min(100, Math.floor((item.sent / item.size) * 100))
        : 0;
}

function progressText(item: UploadItem): string {
    switch (item.status) {
        case 'error': {
            const key = `upload.errors.${item.errorCode ?? 'unknown'}`;

            return te(key)
                ? t(key)
                : t('upload.errors.unknown', {
                      status: item.errorStatus ?? '?',
                  });
        }
        case 'skipped':
            return t('upload.row.skipped');
        case 'paused':
            return item.pauseReason === 'auth'
                ? t('upload.row.pausedAuth')
                : t('import.archives.offline');
        case 'retrying':
            return t('import.archives.retrying');
        case 'queued':
            return item.stage === 'decision'
                ? t('upload.row.decision')
                : t('upload.row.queued');
        default:
            return [
                t('import.archives.progress', {
                    sent: formatBytes(item.sent),
                    size: formatBytes(item.size),
                }),
                item.speed > 0
                    ? t('upload.panel.speed', {
                          speed: formatBytes(item.speed),
                      })
                    : '',
            ]
                .filter((part) => part !== '')
                .join(' · ');
    }
}

function dropItem(item: UploadItem): void {
    hidden.value = new Set(hidden.value).add(item.id);
    uploads.cancel(item.id);
}

function dropArchive(archive: Archive): void {
    removed.value = new Set(removed.value).add(archive.id);
}

function pick(archives: Archive[]): void {
    picked.value = [...picked.value, ...archives];

    const back = new Set(removed.value);
    archives.forEach((archive) => back.delete(archive.id));
    removed.value = back;
}

// ── Adding files ────────────────────────────────────────────────────────────

const input = useTemplateRef<HTMLInputElement>('input');
const failure = ref<string | null>(null);
const adding = ref(false);
/** Files that are no ZIP, with the text that says what to do about them. */
const refused = ref<{ names: string; tgz: boolean } | null>(null);
const tooBig = ref<{
    needed: number;
    free: number;
    several: boolean;
} | null>(null);

function isZip(name: string): boolean {
    return /\.zip$/i.test(name);
}

function isTarball(name: string): boolean {
    return /\.(tgz|tar\.gz|tar)$/i.test(name);
}

async function addFiles(files: File[]): Promise<void> {
    const zips = files.filter((file) => isZip(file.name));
    const others = files.filter((file) => !isZip(file.name));

    refused.value = others.length
        ? {
              names:
                  others
                      .slice(0, 3)
                      .map((file) => file.name)
                      .join(', ') + (others.length > 3 ? '…' : ''),
              tgz: others.some((file) => isTarball(file.name)),
          }
        : null;

    if (zips.length === 0) {
        return;
    }

    const free = (page.props.storage as { free?: number | null } | undefined)
        ?.free;
    const needed = zips.reduce((sum, file) => sum + file.size, 0);

    tooBig.value =
        typeof free === 'number' && needed > free
            ? { needed, free, several: zips.length > 1 }
            : null;

    if (tooBig.value) {
        return;
    }

    adding.value = true;
    failure.value = null;

    try {
        // Asked every time: it may have been deleted since.
        const { data } = await axios.post<{ id: string }>(folderRoute.url());

        folderId.value = data.id;
        uploads.enqueue(zips, data.id);
    } catch (caught) {
        failure.value = failureCode(caught);
    } finally {
        adding.value = false;
    }
}

function onInput(event: Event): void {
    const field = event.target as HTMLInputElement;

    void addFiles(Array.from(field.files ?? []));
    // The same file can be chosen again.
    field.value = '';
}

const { active: dragging } = useFileDropUpload({
    enabled: () => !pickOpen.value && !adding.value && !sending.value,
    target: () => null,
    onDrop: (dropped) =>
        void addFiles(dropped.entries.map((entry) => entry.file)),
});

// ── On to the check ─────────────────────────────────────────────────────────

const sending = ref(false);

async function check(): Promise<void> {
    if (sending.value || chosen.value.length === 0) {
        return;
    }

    sending.value = true;
    failure.value = null;

    try {
        const { data } = await axios.post<ImportView>(storeRoute.url(), {
            source: source.value,
            files: chosen.value.map((archive) => archive.id),
        });

        emit('created', data);
    } catch (caught) {
        failure.value = failureCode(caught);

        if (failure.value === 'no_archive') {
            // Which one is gone is not known.
            picked.value = [];
        }

        // An archive that is gone leaves the list, another import shows up.
        router.reload({ only: ['current', 'waiting', 'folder', 'past'] });
    } finally {
        sending.value = false;
    }
}

function pastText(item: PastImport): string {
    return [
        formatDate(item.finished_at),
        item.status === 'failed'
            ? t('import.past.failed')
            : t(
                  'import.past.stored',
                  { n: formatNumber(item.stored) },
                  item.stored,
              ),
        item.failed > 0
            ? t(
                  'import.past.notImported',
                  { n: formatNumber(item.failed) },
                  item.failed,
              )
            : '',
    ]
        .filter((part) => part !== '')
        .join(' · ');
}
</script>

<template>
    <SettingsHeader
        :title="t('import.title')"
        :description="t('import.description')"
    />

    <section class="grid gap-2">
        <h2 id="import-source" class="px-4 type-title-small text-primary">
            {{ t('import.source.title') }}
        </h2>
        <div
            class="grid gap-2.5 sm:grid-cols-3"
            role="radiogroup"
            aria-labelledby="import-source"
        >
            <label
                v-for="option in SOURCES"
                :key="option.key"
                class="relative flex cursor-pointer items-center gap-3 rounded-2xl px-4 py-3 transition-colors has-focus-visible:ring-2 has-focus-visible:ring-primary"
                :class="
                    source === option.key
                        ? 'bg-secondary-container text-on-secondary-container outline-2 -outline-offset-2 outline-primary'
                        : 'bg-surface-container-low text-on-surface hover:bg-surface-container-high'
                "
                :data-source="option.key"
            >
                <input
                    v-model="source"
                    type="radio"
                    name="import-source"
                    :value="option.key"
                    class="sr-only"
                />
                <Icon
                    :name="option.icon"
                    :fill="source === option.key"
                    :size="24"
                    class="shrink-0"
                />
                <span class="grid min-w-0">
                    <span class="type-label-large">{{
                        t(NAMES[option.key])
                    }}</span>
                    <span
                        class="type-body-small"
                        :class="
                            source === option.key
                                ? ''
                                : 'text-on-surface-variant'
                        "
                        >{{ t(HINTS[option.key]) }}</span
                    >
                </span>
            </label>
        </div>
    </section>

    <SettingsSection :title="t('import.how.title')" data-import-how>
        <template v-if="source === 'google'">
            <SettingsRow
                icon="download"
                :label="t('import.how.google.open')"
                :description="t('import.how.google.openHint')"
                href="https://takeout.google.com/"
                external
            />
            <SettingsRow
                icon="tune"
                :label="t('import.how.google.format')"
                :description="t('import.how.google.formatHint')"
            />
        </template>
        <template v-else-if="source === 'icloud'">
            <SettingsRow
                icon="download"
                :label="t('import.how.icloud.open')"
                :description="t('import.how.icloud.openHint')"
                href="https://privacy.apple.com/"
                external
            />
            <SettingsRow
                icon="tune"
                :label="t('import.how.icloud.format')"
                :description="t('import.how.icloud.formatHint')"
            />
        </template>
        <SettingsRow
            v-else
            icon="download"
            :label="t('import.how.zip.open')"
            :description="t('import.how.zip.openHint')"
        />
    </SettingsSection>

    <SettingsSection
        :title="t('import.archives.title')"
        :description="
            chosen.length > 1
                ? t('import.archives.total', {
                      n: chosen.length,
                      size: formatBytes(total),
                  })
                : undefined
        "
        :class="{ 'rounded-3xl ring-2 ring-primary': dragging }"
        data-import-archives
    >
        <SettingsRow
            v-for="archive in chosen"
            :key="archive.id"
            icon="folder_zip"
            :label="archive.name"
            :description="
                [
                    formatBytes(archive.size),
                    uploaded.has(archive.id)
                        ? t('import.archives.uploaded')
                        : archive.folder,
                ]
                    .filter((part) => part !== '')
                    .join(' · ')
            "
            class="wrap-anywhere"
            data-archive
        >
            <Button
                variant="ghost"
                size="icon"
                :disabled="sending"
                :aria-label="
                    t('import.archives.remove', { name: archive.name })
                "
                :title="t('import.archives.removeHint')"
                @click="dropArchive(archive)"
            >
                <Icon name="close" :size="20" />
            </Button>
        </SettingsRow>

        <SettingsRow
            v-for="item in going"
            :key="`upload-${item.id}`"
            :icon="item.status === 'error' ? 'error' : 'upload'"
            :label="item.name"
            :destructive="item.status === 'error'"
            class="wrap-anywhere"
            data-upload
            :data-status="item.status"
        >
            <template #description>
                {{ progressText(item) }}
                <span
                    v-if="item.status !== 'error' && item.status !== 'skipped'"
                    class="mt-2 block h-1.5 overflow-hidden rounded-full bg-surface-container-highest"
                    role="progressbar"
                    :aria-label="item.name"
                    :aria-valuenow="percent(item)"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >
                    <span
                        class="block h-full rounded-full bg-primary transition-[width] duration-500"
                        :style="{ width: `${percent(item)}%` }"
                    />
                </span>
            </template>
            <Button
                v-if="item.status === 'error'"
                variant="ghost"
                size="icon"
                :aria-label="t('upload.row.retry', { name: item.name })"
                :title="t('upload.row.retry', { name: item.name })"
                @click="uploads.retry(item.id)"
            >
                <Icon name="refresh" :size="20" />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="t('upload.row.cancel', { name: item.name })"
                :title="t('upload.row.cancel', { name: item.name })"
                @click="dropItem(item)"
            >
                <Icon name="close" :size="20" />
            </Button>
        </SettingsRow>

        <SettingsRow
            icon="add"
            :label="
                dragging ? t('import.archives.drop') : t('import.archives.add')
            "
            :description="t('import.archives.addHint')"
            clickable
            data-action="add-archives"
            @click="input?.click()"
        />
        <SettingsRow
            icon="drive_folder_upload"
            :label="t('import.archives.pick')"
            :description="t('import.archives.pickHint')"
            clickable
            data-action="pick-existing"
            @click="pickOpen = true"
        />
        <input
            ref="input"
            type="file"
            multiple
            accept=".zip,application/zip"
            class="hidden"
            :aria-label="t('import.archives.add')"
            @change="onInput"
        />
    </SettingsSection>

    <ImportNote v-if="refused" tone="warning">
        {{ t('import.archives.refused', { names: refused.names }) }}
        {{
            refused.tgz
                ? t('import.archives.refusedTgz')
                : t('import.archives.refusedHint')
        }}
    </ImportNote>
    <ImportNote v-if="tooBig">
        {{
            t('import.archives.tooBig', {
                needed: formatBytes(tooBig.needed),
                free: formatBytes(tooBig.free),
            })
        }}
        <!-- Google spreads a photo and its information over the parts. -->
        {{
            source !== 'google' && tooBig.several
                ? t('import.archives.oneByOne')
                : ''
        }}
    </ImportNote>
    <ImportNote v-if="failure ?? error">{{
        t(reasonKey(failure ?? error))
    }}</ImportNote>

    <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-3">
        <p
            v-if="uploading"
            class="min-w-0 flex-1 basis-56 px-1 type-body-medium text-on-surface-variant"
            role="status"
        >
            {{ t('import.archives.wait') }}
        </p>
        <Button
            :disabled="chosen.length === 0 || uploading || sending"
            data-action="check-archives"
            @click="check"
        >
            <Icon
                v-if="sending"
                name="progress_activity"
                :size="20"
                class="animate-spin"
            />
            {{ t('import.archives.check') }}
        </Button>
    </div>

    <SettingsSection
        v-if="past.length"
        :title="t('import.past.title')"
        data-import-past
    >
        <SettingsRow
            v-for="item in past"
            :key="item.id"
            :icon="
                item.failed > 0 || item.status === 'failed'
                    ? 'error'
                    : 'history'
            "
            :label="t(NAMES[item.source])"
            :description="pastText(item)"
            clickable
            @click="emit('look', item.id)"
        />
    </SettingsSection>

    <PickArchivesDialog
        v-model:open="pickOpen"
        :chosen="chosen.map((archive) => archive.id)"
        @pick="pick"
    />
</template>
