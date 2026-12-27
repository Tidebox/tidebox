<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import {
    destroy as dismissRoute,
    list as listRoute,
    open as openRoute,
    status as statusRoute,
} from '@/actions/App/Http/Controllers/Settings/BackupFilesController';
import { index as backupsRoute } from '@/actions/App/Http/Controllers/Settings/BackupsController';
import BackupBrowser from '@/components/backups/BackupBrowser.vue';
import BackupErrorNote from '@/components/backups/BackupErrorNote.vue';
import { actionError } from '@/components/backups/errors';
import RecoveryCard from '@/components/backups/RecoveryCard.vue';
import type {
    ActionError,
    DestinationKind,
    RecoverStatus,
    RecoverySource,
} from '@/components/backups/types';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDateTime, formatRelative } from '@/composables/useFormat';

/**
 * Settings > Backups > Recover files (docs/backups.md): choose a backup,
 * look through one's own files as they were then, tick what is needed; it
 * comes back in a new folder. The backup service reads the backups, so
 * opening one and recovering are followed by asking how they go on.
 */
const props = defineProps<{
    destinations: RecoverySource[];
    status: RecoverStatus;
}>();

const { t } = useI18n();

const KIND_ICONS: Record<DestinationKind, string> = {
    disk: 'hard_drive',
    sftp: 'dns',
    s3: 'cloud',
};

/** Backups shown before "Show all". */
const SHOWN = 8;

const status = shallowRef<RecoverStatus>(props.status);
const sourceId = ref<number | null>(
    (props.destinations.find((d) => d.backups?.length) ?? props.destinations[0])
        ?.id ?? null,
);
const source = computed(
    () => props.destinations.find((d) => d.id === sourceId.value) ?? null,
);
const showAll = ref(false);
const backups = computed(() => source.value?.backups ?? []);
const shownBackups = computed(() =>
    showAll.value ? backups.value : backups.value.slice(0, SHOWN),
);

function chooseSource(value: unknown): void {
    sourceId.value = Number(value);
    showAll.value = false;
    wanted.value = null;
    error.value = null;
}

// ── What the page waits for ─────────────────────────────────────────────────
type Wanted = (
    | { step: 'list' }
    | { step: 'open'; id: string; time: string }
) & {
    /** The server's name for this request, once it has answered. */
    request?: string;
};

const wanted = shallowRef<Wanted | null>(null);
const opened = shallowRef<{ id: string; time: string } | null>(null);
const error = ref<ActionError | null>(null);

const reading = computed(() => status.value.reading);
const recovery = computed(() => status.value.recovery);
const activity = computed(() => status.value.activity);
const recovering = computed(
    () =>
        recovery.value?.state === 'queued' ||
        recovery.value?.state === 'running',
);
/** Stopped, but the service is still putting its last files away. */
const ending = computed(
    () =>
        recovery.value?.state === 'failed' &&
        activity.value.state === 'running' &&
        activity.value.progress?.kind === 'recover',
);

let timer: ReturnType<typeof setTimeout> | undefined;
let stopped = false;
/** Counts the answers to what was asked here: an older poll is dropped. */
let asked = 0;

function schedule(): void {
    clearTimeout(timer);

    if (
        !stopped &&
        (wanted.value !== null || recovering.value || ending.value)
    ) {
        timer = setTimeout(poll, 1500);
    }
}

function take(next: RecoverStatus): void {
    status.value = next;
    settle();
    schedule();
}

/** The answer to something asked from this page. */
function answered(next: RecoverStatus): void {
    asked++;
    take(next);
}

/** The answer to look() or openBackup(): what to wait for. */
function waitFor(next: RecoverStatus): void {
    if (wanted.value !== null) {
        wanted.value = { ...wanted.value, request: next.reading?.id ?? '' };
    }

    answered(next);
}

async function poll(): Promise<void> {
    const before = asked;

    try {
        const response = await axios.get<RecoverStatus>(statusRoute.url());

        if (!stopped && before === asked) {
            take(response.data);
        }
    } catch {
        // Asked again at the next tick.
        schedule();
    }
}

/** What the page waited for has come, or failed. */
function settle(): void {
    const goal = wanted.value;
    const now = reading.value;

    if (goal === null || goal.request === undefined) {
        return;
    }

    if (now?.id !== goal.request) {
        // Asked for something else from another tab, or forgotten.
        wanted.value = null;
        error.value = { code: 'replaced', message: '' };
    } else if (now.state === 'failed') {
        wanted.value = null;
        error.value = {
            code: now.code ?? 'failed',
            message: now.code === 'failed' ? (now.error ?? '') : '',
        };
    } else if (now.state === 'done') {
        wanted.value = null;

        if (goal.step === 'open') {
            show(goal);
        } else {
            router.reload({ only: ['destinations'] });
        }
    }
}

const waitText = computed(() => {
    const now = reading.value;

    if (now?.state === 'queued') {
        if (
            activity.value.state === 'running' &&
            activity.value.progress?.kind !== 'recover'
        ) {
            return t('backup.recover.waiting');
        }

        if (Date.now() - Date.parse(now.since) > 120_000) {
            return t('backup.recover.stuck');
        }
    }

    return wanted.value?.step === 'list'
        ? t('backup.recover.looking')
        : t('backup.recover.opening');
});

onMounted(schedule);
onBeforeUnmount(() => {
    stopped = true;
    clearTimeout(timer);
});

// ── Steps ───────────────────────────────────────────────────────────────────
const top = ref<HTMLElement | null>(null);

function show(backup: { id: string; time: string }): void {
    opened.value = { id: backup.id, time: backup.time };
    error.value = null;
}

async function look(): Promise<void> {
    if (sourceId.value === null || wanted.value !== null) {
        return;
    }

    wanted.value = { step: 'list' };
    error.value = null;

    try {
        const response = await axios.post<RecoverStatus>(listRoute.url(), {
            destination: sourceId.value,
        });
        waitFor(response.data);
    } catch (failure) {
        wanted.value = null;
        error.value = actionError(failure);
    }
}

async function openBackup(backup: { id: string; time: string }): Promise<void> {
    if (sourceId.value === null || wanted.value !== null) {
        return;
    }

    wanted.value = { step: 'open', id: backup.id, time: backup.time };
    error.value = null;

    try {
        const response = await axios.post<{
            open: boolean;
            status: RecoverStatus;
        }>(openRoute.url(), {
            destination: sourceId.value,
            backup: backup.id,
        });

        if (response.data.open) {
            wanted.value = null;
            show(backup);
        }

        waitFor(response.data.status);
    } catch (failure) {
        wanted.value = null;
        error.value = actionError(failure);
    }
}

function reopen(): void {
    const backup = opened.value;
    opened.value = null;

    if (backup) {
        void openBackup(backup);
    }
}

async function onStarted(next: RecoverStatus): Promise<void> {
    answered(next);
    await nextTick();
    top.value?.scrollIntoView({ block: 'start', behavior: 'smooth' });
}

const dismissing = ref(false);

async function dismiss(): Promise<void> {
    if (dismissing.value) {
        return;
    }

    dismissing.value = true;

    try {
        const response = await axios.delete<RecoverStatus>(dismissRoute.url());
        answered(response.data);
    } catch {
        // The card stays; the button can be pressed again.
    } finally {
        dismissing.value = false;
    }
}
</script>

<template>
    <Head :title="t('backup.recover.title')" />

    <div ref="top" class="scroll-mt-4">
        <Link
            :href="backupsRoute.url()"
            class="mb-2 -ml-1 inline-flex items-center gap-2 rounded-full py-1.5 ps-2 pe-4 type-label-large text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
            data-action="back"
        >
            <Icon name="arrow_back" :size="18" />
            {{ t('backup.recover.back') }}
        </Link>
        <SettingsHeader
            :title="t('backup.recover.title')"
            :description="t('backup.recover.description')"
        />
    </div>

    <RecoveryCard
        v-if="recovery"
        :recovery="recovery"
        :activity="activity"
        :busy="dismissing"
        @dismiss="dismiss"
    />

    <SettingsSection v-if="!source" padded>
        <p class="type-body-medium text-on-surface-variant" data-recover="none">
            {{ t('backup.recover.none') }}
        </p>
    </SettingsSection>

    <BackupBrowser
        v-else-if="opened"
        :destination-id="source.id"
        :backup="opened"
        :recovering="recovering"
        @change="opened = null"
        @closed="reopen"
        @started="onStarted"
    />

    <template v-else>
        <SettingsSection
            v-if="destinations.length > 1"
            :title="t('backup.recover.where')"
            padded
        >
            <Select
                :model-value="String(source.id)"
                :disabled="wanted !== null"
                @update:model-value="chooseSource"
            >
                <SelectTrigger
                    class="w-full"
                    :aria-label="t('backup.recover.where')"
                    data-recover-source
                >
                    <SelectValue>
                        <span class="flex min-w-0 items-center gap-3">
                            <Icon :name="KIND_ICONS[source.kind]" :size="20" />
                            <span class="truncate">{{ source.name }}</span>
                        </span>
                    </SelectValue>
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="destination in destinations"
                        :key="destination.id"
                        :value="String(destination.id)"
                    >
                        {{ destination.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </SettingsSection>

        <BackupErrorNote
            v-if="error"
            :code="error.code"
            :message="error.message"
        />

        <SettingsSection
            :title="t('backup.recover.choose')"
            :description="
                backups.length ? t('backup.recover.chooseHint') : undefined
            "
            data-recover="backups"
        >
            <template v-if="source.backups !== null" #action>
                <Button
                    variant="ghost"
                    size="icon"
                    :disabled="wanted !== null"
                    :title="t('backup.recover.refresh')"
                    :aria-label="t('backup.recover.refresh')"
                    data-action="refresh-backups"
                    @click="look"
                >
                    <Icon
                        name="refresh"
                        :size="20"
                        :class="{ 'animate-spin': wanted?.step === 'list' }"
                    />
                </Button>
            </template>

            <button
                v-for="backup in shownBackups"
                :key="backup.id"
                type="button"
                class="flex min-h-14 w-full items-center gap-4 px-5 py-3 text-start transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none focus-visible:ring-inset enabled:hover:bg-on-surface/8 disabled:cursor-default"
                :class="{
                    'opacity-50':
                        wanted !== null &&
                        !(wanted.step === 'open' && wanted.id === backup.id),
                }"
                :disabled="wanted !== null"
                data-settings-row
                data-backup
                @click="openBackup(backup)"
            >
                <Icon
                    :name="
                        wanted?.step === 'open' && wanted.id === backup.id
                            ? 'progress_activity'
                            : 'history'
                    "
                    :size="22"
                    class="shrink-0 text-on-surface-variant"
                    :class="{
                        'animate-spin':
                            wanted?.step === 'open' && wanted.id === backup.id,
                    }"
                />
                <span class="grid min-w-0 flex-1 gap-0.5">
                    <span
                        class="type-body-large text-on-surface first-letter:uppercase"
                        >{{
                            formatDateTime(backup.time, {
                                weekday: 'long',
                                day: 'numeric',
                                month: 'long',
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit',
                            })
                        }}</span
                    >
                    <span
                        class="type-body-medium text-on-surface-variant"
                        :aria-live="
                            wanted?.step === 'open' && wanted.id === backup.id
                                ? 'polite'
                                : undefined
                        "
                        >{{
                            wanted?.step === 'open' && wanted.id === backup.id
                                ? waitText
                                : formatRelative(backup.time)
                        }}</span
                    >
                </span>
                <Icon
                    name="chevron_right"
                    :size="22"
                    class="shrink-0 text-on-surface-variant"
                />
            </button>
            <div
                v-if="backups.length > shownBackups.length"
                class="border-t border-outline-variant/60 p-2 text-center"
            >
                <Button variant="text" @click="showAll = true">
                    {{ t('backup.recover.all', { n: backups.length }) }}
                </Button>
            </div>

            <div
                v-if="backups.length === 0"
                class="flex flex-wrap items-center justify-between gap-3 p-5"
            >
                <p
                    class="min-w-0 flex-1 basis-52 type-body-medium text-on-surface-variant"
                    aria-live="polite"
                >
                    {{
                        wanted?.step === 'list'
                            ? waitText
                            : source.backups === null
                              ? t('backup.recover.unknown')
                              : t('backup.recover.empty')
                    }}
                </p>
                <Button
                    v-if="source.backups === null"
                    :disabled="wanted !== null"
                    data-action="look"
                    @click="look"
                >
                    <Icon
                        :name="wanted ? 'progress_activity' : 'search'"
                        :size="20"
                        :class="{ 'animate-spin': wanted }"
                    />
                    {{ t('backup.recover.look') }}
                </Button>
            </div>
        </SettingsSection>
    </template>
</template>
