<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios, { isAxiosError } from 'axios';
import { computed, nextTick, ref, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    destroy,
    download,
    store,
} from '@/actions/App/Http/Controllers/Settings/BackupsController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useCopyText } from '@/composables/useCopyText';
import {
    formatBytes,
    formatDateTime,
    formatRelative,
} from '@/composables/useFormat';
import { confirmation } from '@/routes/password';
import { store as confirmStore } from '@/routes/password/confirm';

/**
 * Settings > Backups: the state of the three parts of the backup (database
 * dump, off-machine copy, integrity check), what the host's backup has to
 * include, and the dumps on the server with Download and Delete.
 */
interface Dump {
    name: string;
    bytes: number;
    created_at: string;
    label: string | null;
    counts: Record<string, number> | null;
    sha256: string | null;
}

interface LastRun {
    status?: 'ok' | 'failed';
    finished_at?: string | null;
    error?: string | null;
    reason?: string | null;
    name?: string | null;
}

interface Status {
    dump: {
        state: 'ok' | 'failed' | 'stale' | 'never';
        last_run: LastRun | null;
        last_ok_at: string | null;
        last_ok_name: string | null;
        count: number;
        bytes: number;
    };
    external: {
        state: 'ok' | 'stale' | 'missing' | 'unconfigured';
        path: string | null;
        at: string | null;
    };
    check: {
        state: 'ok' | 'problems' | 'error' | 'never' | 'overdue';
        at: string | null;
        ok: boolean | null;
        error: string | null;
        integrity: number;
        counts: Record<string, number>;
        mode: { checksums: boolean; orphans: boolean };
    };
    stale_after_hours: number;
    alert: 'failed' | 'stale' | null;
}

const props = defineProps<{
    dumps: Dump[];
    status: Status;
    paths: {
        backups: string;
        blobs: string | null;
        thumbs: string | null;
        blob_disk: string;
    };
    keep: number;
    supported: boolean;
}>();

const { t } = useI18n();

// ── Status rows ─────────────────────────────────────────────────────────────
type Tone = 'ok' | 'warn' | 'bad' | 'off';

interface Row {
    key: string;
    icon: string;
    title: string;
    state: string;
    tone: Tone;
    headline: string;
    headlineTitle?: string;
    lines: { text: string; mono?: boolean }[];
}

function when(iso: string | null | undefined): string {
    return iso ? formatRelative(iso) : '';
}

const dumpRow = computed<Row>(() => {
    const dump = props.status.dump;
    const hours = props.status.stale_after_hours;
    const lastRun = dump.last_run;
    const lines: Row['lines'] = [];
    let headline: string;
    let headlineTitle: string | undefined;

    switch (dump.state) {
        case 'failed':
            headline = t('backup.status.dump.failed', {
                when: when(lastRun?.finished_at),
            });
            headlineTitle = formatDateTime(lastRun?.finished_at ?? null);

            if (lastRun?.error) {
                lines.push({ text: lastRun.error, mono: true });
            }

            lines.push({
                text: dump.last_ok_at
                    ? t('backup.status.dump.lastOk', {
                          when: formatDateTime(dump.last_ok_at),
                      })
                    : t('backup.status.dump.noneOk'),
            });
            break;
        case 'stale':
            headline = t('backup.status.dump.stale', {
                when: when(dump.last_ok_at),
                hours,
            });
            headlineTitle = formatDateTime(dump.last_ok_at);
            break;
        case 'never':
            headline = t('backup.status.dump.never');
            break;
        default:
            headline = t('backup.status.dump.ok', {
                when: when(dump.last_ok_at),
            });
            headlineTitle = formatDateTime(dump.last_ok_at);
    }

    lines.push({
        text: t(
            'backup.status.dump.detail',
            { n: dump.count, size: formatBytes(dump.bytes) },
            dump.count,
        ),
    });

    return {
        key: 'dump',
        icon: 'database',
        title: t('backup.status.dump.title'),
        state: dump.state,
        tone:
            dump.state === 'ok'
                ? 'ok'
                : dump.state === 'failed'
                  ? 'bad'
                  : 'warn',
        headline,
        headlineTitle,
        lines,
    };
});

const externalRow = computed<Row>(() => {
    const external = props.status.external;
    const hours = props.status.stale_after_hours;
    const lines: Row['lines'] = [];
    let headline: string;

    switch (external.state) {
        case 'ok':
            headline = t('backup.status.external.ok', {
                when: when(external.at),
            });
            break;
        case 'stale':
            headline = t('backup.status.external.stale', {
                when: when(external.at),
                hours,
            });
            break;
        case 'missing':
            headline = t('backup.status.external.missing');
            break;
        default:
            headline = t('backup.status.external.unconfigured');
    }

    if (external.path) {
        lines.push({
            text: t('backup.status.external.marker', { path: external.path }),
            mono: true,
        });
    }

    return {
        key: 'external',
        icon: 'cloud_sync',
        title: t('backup.status.external.title'),
        state: external.state,
        tone:
            external.state === 'ok'
                ? 'ok'
                : external.state === 'unconfigured'
                  ? 'off'
                  : 'warn',
        headline,
        headlineTitle: external.at ? formatDateTime(external.at) : undefined,
        lines,
    };
});

const checkRow = computed<Row>(() => {
    const check = props.status.check;
    const lines: Row['lines'] = [];
    let headline: string;

    switch (check.state) {
        case 'problems':
            headline = t(
                'backup.status.check.problems',
                { n: check.integrity, when: when(check.at) },
                check.integrity,
            );
            lines.push({ text: t('backup.status.check.problemsHint') });
            break;
        case 'error':
            headline = t('backup.status.check.error', { when: when(check.at) });

            if (check.error) {
                lines.push({ text: check.error, mono: true });
            }

            break;
        case 'never':
            headline = t('backup.status.check.never');
            break;
        case 'overdue':
            headline = t('backup.status.check.overdue', {
                when: when(check.at),
            });
            break;
        default:
            headline = t('backup.status.check.ok', { when: when(check.at) });
    }

    if (check.state !== 'never' && check.counts.files !== undefined) {
        const detail = t('backup.status.check.detail', {
            files: check.counts.files ?? 0,
            versions: check.counts.versions ?? 0,
        });

        lines.push({
            text: check.mode.checksums
                ? `${detail} · ${t('backup.status.check.checksums')}`
                : detail,
        });
    }

    return {
        key: 'check',
        icon: 'verified_user',
        title: t('backup.status.check.title'),
        state: check.state,
        tone:
            check.state === 'ok'
                ? 'ok'
                : check.state === 'problems'
                  ? 'bad'
                  : 'warn',
        headline,
        headlineTitle: check.at ? formatDateTime(check.at) : undefined,
        lines,
    };
});

const rows = computed(() => [dumpRow.value, externalRow.value, checkRow.value]);

const toneClasses: Record<Tone, { icon: string; tile: string }> = {
    ok: {
        icon: 'bg-primary-container text-on-primary-container',
        tile: 'bg-primary-container text-on-primary-container',
    },
    warn: {
        icon: 'bg-tertiary-container text-on-tertiary-container',
        tile: 'bg-tertiary-container text-on-tertiary-container',
    },
    bad: {
        icon: 'bg-error-container text-on-error-container',
        tile: 'bg-error-container text-on-error-container',
    },
    off: {
        icon: 'bg-surface-container-highest text-on-surface-variant',
        tile: 'bg-surface-container-high text-on-surface-variant',
    },
};

// ── Hero: the whole backup in one line ──────────────────────────────────────
const hero = computed<{
    tone: Exclude<Tone, 'off'>;
    icon: string;
    title: string;
    hint: string | null;
}>(() => {
    if (props.status.alert === 'failed') {
        return {
            tone: 'bad',
            icon: 'error',
            title: t('backup.alert.failed'),
            hint: t('backup.alert.failedHint'),
        };
    }

    if (props.status.alert === 'stale') {
        return {
            tone: 'warn',
            icon: 'schedule',
            title: t('backup.alert.stale'),
            hint: t('backup.alert.staleHint'),
        };
    }

    // No alert, yet a part may still need a look (an overdue or unfinished
    // integrity check): say so rather than claim all is well.
    if (rows.value.some((row) => row.tone === 'warn' || row.tone === 'bad')) {
        return {
            tone: 'warn',
            icon: 'warning',
            title: t('backup.hero.attention'),
            hint: t('backup.hero.attentionHint'),
        };
    }

    return {
        tone: 'ok',
        icon: 'cloud_done',
        title: t('backup.hero.ok'),
        hint: null,
    };
});

// ── Results of the actions ──────────────────────────────────────────────────
interface BackupResult {
    ok: boolean;
    code: string;
    name?: string;
    bytes?: number;
    message?: string;
}

function resultFrom(flash: unknown): BackupResult | null {
    const value = (flash as Record<string, unknown> | undefined)?.backupResult;

    if (typeof value !== 'object' || value === null) {
        return null;
    }

    const result = value as Partial<BackupResult>;

    return typeof result.ok === 'boolean' && typeof result.code === 'string'
        ? (result as BackupResult)
        : null;
}

const ERROR_CODES = [
    'busy',
    'unsupported',
    'dump_failed',
    'write_failed',
    'delete_failed',
] as const;

function errorMessage(code: string): string {
    return (ERROR_CODES as readonly string[]).includes(code)
        ? t(`backup.errors.${code}`)
        : t('backup.errors.generic');
}

// ── Run now ─────────────────────────────────────────────────────────────────
const running = ref(false);

function runNow(): void {
    if (running.value || !props.supported) {
        return;
    }

    running.value = true;

    router.post(
        store.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: (response) => {
                const result = resultFrom(response.flash);

                if (result?.ok) {
                    toast.success(
                        t('backup.run.done', {
                            size: formatBytes(result.bytes ?? 0),
                        }),
                    );
                } else if (result) {
                    toast.error(errorMessage(result.code));
                }
            },
            onFinish: () => {
                running.value = false;
            },
        },
    );
}

// ── Delete ──────────────────────────────────────────────────────────────────
const deleteTarget = shallowRef<Dump | null>(null);
const deleteOpen = ref(false);
const deleting = ref(false);

function askDelete(dump: Dump): void {
    deleteTarget.value = dump;
    deleteOpen.value = true;
}

function confirmDelete(): void {
    const dump = deleteTarget.value;

    if (!dump || deleting.value) {
        return;
    }

    deleting.value = true;

    router.delete(destroy.url(dump.name), {
        preserveScroll: true,
        onSuccess: (response) => {
            const result = resultFrom(response.flash);

            if (result && !result.ok) {
                toast.error(errorMessage(result.code));

                return;
            }

            toast.success(t('backup.delete.done'));
            deleteOpen.value = false;
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
}

// ── Download (behind a fresh password confirmation) ─────────────────────────
const passwordOpen = ref(false);
const passwordTarget = shallowRef<Dump | null>(null);
const password = ref('');
const passwordError = ref<string | null>(null);
const confirming = ref(false);
const passwordInput = ref<InstanceType<typeof PasswordInput> | null>(null);

function startDownload(dump: Dump): void {
    // A plain navigation: the response is an attachment, so the page stays.
    // Should the confirmation have expired meanwhile, the server sends the
    // browser to its own confirmation page instead.
    window.location.assign(download.url(dump.name));
}

async function requestDownload(dump: Dump): Promise<void> {
    try {
        const response = await axios.get<{ confirmed?: boolean }>(
            confirmation.url(),
        );

        if (response.data?.confirmed === true) {
            startDownload(dump);

            return;
        }
    } catch {
        // Unknown: ask for the password, which settles it either way.
    }

    passwordTarget.value = dump;
    password.value = '';
    passwordError.value = null;
    passwordOpen.value = true;

    await nextTick();
    passwordInput.value?.focus();
}

async function confirmAndDownload(): Promise<void> {
    const dump = passwordTarget.value;

    if (!dump || confirming.value || password.value === '') {
        return;
    }

    confirming.value = true;
    passwordError.value = null;

    try {
        await axios.post(
            confirmStore.url(),
            { password: password.value },
            { headers: { Accept: 'application/json' } },
        );

        passwordOpen.value = false;
        password.value = '';
        startDownload(dump);
    } catch (error) {
        passwordError.value =
            isAxiosError(error) && error.response?.status === 422
                ? t('backup.password.wrong')
                : t('backup.password.error');
    } finally {
        confirming.value = false;
    }
}

// ── Paths ───────────────────────────────────────────────────────────────────
const { copyText, copiedKey } = useCopyText();

const requiredPaths = computed(() => {
    const list: { key: string; label: string; path: string }[] = [];

    if (props.paths.blobs) {
        list.push({
            key: 'blobs',
            label: t('backup.coverage.blobs'),
            path: props.paths.blobs,
        });
    }

    list.push({
        key: 'backups',
        label: t('backup.coverage.backups'),
        path: props.paths.backups,
    });

    return list;
});

// ── List ────────────────────────────────────────────────────────────────────
function labelOf(dump: Dump): string | null {
    if (!dump.label) {
        return null;
    }

    return dump.label === 'manual' || dump.label === 'predeploy'
        ? t(`backup.list.labels.${dump.label}`)
        : dump.label;
}

function rowsOf(dump: Dump): string | null {
    const counts = dump.counts;

    if (!counts || counts.files === undefined) {
        return null;
    }

    return t('backup.list.rows', {
        files: counts.files ?? 0,
        versions: counts.file_versions ?? 0,
        shares: counts.shares ?? 0,
    });
}
</script>

<template>
    <Head :title="t('backup.title')" />

    <SettingsHeader
        :title="t('backup.title')"
        :description="t('backup.description')"
    />

    <!-- Status panel: the overall state, the three parts, Run now -->
    <section
        class="grid gap-5 rounded-3xl bg-surface-container-low p-5 sm:p-6"
        data-backups="status"
        :data-tone="hero.tone"
    >
        <div
            class="flex items-start gap-4"
            :role="status.alert ? 'alert' : undefined"
            :data-alert="status.alert ?? undefined"
        >
            <span
                class="flex size-14 shrink-0 items-center justify-center rounded-full"
                :class="toneClasses[hero.tone].icon"
                aria-hidden="true"
            >
                <Icon :name="hero.icon" fill :size="28" />
            </span>
            <div class="grid min-w-0 flex-1 gap-1 pt-1">
                <p class="type-title-large text-on-surface">
                    {{ hero.title }}
                </p>
                <p
                    class="type-body-medium wrap-anywhere text-on-surface-variant"
                    :title="dumpRow.headlineTitle"
                >
                    {{ dumpRow.headline }}
                </p>
                <p v-if="hero.hint" class="type-body-medium text-on-surface">
                    {{ hero.hint }}
                </p>
            </div>
        </div>

        <!-- The three parts: dump, off-machine copy, integrity check -->
        <ul
            class="grid gap-2 sm:grid-cols-3"
            :aria-label="t('backup.status.title')"
            data-backups="parts"
        >
            <li
                v-for="row in rows"
                :key="row.key"
                class="grid min-w-0 content-start gap-1.5 rounded-2xl p-4"
                :class="toneClasses[row.tone].tile"
                :data-status-row="row.key"
                :data-state="row.state"
            >
                <div class="flex items-center gap-2">
                    <Icon
                        :name="row.icon"
                        :size="22"
                        class="shrink-0"
                        aria-hidden="true"
                    />
                    <span class="ms-auto type-label-medium">
                        {{ t(`backup.status.states.${row.state}`) }}
                    </span>
                </div>
                <p class="type-title-small">{{ row.title }}</p>
                <p
                    class="type-body-small wrap-anywhere"
                    :title="row.headlineTitle"
                >
                    {{ row.headline }}
                </p>
                <p
                    v-for="(line, index) in row.lines"
                    :key="index"
                    class="type-body-small wrap-anywhere opacity-85"
                    :class="{
                        'mt-0.5 max-h-28 overflow-y-auto rounded-xl bg-surface-container-lowest/70 px-2.5 py-2 font-mono break-all text-on-surface opacity-100':
                            line.mono,
                    }"
                >
                    {{ line.text }}
                </p>
            </li>
        </ul>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <Button
                size="lg"
                class="w-full sm:w-auto"
                :disabled="running || !supported"
                data-action="run-backup"
                @click="runNow"
            >
                <Icon
                    :name="running ? 'progress_activity' : 'backup'"
                    :size="20"
                    :class="{ 'animate-spin': running }"
                />
                {{ running ? t('backup.run.running') : t('backup.run.button') }}
            </Button>
            <p
                class="min-w-0 flex-1 basis-56 type-body-small text-on-surface-variant"
            >
                {{
                    supported
                        ? t('backup.run.hint')
                        : t('backup.run.unsupported')
                }}
            </p>
        </div>
    </section>

    <!-- The dumps on the server -->
    <SettingsSection
        :title="t('backup.list.title')"
        :description="
            keep > 0
                ? t('backup.list.keep', { keep })
                : t('backup.list.keepAll')
        "
        :padded="!dumps.length"
        data-backups="list"
    >
        <template v-if="dumps.length">
            <div
                v-for="dump in dumps"
                :key="dump.name"
                class="flex items-center gap-3 py-2.5 ps-5 pe-3 sm:gap-4"
                data-settings-row
                data-dump
                :data-name="dump.name"
            >
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-container-highest text-on-surface-variant max-sm:hidden"
                    aria-hidden="true"
                >
                    <Icon name="database" :size="20" />
                </span>
                <div class="grid min-w-0 flex-1 gap-0.5">
                    <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span
                            class="type-body-large text-on-surface"
                            :title="dump.name"
                        >
                            {{ formatDateTime(dump.created_at) }}
                        </span>
                        <span
                            v-if="labelOf(dump)"
                            class="rounded-full bg-secondary-container px-2.5 py-0.5 type-label-small text-on-secondary-container"
                        >
                            {{ labelOf(dump) }}
                        </span>
                    </p>
                    <p class="type-body-medium text-on-surface-variant">
                        <span class="text-on-surface">
                            {{ formatBytes(dump.bytes) }}
                        </span>
                        · {{ formatRelative(dump.created_at) }}
                    </p>
                    <p
                        v-if="rowsOf(dump)"
                        class="truncate type-body-small text-on-surface-variant"
                    >
                        {{ rowsOf(dump) }}
                    </p>
                </div>
                <div class="flex shrink-0 items-center">
                    <Button
                        variant="ghost"
                        size="icon"
                        :title="t('backup.list.download', { name: dump.name })"
                        :aria-label="
                            t('backup.list.download', { name: dump.name })
                        "
                        data-action="download-dump"
                        @click="requestDownload(dump)"
                    >
                        <Icon name="download" :size="20" />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="text-error"
                        :title="t('backup.list.delete', { name: dump.name })"
                        :aria-label="
                            t('backup.list.delete', { name: dump.name })
                        "
                        data-action="delete-dump"
                        @click="askDelete(dump)"
                    >
                        <Icon name="delete" :size="20" />
                    </Button>
                </div>
            </div>
        </template>
        <div v-else class="grid justify-items-center gap-1 py-6 text-center">
            <span
                class="mb-2 flex size-14 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                aria-hidden="true"
            >
                <Icon name="backup" :size="28" />
            </span>
            <p class="type-title-medium text-on-surface">
                {{ t('backup.list.empty') }}
            </p>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{ t('backup.list.emptyHint') }}
            </p>
        </div>
    </SettingsSection>

    <!-- What is backed up where -->
    <SettingsSection
        :title="t('backup.coverage.title')"
        data-backups="coverage"
    >
        <SettingsRow
            icon="database"
            :label="t('backup.status.dump.title')"
            :description="t('backup.coverage.dumpHas')"
        />
        <SettingsRow icon="folder_zip" :label="t('backup.coverage.files')">
            <template #description>
                {{ t('backup.coverage.dumpLacks') }}
                <span v-if="!paths.blobs" class="mt-1 block">
                    {{
                        t('backup.coverage.noLocal', { disk: paths.blob_disk })
                    }}
                </span>
            </template>
        </SettingsRow>
        <SettingsRow
            icon="key"
            :label="t('backup.coverage.appKeyTitle')"
            :description="t('backup.coverage.appKey')"
        />
    </SettingsSection>

    <!-- The folders the host's backup has to include -->
    <SettingsSection
        :title="t('backup.coverage.pathsTitle')"
        :description="t('backup.coverage.paths')"
        data-backups="paths"
    >
        <SettingsRow
            v-for="item in requiredPaths"
            :key="item.key"
            icon="folder"
            :label="item.label"
            :data-path="item.key"
        >
            <template #description>
                <span class="type-body-small font-mono break-all">
                    {{ item.path }}
                </span>
            </template>
            <Button
                variant="ghost"
                size="icon"
                :title="t('backup.coverage.copy')"
                :aria-label="t('backup.coverage.copy')"
                @click="copyText(item.key, item.path)"
            >
                <Icon
                    :name="copiedKey === item.key ? 'check' : 'content_copy'"
                    :size="20"
                />
                <span class="sr-only" aria-live="polite">
                    {{
                        copiedKey === item.key
                            ? t('backup.coverage.copied')
                            : ''
                    }}
                </span>
            </Button>
        </SettingsRow>
        <SettingsRow
            v-if="paths.thumbs"
            icon="photo_library"
            :label="t('backup.coverage.thumbs')"
            data-path="thumbs"
        >
            <template #description>
                <span class="type-body-small font-mono break-all">
                    {{ paths.thumbs }}
                </span>
            </template>
        </SettingsRow>
    </SettingsSection>

    <!-- Confirm: delete one dump -->
    <ConfirmDialog
        v-model:open="deleteOpen"
        destructive
        icon="delete"
        :busy="deleting"
        :title="t('backup.delete.title')"
        :description="
            t('backup.delete.description', { name: deleteTarget?.name ?? '' })
        "
        :confirm-label="
            deleting ? t('backup.delete.deleting') : t('backup.delete.confirm')
        "
        :confirm-attrs="{ 'data-action': 'confirm' }"
        @confirm="confirmDelete"
    />

    <!-- Password before a download -->
    <Dialog v-model:open="passwordOpen">
        <DialogContent class="sm:max-w-[28rem]">
            <form class="grid gap-6" @submit.prevent="confirmAndDownload">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="lock" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{
                            t('backup.password.title')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{ t('backup.password.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>
                <div class="grid gap-2">
                    <Label for="backup-password">
                        {{ t('backup.password.label') }}
                    </Label>
                    <PasswordInput
                        id="backup-password"
                        ref="passwordInput"
                        v-model="password"
                        name="password"
                        autocomplete="current-password"
                        required
                    />
                    <InputError :message="passwordError ?? undefined" />
                </div>
                <DialogFooter>
                    <DialogClose as-child>
                        <Button
                            type="button"
                            variant="text"
                            :disabled="confirming"
                        >
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="confirming || password === ''"
                        data-action="confirm-download"
                    >
                        <Icon
                            :name="
                                confirming ? 'progress_activity' : 'download'
                            "
                            :size="18"
                            :class="{ 'animate-spin': confirming }"
                        />
                        {{
                            confirming
                                ? t('backup.password.confirming')
                                : t('backup.password.confirm')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
