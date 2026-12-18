<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { index as peopleIndex } from '@/actions/App/Http/Controllers/Photos/PeopleController';
import {
    check,
    reset,
    update,
} from '@/actions/App/Http/Controllers/Settings/IntelligenceController';
import Icon from '@/components/Icon.vue';
import MlHistoryChart from '@/components/settings/MlHistoryChart.vue';
import type { HistoryPoint } from '@/components/settings/MlHistoryChart.vue';
import {
    SETUP_SHELLS,
    dockerCommands,
    setupCommands,
} from '@/components/settings/mlSetup';
import type { SetupPaths, SetupShell } from '@/components/settings/mlSetup';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { useCopyText } from '@/composables/useCopyText';

type TaskKey = 'clip' | 'ocr' | 'faces';
type ServiceState =
    | 'disabled'
    | 'ok'
    | 'unreachable'
    | 'unauthorized'
    | 'incompatible'
    | 'resting';

type Task = {
    key: TaskKey;
    /** Allowed on this instance (TIDEBOX_ML_TASKS). */
    allowed: boolean;
    enabled: boolean;
    /** State in the service; null when the service did not answer. */
    service: 'available' | 'missing_models' | 'not_built' | null;
    phase: string | null;
    counts: {
        done: number;
        failed: number;
        pending: number;
        /** Analysed in the last hour: the pace of the estimate. */
        last_hour: number;
    };
};

const props = defineProps<{
    service: {
        state: ServiceState;
        version: string | null;
        host: string | null;
    };
    paused: boolean;
    photos: number;
    tasks: Task[];
    /** An admin: sees where the service runs and how to set it up. */
    admin: boolean;
    /** Paths and shell for the setup commands; null once configured, and for members. */
    setup: (SetupPaths & { shell: SetupShell }) | null;
    /** Photos analysed per hour and task, last 30 days (UTC hours). */
    history: HistoryPoint[];
}>();

const { t, n, locale } = useI18n();

const TASK_ICONS: Record<TaskKey, string> = {
    clip: 'image_search',
    ocr: 'document_scanner',
    faces: 'face',
};

// ── Setup (service not configured) ─────────────────────────────────────────
// The commands are written for the shell picked here (the server's login
// shell at first) with this server's real paths.
const shell = ref<SetupShell>(props.setup?.shell ?? 'sh');
// In the Docker image the helper of the install folder does the work.
const docker = computed(() => props.setup?.docker === true);
const commands = computed(() => {
    if (!props.setup) {
        return [];
    }

    return docker.value
        ? dockerCommands()
        : setupCommands(shell.value, props.setup);
});
const setupSteps = computed(() => (docker.value ? 3 : 5));
const stepKey = (step: number) =>
    docker.value
        ? `intelligence.setup.docker.step${step}`
        : `intelligence.setup.step${step}`;
const { copyText, copiedKey } = useCopyText();

/** Progress is shown for the tasks that are switched on. */
const progressTasks = computed(() =>
    props.tasks.filter((task) => task.allowed && task.enabled),
);

const configured = computed(() => props.service.state !== 'disabled');

// ── Live progress ───────────────────────────────────────────────────────
// While photos wait for a task the service can run, the counts and the
// chart reload every 5 seconds (Inertia stops polling in a hidden tab).
// The scheduler analyses a few minutes at a time, so they move in steps.
const runnable = computed(() =>
    progressTasks.value.filter((task) => task.service === 'available'),
);
const working = computed(
    () =>
        props.service.state === 'ok' &&
        !props.paused &&
        runnable.value.some((task) => task.counts.pending > 0),
);
const allDone = computed(
    () =>
        runnable.value.length > 0 &&
        runnable.value.every((task) => task.counts.pending === 0),
);

const updatedAt = ref(new Date());
const { start: startPolling, stop: stopPolling } = usePoll(
    5000,
    {
        only: ['tasks', 'photos', 'history', 'paused', 'service'],
        onSuccess: () => {
            updatedAt.value = new Date();
        },
    },
    { autoStart: false },
);

watch(
    working,
    (now) => {
        if (now) {
            startPolling();
        } else {
            stopPolling();
        }
    },
    { immediate: true },
);

const timeFormat = computed(
    () =>
        new Intl.DateTimeFormat(locale.value, {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        }),
);

/** Time left at the pace of the last hour: the slowest task decides. */
const eta = computed<string | null>(() => {
    let hours = 0;

    for (const task of runnable.value) {
        if (task.counts.pending === 0) {
            continue;
        }

        if (task.counts.last_hour === 0) {
            return null;
        }

        hours = Math.max(hours, task.counts.pending / task.counts.last_hour);
    }

    return hours > 0 ? duration(hours * 60) : null;
});

function duration(minutes: number): string {
    if (minutes < 1) {
        return t('intelligence.duration.lessMinute');
    }

    if (minutes < 60) {
        return t('intelligence.duration.minutes', { n: Math.round(minutes) });
    }

    if (minutes < 48 * 60) {
        const h = Math.floor(minutes / 60);
        const m = Math.round(minutes - h * 60);

        return m > 0 && h < 10
            ? t('intelligence.duration.hoursMinutes', { h, m })
            : t('intelligence.duration.hours', { h: Math.round(minutes / 60) });
    }

    const days = Math.round(minutes / 1440);

    return t('intelligence.duration.days', { n: days }, days);
}

const progressDescription = computed(() => {
    const photosText = t('intelligence.photos', props.photos);

    return working.value && eta.value
        ? `${photosText} · ${t('intelligence.eta', { time: eta.value })}`
        : photosText;
});

const chartTasks = computed(() =>
    progressTasks.value
        .filter(
            (task) =>
                task.service === 'available' ||
                props.history.some((point) => point.task === task.key),
        )
        .map((task) => ({
            key: task.key,
            title: t(`intelligence.tasks.${task.key}.title`),
        })),
);
const healthy = computed(() => props.service.state === 'ok');

const stateTone = computed(() =>
    healthy.value
        ? 'bg-primary-container text-on-primary-container'
        : configured.value
          ? 'bg-error-container text-on-error-container'
          : 'bg-surface-container-highest text-on-surface-variant',
);

// ── Switches ────────────────────────────────────────────────────────────────
const saving = ref(false);

function save(data: { tasks?: TaskKey[]; paused?: boolean }): void {
    saving.value = true;
    router.patch(update.url(), data, {
        preserveScroll: true,
        onError: () => toast.error(t('intelligence.saveError')),
        onFinish: () => (saving.value = false),
    });
}

function toggleTask(task: Task, on: boolean): void {
    const tasks = props.tasks
        .filter((other) =>
            other.key === task.key ? on : other.enabled && other.allowed,
        )
        .map((other) => other.key);

    save({ tasks });
}

// ── Check again ─────────────────────────────────────────────────────────────
const checking = ref(false);

function checkAgain(): void {
    checking.value = true;
    router.post(
        check.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: (response) => {
                const state = (
                    response.flash as Record<string, unknown> | undefined
                )?.mlCheck;

                if (state === 'ok') {
                    toast.success(t('intelligence.checkOk'));
                } else {
                    toast.error(t(`intelligence.state.${String(state)}`));
                }
            },
            onFinish: () => (checking.value = false),
        },
    );
}

// ── Analyse again ───────────────────────────────────────────────────────────
const resetTask = ref<Task | null>(null);
const resetOpen = ref(false);
const resetting = ref(false);

function askReset(task: Task): void {
    resetTask.value = task;
    resetOpen.value = true;
}

function confirmReset(): void {
    const task = resetTask.value;

    if (!task) {
        return;
    }

    resetting.value = true;
    router.delete(reset.url(task.key), {
        preserveScroll: true,
        onSuccess: () => {
            toast.success(
                t('intelligence.reset.done', {
                    task: t(`intelligence.tasks.${task.key}.title`),
                }),
            );
            resetOpen.value = false;
        },
        onError: () => toast.error(t('intelligence.saveError')),
        onFinish: () => (resetting.value = false),
    });
}

function taskNote(task: Task): string | null {
    if (!task.allowed) {
        return t('intelligence.taskNotAllowed');
    }

    if (task.service === 'not_built') {
        return t('intelligence.taskComing');
    }

    if (task.service === 'missing_models') {
        return t('intelligence.taskMissingModels');
    }

    return null;
}

function progress(task: Task): number {
    const total = task.counts.done + task.counts.failed + task.counts.pending;

    return total > 0 ? Math.round((task.counts.done / total) * 100) : 0;
}
</script>

<template>
    <Head :title="t('intelligence.title')" />

    <div class="grid gap-6" data-settings-intelligence>
        <!-- The service -->
        <section
            class="grid gap-4 rounded-3xl bg-surface-container-low p-5 sm:grid-cols-[auto_1fr_auto] sm:items-center sm:p-6"
            data-ml-service
            :data-state="service.state"
        >
            <div
                class="flex size-14 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
            >
                <Icon name="psychology" :size="30" />
            </div>
            <div class="min-w-0">
                <h1 class="type-headline-small text-on-surface">
                    {{ t('intelligence.title') }}
                </h1>
                <p class="mt-1 type-body-medium text-on-surface-variant">
                    {{ t('intelligence.subtitle') }}
                </p>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 type-label-large"
                        :class="stateTone"
                        data-ml-state
                    >
                        <Icon
                            :name="
                                healthy
                                    ? 'check_circle'
                                    : configured
                                      ? 'error'
                                      : 'power_settings_new'
                            "
                            :size="16"
                        />
                        {{ t(`intelligence.state.${service.state}`) }}
                    </span>
                    <span
                        v-if="healthy && service.version"
                        class="type-body-small text-on-surface-variant"
                    >
                        {{
                            t('intelligence.version', {
                                version: service.version,
                            })
                        }}<template v-if="service.host">
                            · {{ service.host }}</template
                        >
                    </span>
                </div>
            </div>
            <Button
                v-if="configured"
                variant="outline"
                class="rounded-full"
                :disabled="checking"
                @click="checkAgain"
            >
                <Icon name="refresh" :size="18" />
                {{ t('intelligence.check') }}
            </Button>
        </section>

        <!-- Not set up yet: a member waits for an admin -->
        <SettingsSection v-if="!configured && !admin" padded>
            <p
                class="flex gap-2 type-body-medium text-on-surface-variant"
                data-ml-admin-only
            >
                <Icon name="info" :size="20" class="mt-px shrink-0" />
                <span>{{ t('intelligence.setup.adminOnly') }}</span>
            </p>
        </SettingsSection>

        <!-- Not set up yet: how -->
        <SettingsSection
            v-else-if="!configured"
            :title="t('intelligence.setup.title')"
            padded
        >
            <div
                v-if="setup && !docker"
                class="mb-4 flex flex-wrap items-center gap-2"
                role="radiogroup"
                :aria-label="t('intelligence.setup.shell')"
                data-ml-shells
            >
                <span class="me-1 type-label-large text-on-surface-variant">
                    {{ t('intelligence.setup.shell') }}
                </span>
                <button
                    v-for="option in SETUP_SHELLS"
                    :key="option.key"
                    type="button"
                    role="radio"
                    :aria-checked="shell === option.key"
                    class="flex h-8 items-center gap-1.5 rounded-full border px-3 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :class="
                        shell === option.key
                            ? 'border-transparent bg-secondary-container ps-2 text-on-secondary-container'
                            : 'border-outline-variant text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                    "
                    :data-shell="option.key"
                    @click="shell = option.key"
                >
                    <Icon v-if="shell === option.key" name="check" :size="18" />
                    {{ option.label }}
                    <span
                        v-if="option.key === setup.shell"
                        class="type-label-small opacity-70"
                        >{{ t('intelligence.setup.detected') }}</span
                    >
                </button>
            </div>
            <ol class="grid gap-4 type-body-medium text-on-surface-variant">
                <li
                    v-for="step in setupSteps"
                    :key="step"
                    class="grid grid-cols-[auto_1fr] gap-3"
                >
                    <span
                        class="flex size-7 items-center justify-center rounded-full bg-primary type-label-large text-on-primary"
                        >{{ step }}</span
                    >
                    <div class="min-w-0 pt-0.5">
                        <p class="text-on-surface">
                            {{ t(stepKey(step)) }}
                        </p>
                        <div
                            v-if="commands[step - 1]"
                            class="relative mt-2 rounded-xl bg-surface-container-high"
                        >
                            <pre
                                class="overflow-x-auto py-2 ps-3 pe-12 font-mono text-[13px] text-on-surface"
                                :data-ml-command="step"
                                >{{ commands[step - 1] }}</pre
                            >
                            <button
                                type="button"
                                class="absolute end-1 top-1 flex size-8 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface"
                                :aria-label="
                                    copiedKey === `step${step}`
                                        ? t('intelligence.setup.copied')
                                        : t('intelligence.setup.copy')
                                "
                                :title="t('intelligence.setup.copy')"
                                @click="
                                    copyText(
                                        `step${step}`,
                                        commands[step - 1] ?? '',
                                    )
                                "
                            >
                                <Icon
                                    :name="
                                        copiedKey === `step${step}`
                                            ? 'check'
                                            : 'content_copy'
                                    "
                                    :size="18"
                                />
                            </button>
                        </div>
                    </div>
                </li>
            </ol>
            <p class="mt-4 type-body-small text-on-surface-variant">
                {{
                    docker
                        ? t('intelligence.setup.docker.docs')
                        : t('intelligence.setup.docs')
                }}
            </p>
        </SettingsSection>

        <!-- Tasks -->
        <SettingsSection
            :title="t('intelligence.tasksTitle')"
            :description="t('intelligence.tasksHint')"
        >
            <SettingsRow
                v-for="task in tasks"
                :key="task.key"
                :label="t(`intelligence.tasks.${task.key}.title`)"
                :icon="TASK_ICONS[task.key]"
                :data-ml-task="task.key"
            >
                <template #description>
                    {{ t(`intelligence.tasks.${task.key}.text`) }}
                    <span
                        v-if="taskNote(task)"
                        class="mt-1.5 flex w-fit items-center gap-1 rounded-full bg-surface-container-highest px-2.5 py-0.5 type-label-medium text-on-surface-variant"
                    >
                        <Icon name="schedule" :size="14" />
                        {{ taskNote(task) }}
                    </span>
                    <Link
                        v-if="task.key === 'faces' && task.enabled"
                        :href="peopleIndex.url()"
                        class="mt-1.5 flex w-fit items-center gap-1 rounded-md type-label-large text-primary underline-offset-2 hover:underline"
                        data-ml-people-link
                    >
                        {{ t('intelligence.openPeople') }}
                        <Icon name="chevron_right" :size="16" />
                    </Link>
                </template>
                <Switch
                    :model-value="task.enabled"
                    :disabled="!task.allowed || saving"
                    :aria-label="t(`intelligence.tasks.${task.key}.title`)"
                    @update:model-value="(on: boolean) => toggleTask(task, on)"
                />
            </SettingsRow>
            <SettingsRow
                :label="t('intelligence.pause')"
                :description="t('intelligence.pauseHint')"
                icon="pause_circle"
            >
                <Switch
                    :model-value="paused"
                    :disabled="saving"
                    :aria-label="t('intelligence.pause')"
                    @update:model-value="(on: boolean) => save({ paused: on })"
                />
            </SettingsRow>
        </SettingsSection>

        <!-- Progress -->
        <SettingsSection
            v-if="configured && progressTasks.length"
            :title="t('intelligence.progressTitle')"
            :description="progressDescription"
        >
            <template #action>
                <span
                    v-if="working"
                    class="flex items-center gap-1.5 type-label-medium text-on-surface-variant"
                    role="status"
                    data-ml-live
                >
                    <span class="relative flex size-2">
                        <span
                            class="absolute inset-0 animate-ping rounded-full bg-primary opacity-60 motion-reduce:animate-none"
                        />
                        <span class="relative size-2 rounded-full bg-primary" />
                    </span>
                    {{ t('intelligence.live.running') }}
                    <span class="hidden sm:inline">
                        ·
                        {{
                            t('intelligence.live.updated', {
                                time: timeFormat.format(updatedAt),
                            })
                        }}
                    </span>
                </span>
                <span
                    v-else-if="paused && configured"
                    class="flex items-center gap-1 type-label-medium text-on-surface-variant"
                    data-ml-live
                >
                    <Icon name="pause" :size="16" />
                    {{ t('intelligence.live.paused') }}
                </span>
                <span
                    v-else-if="allDone"
                    class="flex items-center gap-1 type-label-medium text-on-surface-variant"
                    data-ml-live
                >
                    <Icon name="check_circle" :size="16" />
                    {{ t('intelligence.live.done') }}
                </span>
            </template>
            <div
                v-for="task in progressTasks"
                :key="task.key"
                class="grid gap-2 px-5 py-4"
                data-settings-row
                :data-ml-progress="task.key"
            >
                <div class="flex items-center gap-3">
                    <Icon
                        :name="TASK_ICONS[task.key]"
                        :size="22"
                        class="text-on-surface-variant"
                    />
                    <span class="flex-1 type-body-large text-on-surface">
                        {{ t(`intelligence.tasks.${task.key}.title`) }}
                    </span>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="rounded-full"
                        :disabled="task.counts.done + task.counts.failed === 0"
                        @click="askReset(task)"
                    >
                        {{ t('intelligence.reset.action') }}
                    </Button>
                </div>
                <div
                    class="h-1.5 overflow-hidden rounded-full bg-surface-container-highest"
                    role="progressbar"
                    :aria-valuenow="progress(task)"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-label="t(`intelligence.tasks.${task.key}.title`)"
                >
                    <div
                        class="h-full rounded-full bg-primary transition-[width] duration-500"
                        :style="{ width: `${progress(task)}%` }"
                    />
                </div>
                <p class="type-body-small text-on-surface-variant">
                    {{
                        t(
                            task.service === 'available'
                                ? 'intelligence.counts'
                                : 'intelligence.countsWaiting',
                            {
                                done: n(task.counts.done),
                                pending: n(task.counts.pending),
                            },
                        )
                    }}
                    <template v-if="task.counts.failed">
                        ·
                        {{
                            t(
                                'intelligence.failed',
                                { n: n(task.counts.failed) },
                                task.counts.failed,
                            )
                        }}
                    </template>
                </p>
            </div>
            <div
                v-if="chartTasks.length"
                class="px-5 pt-4 pb-5"
                data-settings-row
            >
                <MlHistoryChart :history="history" :tasks="chartTasks" />
            </div>
        </SettingsSection>

        <p
            class="flex items-start gap-2 px-4 type-body-small text-on-surface-variant"
        >
            <Icon name="lock" :size="16" class="mt-0.5 shrink-0" />
            {{ t('intelligence.privacy') }}
        </p>
    </div>

    <ConfirmDialog
        v-model:open="resetOpen"
        :busy="resetting"
        :title="
            t('intelligence.reset.title', {
                task: resetTask
                    ? t(`intelligence.tasks.${resetTask.key}.title`)
                    : '',
            })
        "
        :description="
            resetTask?.key === 'faces'
                ? `${t('intelligence.reset.text')} ${t('intelligence.reset.facesNote')}`
                : t('intelligence.reset.text')
        "
        :confirm-label="t('intelligence.reset.confirm')"
        @confirm="confirmReset"
    />
</template>
