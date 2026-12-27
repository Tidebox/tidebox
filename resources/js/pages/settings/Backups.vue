<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios, { isAxiosError } from 'axios';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    check as checkDestination,
    destroy as destroyDestination,
    test as testDestination,
    update as updateDestination,
} from '@/actions/App/Http/Controllers/Settings/BackupDestinationsController';
import { index as recoverRoute } from '@/actions/App/Http/Controllers/Settings/BackupFilesController';
import {
    download as keyDownload,
    seen as keySeen,
    show as keyShow,
} from '@/actions/App/Http/Controllers/Settings/BackupRecoveryKeyController';
import {
    activity as activityRoute,
    destroy,
    download,
    schedule as scheduleRoute,
    store,
} from '@/actions/App/Http/Controllers/Settings/BackupsController';
import { index as emailSettings } from '@/actions/App/Http/Controllers/Settings/EmailController';
import AddDiskDialog from '@/components/backups/AddDiskDialog.vue';
import AddS3Dialog from '@/components/backups/AddS3Dialog.vue';
import AddSftpDialog from '@/components/backups/AddSftpDialog.vue';
import { actionError, reasonKey } from '@/components/backups/errors';
import RecoveryKeyDialog from '@/components/backups/RecoveryKeyDialog.vue';
import ServerBrokenDialog from '@/components/backups/ServerBrokenDialog.vue';
import type {
    Activity,
    AddedDestination,
    Destination,
    DestinationKind,
    DiskInfo,
    Keep,
    RecoveryKeySheet,
    Run,
    Schedule,
} from '@/components/backups/types';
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
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useCopyText } from '@/composables/useCopyText';
import {
    formatBytes,
    formatDateTime,
    formatNumber,
    formatRelative,
} from '@/composables/useFormat';
import { confirmation } from '@/routes/password';
import { store as confirmStore } from '@/routes/password/confirm';

/**
 * Settings > Backups (docs/backups.md): the state of the backups Tidebox
 * makes, where they go, when and how many, the recovery key, what is
 * inside, the last runs; then what lives on this server: the database
 * dumps, the integrity check and, on a host with its own backup job, its
 * marker and the folders it has to copy.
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
    destinations: Destination[];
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
    runs: Run[];
    schedule: Schedule;
    recoveryKey: { exists: boolean; seen_at: string | null };
    disk: DiskInfo;
    restic: boolean;
    activity: Activity;
    /** Who is told by e-mail when a backup fails; empty: nobody. */
    alertsTo: string[];
}>();

const { t } = useI18n();

const destinations = computed(() => props.status.destinations ?? []);
const hasDestinations = computed(() => destinations.value.length > 0);
const hostJob = computed(() => props.status.external.state !== 'unconfigured');

// ── Tones ───────────────────────────────────────────────────────────────────
type Tone = 'ok' | 'warn' | 'bad' | 'off' | 'run';

const toneClasses: Record<Tone, { icon: string; tile: string; pill: string }> =
    {
        ok: {
            icon: 'bg-primary-container text-on-primary-container',
            tile: 'bg-primary-container text-on-primary-container',
            pill: 'bg-primary-container text-on-primary-container',
        },
        warn: {
            icon: 'bg-tertiary-container text-on-tertiary-container',
            tile: 'bg-tertiary-container text-on-tertiary-container',
            pill: 'bg-tertiary-container text-on-tertiary-container',
        },
        bad: {
            icon: 'bg-error-container text-on-error-container',
            tile: 'bg-error-container text-on-error-container',
            pill: 'bg-error-container text-on-error-container',
        },
        off: {
            icon: 'bg-surface-container-highest text-on-surface-variant',
            tile: 'bg-surface-container-high text-on-surface-variant',
            pill: 'bg-surface-container-highest text-on-surface-variant',
        },
        run: {
            icon: 'bg-secondary-container text-on-secondary-container',
            tile: 'bg-secondary-container text-on-secondary-container',
            pill: 'bg-secondary-container text-on-secondary-container',
        },
    };

function when(iso: string | null | undefined): string {
    return iso ? formatRelative(iso) : '';
}

/** "4 min", "35 s", "2 h 10 min" between two times. */
function duration(
    from: string | null | undefined,
    to: string | null | undefined,
): string {
    if (!from || !to) {
        return '';
    }

    const seconds = Math.max(
        0,
        Math.round((Date.parse(to) - Date.parse(from)) / 1000),
    );

    if (seconds < 60) {
        return t('backup.time.seconds', { n: seconds });
    }

    const minutes = Math.round(seconds / 60);

    if (minutes < 60) {
        return t('backup.time.minutes', { n: minutes });
    }

    return t('backup.time.hours', {
        h: Math.floor(minutes / 60),
        m: minutes % 60,
    });
}

// ── What the backup service is doing (polled while it works) ───────────────
const activity = ref<Activity>(props.activity);
let pollTimer: ReturnType<typeof setTimeout> | undefined;
let stopped = false;

watch(
    () => props.activity,
    (value) => {
        activity.value = value;
        schedulePoll();
    },
);

function schedulePoll(): void {
    clearTimeout(pollTimer);

    if (!stopped && activity.value.state !== 'idle') {
        pollTimer = setTimeout(poll, 3000);
    }
}

async function poll(): Promise<void> {
    const before = activity.value.state;

    try {
        const response = await axios.get<Activity>(activityRoute.url());
        activity.value = response.data;
    } catch {
        // Try again at the next tick.
    }

    if (before !== 'idle' && activity.value.state === 'idle') {
        router.reload({
            only: ['status', 'runs', 'dumps', 'activity', 'recoveryKey'],
        });

        return;
    }

    schedulePoll();
}

onMounted(schedulePoll);
onBeforeUnmount(() => {
    stopped = true;
    clearTimeout(pollTimer);
    clearInterval(diskTimer);
});

const working = computed(() => activity.value.state !== 'idle');
const brokenOpen = ref(false);

// ── Old parts: dump, integrity check, the host's own job ────────────────────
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
            headline = t('backup.status.dump.never', {
                time: props.schedule.time,
            });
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

const serverRows = computed(() =>
    hostJob.value
        ? [dumpRow.value, externalRow.value, checkRow.value]
        : [dumpRow.value, checkRow.value],
);

// ── Hero: the whole backup in one place ─────────────────────────────────────
interface Hero {
    tone: Tone;
    icon: string;
    title: string;
    lines: string[];
    progress: number | null;
}

/** The newest good backup of any destination. */
const lastGood = computed(() => {
    let best: Destination['last_run'] = null;

    for (const destination of destinations.value) {
        const run = destination.last_run;

        if (
            run &&
            run.status !== 'failed' &&
            (!best || Date.parse(run.started_at) > Date.parse(best.started_at))
        ) {
            best = run;
        }
    }

    return best;
});

const nextLine = computed(() =>
    t('backup.hero.next', {
        when: formatRelative(props.schedule.next_at),
        time: props.schedule.time,
    }),
);

const runningHero = computed<Hero | null>(() => {
    const now = activity.value;

    if (now.state === 'idle') {
        return null;
    }

    if (now.state === 'queued') {
        const waited = now.queued_at
            ? Date.now() - Date.parse(now.queued_at)
            : 0;

        return {
            tone: 'run',
            icon: 'schedule',
            title:
                now.queued_kind === 'recover'
                    ? t('backup.hero.recoverQueued')
                    : t('backup.hero.queued'),
            lines: waited > 120_000 ? [t('backup.hero.queuedLong')] : [],
            progress: null,
        };
    }

    const progress = now.progress;
    const checking = progress?.kind === 'check';
    const recovering = progress?.kind === 'recover';
    const lines: string[] = [];
    let percent: number | null = null;
    const name = progress?.destination ?? '';

    switch (progress?.phase) {
        case 'dump':
            lines.push(t('backup.hero.phase.dump'));
            break;
        case 'connect':
            lines.push(t('backup.hero.phase.connect', { name }));
            break;
        case 'upload': {
            percent = Math.min(1, Math.max(0, progress.percent ?? 0));
            lines.push(
                t('backup.hero.phase.upload', {
                    name,
                    percent: Math.floor(percent * 100),
                }),
            );

            const detail = [
                t('backup.hero.phase.files', {
                    done: formatNumber(progress.files_done ?? 0),
                    total: formatNumber(progress.files_total ?? 0),
                }),
                t('backup.hero.phase.bytes', {
                    done: formatBytes(progress.bytes_done ?? 0),
                    total: formatBytes(progress.bytes_total ?? 0),
                }),
            ];

            if (
                progress.seconds_remaining !== null &&
                progress.seconds_remaining !== undefined &&
                progress.seconds_remaining > 0
            ) {
                const end = new Date(
                    Date.now() + progress.seconds_remaining * 1000,
                ).toISOString();

                detail.push(
                    t('backup.hero.phase.left', {
                        time: duration(new Date().toISOString(), end),
                    }),
                );
            }

            lines.push(detail.join(' · '));
            break;
        }
        case 'retention':
            lines.push(t('backup.hero.phase.retention', { name }));
            break;
        case 'check':
            lines.push(t('backup.hero.phase.check', { name }));
            break;
        default:
            if (recovering && progress?.step === 'list') {
                lines.push(t('backup.hero.phase.recoverList', { name }));
            } else if (recovering && progress?.step === 'open') {
                lines.push(t('backup.hero.phase.recoverOpen', { name }));
            } else if (recovering && progress?.files_total) {
                percent = progress.bytes_total
                    ? Math.min(
                          1,
                          (progress.bytes_done ?? 0) / progress.bytes_total,
                      )
                    : null;
                lines.push(
                    t('backup.hero.phase.files', {
                        done: formatNumber(progress.files_done ?? 0),
                        total: formatNumber(progress.files_total),
                    }),
                );
            } else {
                lines.push(t('backup.hero.phase.working'));
            }
    }

    if ((progress?.count ?? 0) > 1) {
        lines.push(
            t('backup.hero.phase.step', {
                index: progress?.index ?? 1,
                count: progress?.count ?? 1,
            }),
        );
    }

    return {
        tone: 'run',
        icon: checking ? 'fact_check' : 'sync',
        title: checking
            ? t('backup.hero.checking')
            : recovering
              ? t('backup.hero.recovering')
              : t('backup.hero.running'),
        lines,
        progress: percent,
    };
});

const hero = computed<Hero>(() => {
    if (runningHero.value) {
        return runningHero.value;
    }

    if (hasDestinations.value) {
        const failed = destinations.value.find(
            (d) => d.state === 'failed' || d.check.state === 'damaged',
        );

        if (props.status.alert === 'failed' && failed) {
            const damaged = failed.check.state === 'damaged';

            return {
                tone: 'bad',
                icon: 'error',
                title: damaged
                    ? t('backup.hero.damaged')
                    : t('backup.alert.failed'),
                lines: [
                    t('backup.hero.failedAt', {
                        name: failed.name,
                        reason: t(
                            reasonKey(
                                damaged
                                    ? 'check_failed'
                                    : failed.last_run?.error_code,
                            ),
                        ),
                    }),
                ],
                progress: null,
            };
        }

        if (props.status.alert === 'failed') {
            return {
                tone: 'bad',
                icon: 'error',
                title: t('backup.alert.failed'),
                lines: [t('backup.alert.failedHint')],
                progress: null,
            };
        }

        const late = destinations.value.find((d) => d.state === 'stale');

        if (late) {
            return {
                tone: 'warn',
                icon: 'schedule',
                title: t('backup.alert.stale'),
                lines: [
                    late.last_ok_at
                        ? t('backup.hero.lateSince', {
                              name: late.name,
                              when: when(late.last_ok_at),
                          })
                        : t('backup.hero.lateNever', { name: late.name }),
                ],
                progress: null,
            };
        }

        const good = lastGood.value;

        if (!good) {
            return {
                tone: 'off',
                icon: 'cloud_upload',
                title: t('backup.hero.first'),
                lines: [nextLine.value],
                progress: null,
            };
        }

        const details = [
            t('backup.hero.last', {
                when: when(good.finished_at ?? good.started_at),
            }),
        ];
        const took = duration(good.started_at, good.finished_at);

        if (took) {
            details.push(t('backup.hero.took', { time: took }));
        }

        if (good.bytes_added !== null) {
            details.push(
                t('backup.hero.added', { size: formatBytes(good.bytes_added) }),
            );
        }

        return {
            tone: 'ok',
            icon: 'cloud_done',
            title: t('backup.hero.safe'),
            lines: [details.join(' · '), nextLine.value],
            progress: null,
        };
    }

    if (hostJob.value) {
        if (props.status.alert === 'failed') {
            return {
                tone: 'bad',
                icon: 'error',
                title: t('backup.alert.failed'),
                lines: [t('backup.alert.failedHint')],
                progress: null,
            };
        }

        if (props.status.alert === 'stale') {
            return {
                tone: 'warn',
                icon: 'schedule',
                title: t('backup.alert.stale'),
                lines: [t('backup.alert.staleHint')],
                progress: null,
            };
        }

        return {
            tone: 'ok',
            icon: 'cloud_done',
            title: t('backup.hero.ok'),
            lines: [externalRow.value.headline],
            progress: null,
        };
    }

    return {
        tone: 'warn',
        icon: 'warning',
        title: t('backup.hero.dumpOnly'),
        lines: [t('backup.hero.dumpOnlyHint')],
        progress: null,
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
        : t(reasonKey(code));
}

/** Toasts for the plain visits (run, check, switch, remove, schedule). */
function announce(result: BackupResult | null): void {
    if (!result) {
        return;
    }

    if (!result.ok) {
        toast.error(errorMessage(result.code));

        return;
    }

    switch (result.code) {
        case 'created':
            toast.success(
                t('backup.run.done', { size: formatBytes(result.bytes ?? 0) }),
            );
            break;
        case 'queued':
            toast.success(t('backup.run.queued'));
            break;
        case 'check_queued':
            toast.success(t('backup.destinations.checkQueued'));
            break;
        case 'destination_removed':
            toast.success(t('backup.destinations.removed'));
            break;
        case 'schedule_saved':
            toast.success(t('backup.schedule.saved'));
            break;
        case 'deleted':
            toast.success(t('backup.delete.done'));
            break;
    }
}

// ── Back up now ─────────────────────────────────────────────────────────────
const starting = ref(false);

function runNow(): void {
    if (starting.value || working.value || !props.supported) {
        return;
    }

    starting.value = true;

    router.post(
        store.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: (response) => announce(resultFrom(response.flash)),
            onFinish: () => {
                starting.value = false;
            },
        },
    );
}

// ── Destinations ────────────────────────────────────────────────────────────
const KIND_ICONS: Record<DestinationKind, string> = {
    disk: 'hard_drive',
    sftp: 'dns',
    s3: 'cloud',
};

function destinationTone(destination: Destination): Tone {
    if (destination.check.state === 'damaged') {
        return 'bad';
    }

    switch (destination.state) {
        case 'ok':
            return 'ok';
        case 'failed':
            return 'bad';
        case 'warning':
        case 'stale':
            return 'warn';
        default:
            return 'off';
    }
}

function destinationPill(destination: Destination): string {
    return destination.check.state === 'damaged'
        ? t('backup.destinations.states.damaged')
        : t(`backup.destinations.states.${destination.state}`);
}

function destinationLine(destination: Destination): string {
    const parts = [destination.location];
    const run = destination.last_run;

    if (run?.status === 'failed') {
        parts.push(
            t('backup.destinations.lastFailed', {
                when: when(run.finished_at ?? run.started_at),
            }),
        );
    } else if (destination.last_ok_at) {
        parts.push(
            t('backup.destinations.lastOk', {
                when: when(destination.last_ok_at),
            }),
        );
    } else {
        parts.push(t('backup.destinations.noneYet'));
    }

    if (destination.space) {
        parts.push(
            t('backup.destinations.free', {
                size: formatBytes(destination.space.free),
            }),
        );
    }

    return parts.join(' · ');
}

function destinationProblem(destination: Destination): string | null {
    if (destination.check.state === 'damaged') {
        return t('backup.reasons.check_failed');
    }

    const run = destination.last_run;

    if (run && run.status !== 'ok' && run.error_code) {
        return t(reasonKey(run.error_code));
    }

    return null;
}

const hasDisk = computed(() =>
    destinations.value.some((d) => d.kind === 'disk'),
);

const canTest = (destination: Destination): boolean =>
    destination.kind !== 'disk' || props.disk.managed === 'web';

const testing = ref<number | null>(null);

async function test(destination: Destination): Promise<void> {
    if (testing.value !== null) {
        return;
    }

    testing.value = destination.id;

    try {
        const response = await axios.post<{
            ok: true;
            snapshots: number;
        }>(testDestination.url(destination.id));

        toast.success(
            response.data.snapshots > 0
                ? t(
                      'backup.destinations.testOk',
                      { n: response.data.snapshots },
                      response.data.snapshots,
                  )
                : t('backup.destinations.testEmpty'),
        );
        router.reload({ only: ['status'] });
    } catch (failure) {
        const problem = actionError(failure);

        toast.error(t(reasonKey(problem.code)), {
            description: problem.message || undefined,
        });
    } finally {
        testing.value = null;
    }
}

function checkNow(destination: Destination): void {
    router.post(
        checkDestination.url(destination.id),
        {},
        {
            preserveScroll: true,
            onSuccess: (response) => announce(resultFrom(response.flash)),
        },
    );
}

function toggle(destination: Destination): void {
    router.patch(
        updateDestination.url(destination.id),
        { enabled: !destination.enabled },
        {
            preserveScroll: true,
            onSuccess: () =>
                toast.success(
                    destination.enabled
                        ? t('backup.destinations.turnedOff', {
                              name: destination.name,
                          })
                        : t('backup.destinations.turnedOn', {
                              name: destination.name,
                          }),
                ),
        },
    );
}

const removeTarget = shallowRef<Destination | null>(null);
const removeOpen = ref(false);
const removing = ref(false);

function askRemove(destination: Destination): void {
    removeTarget.value = destination;
    removeOpen.value = true;
}

function confirmRemove(): void {
    const destination = removeTarget.value;

    if (!destination || removing.value) {
        return;
    }

    removing.value = true;

    router.delete(destroyDestination.url(destination.id), {
        preserveScroll: true,
        onSuccess: (response) => {
            const result = resultFrom(response.flash);
            announce(result);

            if (result?.ok !== false) {
                removeOpen.value = false;
            }
        },
        onFinish: () => {
            removing.value = false;
        },
    });
}

// ── Adding ──────────────────────────────────────────────────────────────────
const diskOpen = ref(false);
const sftpOpen = ref(false);
const s3Open = ref(false);
let diskTimer: ReturnType<typeof setInterval> | undefined;

// In Docker the disk is added in the terminal: look for it meanwhile.
watch(diskOpen, (open) => {
    clearInterval(diskTimer);

    if (open && props.disk.managed === 'terminal') {
        diskTimer = setInterval(
            () => router.reload({ only: ['status', 'recoveryKey'] }),
            5000,
        );
    }
});

watch(hasDisk, (now, before) => {
    if (now && !before && diskOpen.value) {
        diskOpen.value = false;
        toast.success(t('backup.destinations.diskAdded'));
    }
});

const keySheet = shallowRef<RecoveryKeySheet | null>(null);
const keyOpen = ref(false);
const keyFresh = ref(false);

function onAdded(result: AddedDestination): void {
    toast.success(t('backup.destinations.added', { name: result.name }));
    router.reload({ only: ['status', 'recoveryKey', 'runs'] });

    if (result.recovery_key) {
        keySheet.value = result.recovery_key;
        keyFresh.value = true;
        keyOpen.value = true;
    }
}

async function keySaved(): Promise<void> {
    try {
        await axios.post(keySeen.url());
    } catch {
        // Only the reminder on the page depends on it.
    }

    router.reload({ only: ['recoveryKey'] });
}

// ── When and how many ───────────────────────────────────────────────────────
const TIMES = Array.from({ length: 48 }, (_, i) => {
    const hours = String(Math.floor(i / 2)).padStart(2, '0');

    return `${hours}:${i % 2 ? '30' : '00'}`;
});

const timeOptions = computed(() =>
    TIMES.includes(props.schedule.time)
        ? TIMES
        : [...TIMES, props.schedule.time].sort(),
);

const KEEP_PRESETS: Keep[] = [
    { daily: 3, weekly: 2, monthly: 6 },
    { daily: 7, weekly: 4, monthly: 12 },
    { daily: 14, weekly: 8, monthly: 24 },
    { daily: 30, weekly: 12, monthly: 36 },
];

const keepKey = (keep: Keep): string =>
    `${keep.daily}-${keep.weekly}-${keep.monthly}`;

const keepOptions = computed(() => {
    const current = props.schedule.keep;

    return KEEP_PRESETS.some((p) => keepKey(p) === keepKey(current))
        ? KEEP_PRESETS
        : [...KEEP_PRESETS, current];
});

function keepLabel(keep: Keep): string {
    const parts = [t('backup.schedule.days', { n: keep.daily }, keep.daily)];

    if (keep.weekly > 0) {
        parts.push(t('backup.schedule.weeks', { n: keep.weekly }, keep.weekly));
    }

    if (keep.monthly > 0) {
        parts.push(
            t('backup.schedule.months', { n: keep.monthly }, keep.monthly),
        );
    }

    return parts.join(', ');
}

const savingSchedule = ref(false);

function saveSchedule(time: string, keep: Keep): void {
    savingSchedule.value = true;

    router.put(
        scheduleRoute.url(),
        { time, keep: { ...keep } },
        {
            preserveScroll: true,
            onSuccess: (response) => announce(resultFrom(response.flash)),
            onError: () => toast.error(t('backup.errors.generic')),
            onFinish: () => {
                savingSchedule.value = false;
            },
        },
    );
}

function onTime(value: unknown): void {
    if (typeof value === 'string' && value !== props.schedule.time) {
        saveSchedule(value, props.schedule.keep);
    }
}

function onKeep(value: unknown): void {
    const keep = keepOptions.value.find((k) => keepKey(k) === value);

    if (keep && keepKey(keep) !== keepKey(props.schedule.keep)) {
        saveSchedule(props.schedule.time, keep);
    }
}

// ── Password, before a dump download or the recovery key ───────────────────
const passwordOpen = ref(false);
const passwordPurpose = ref<'dump' | 'key'>('dump');
const password = ref('');
const passwordError = ref<string | null>(null);
const confirming = ref(false);
const passwordInput = ref<InstanceType<typeof PasswordInput> | null>(null);
let afterPassword: (() => void | Promise<void>) | null = null;

/** Run `action` now when the password was confirmed recently, else after asking. */
async function withPassword(
    purpose: 'dump' | 'key',
    action: () => void | Promise<void>,
): Promise<void> {
    try {
        const response = await axios.get<{ confirmed?: boolean }>(
            confirmation.url(),
        );

        if (response.data?.confirmed === true) {
            await action();

            return;
        }
    } catch {
        // Unknown: ask for the password, which settles it either way.
    }

    afterPassword = action;
    passwordPurpose.value = purpose;
    password.value = '';
    passwordError.value = null;
    passwordOpen.value = true;

    await nextTick();
    passwordInput.value?.focus();
}

async function confirmPassword(): Promise<void> {
    if (confirming.value || password.value === '' || !afterPassword) {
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

        const action = afterPassword;
        afterPassword = null;
        await action();
    } catch (error) {
        passwordError.value =
            isAxiosError(error) && error.response?.status === 422
                ? t('backup.password.wrong')
                : t('backup.password.error');
    } finally {
        confirming.value = false;
    }
}

function requestDownload(dump: Dump): void {
    // A plain navigation: the response is an attachment, so the page stays.
    void withPassword('dump', () =>
        window.location.assign(download.url(dump.name)),
    );
}

function downloadKey(): void {
    void withPassword('key', () => {
        window.location.assign(keyDownload.url());
        setTimeout(() => router.reload({ only: ['recoveryKey'] }), 1500);
    });
}

function showKey(): void {
    void withPassword('key', async () => {
        try {
            const response = await axios.get<RecoveryKeySheet>(keyShow.url());
            keySheet.value = response.data;
            keyFresh.value = false;
            keyOpen.value = true;
            router.reload({ only: ['recoveryKey'] });
        } catch {
            toast.error(t('backup.errors.generic'));
        }
    });
}

// ── Dumps ───────────────────────────────────────────────────────────────────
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

// ── History ─────────────────────────────────────────────────────────────────
function runTone(run: Run): Tone {
    switch (run.status) {
        case 'ok':
            return 'ok';
        case 'warning':
            return 'warn';
        case 'failed':
            return 'bad';
        default:
            return 'run';
    }
}

function runDetail(run: Run): string {
    if (run.status === 'running') {
        return t('backup.history.running');
    }

    if (run.status === 'failed') {
        return t(reasonKey(run.error_code));
    }

    const parts: string[] = [];

    if (run.kind === 'check') {
        parts.push(t('backup.history.checked'));
    } else if (run.bytes_added !== null) {
        parts.push(
            t('backup.hero.added', { size: formatBytes(run.bytes_added) }),
        );
    }

    const took = duration(run.started_at, run.finished_at);

    if (took) {
        parts.push(took);
    }

    if (run.status === 'warning' && run.error_code) {
        parts.push(t(reasonKey(run.error_code)));
    }

    return parts.join(' · ');
}

// ── Paths of the host's own job ─────────────────────────────────────────────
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
</script>

<template>
    <Head :title="t('backup.title')" />

    <SettingsHeader
        :title="t('backup.title')"
        :description="t('backup.description')"
    />

    <!-- The state of the backups -->
    <section
        class="flex flex-wrap items-start gap-4 rounded-3xl p-5 sm:p-6"
        :class="toneClasses[hero.tone].tile"
        data-backups="status"
        :data-tone="hero.tone"
        :role="status.alert ? 'alert' : undefined"
        :data-alert="status.alert ?? undefined"
        :aria-live="working ? 'polite' : undefined"
    >
        <span
            class="flex size-12 shrink-0 items-center justify-center rounded-full bg-surface-container-lowest/70"
            aria-hidden="true"
        >
            <Icon
                :name="hero.icon"
                fill
                :size="26"
                :class="{ 'animate-spin': hero.icon === 'sync' }"
            />
        </span>
        <div class="grid min-w-0 flex-1 basis-56 gap-1 pt-0.5">
            <p class="type-title-large">{{ hero.title }}</p>
            <p
                v-for="(line, index) in hero.lines"
                :key="index"
                class="type-body-medium wrap-anywhere opacity-90"
            >
                {{ line }}
            </p>
            <div
                v-if="hero.progress !== null"
                class="mt-2 h-2 overflow-hidden rounded-full bg-surface-container-lowest/70"
                role="progressbar"
                :aria-valuenow="Math.floor(hero.progress * 100)"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-label="t('backup.hero.running')"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-500"
                    :style="{ width: `${Math.max(2, hero.progress * 100)}%` }"
                />
            </div>
            <p
                v-if="!supported"
                class="type-body-small opacity-90"
                data-backups="unsupported"
            >
                {{ t('backup.run.unsupported') }}
            </p>
        </div>
        <Button
            v-if="!working"
            class="max-sm:w-full sm:self-center"
            :disabled="starting || !supported"
            data-action="run-backup"
            @click="runNow"
        >
            <Icon
                :name="starting ? 'progress_activity' : 'play_arrow'"
                :size="20"
                :class="{ 'animate-spin': starting }"
            />
            {{ starting ? t('backup.run.starting') : t('backup.run.button') }}
        </Button>
    </section>

    <!-- Where the backups go -->
    <SettingsSection
        :title="t('backup.destinations.title')"
        :description="t('backup.destinations.description')"
        data-backups="destinations"
    >
        <div
            v-for="destination in destinations"
            :key="destination.id"
            class="flex items-center gap-3 py-3 ps-5 pe-2 sm:gap-4"
            data-settings-row
            data-destination
            :data-id="destination.id"
            :data-kind="destination.kind"
            :data-state="destination.state"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full"
                :class="toneClasses[destinationTone(destination)].icon"
                aria-hidden="true"
            >
                <Icon :name="KIND_ICONS[destination.kind]" :size="20" />
            </span>
            <div class="grid min-w-0 flex-1 gap-0.5">
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span class="type-body-large text-on-surface">
                        {{ destination.name }}
                    </span>
                    <span
                        class="rounded-full px-2.5 py-0.5 type-label-small"
                        :class="toneClasses[destinationTone(destination)].pill"
                    >
                        {{ destinationPill(destination) }}
                    </span>
                </p>
                <p
                    class="type-body-medium wrap-anywhere text-on-surface-variant"
                    :title="
                        destination.last_ok_at
                            ? formatDateTime(destination.last_ok_at)
                            : undefined
                    "
                >
                    {{ destinationLine(destination) }}
                </p>
                <p
                    v-if="destinationProblem(destination)"
                    class="type-body-small wrap-anywhere text-error"
                    :title="destination.last_run?.error ?? undefined"
                >
                    {{ destinationProblem(destination) }}
                </p>
            </div>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        :title="
                            t('backup.destinations.menu', {
                                name: destination.name,
                            })
                        "
                        :aria-label="
                            t('backup.destinations.menu', {
                                name: destination.name,
                            })
                        "
                        data-action="destination-menu"
                    >
                        <Icon
                            :name="
                                testing === destination.id
                                    ? 'progress_activity'
                                    : 'more_vert'
                            "
                            :size="20"
                            :class="{
                                'animate-spin': testing === destination.id,
                            }"
                        />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-60">
                    <DropdownMenuItem
                        v-if="canTest(destination)"
                        :disabled="testing !== null || !restic"
                        data-action="destination-test"
                        @select="test(destination)"
                    >
                        <Icon name="network_check" :size="20" />
                        {{ t('backup.destinations.test') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        :disabled="working || !destination.has_backups"
                        data-action="destination-check"
                        @select="checkNow(destination)"
                    >
                        <Icon name="fact_check" :size="20" />
                        {{ t('backup.destinations.check') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        data-action="destination-toggle"
                        @select="toggle(destination)"
                    >
                        <Icon
                            :name="
                                destination.enabled
                                    ? 'pause_circle'
                                    : 'play_circle'
                            "
                            :size="20"
                        />
                        {{
                            destination.enabled
                                ? t('backup.destinations.turnOff')
                                : t('backup.destinations.turnOn')
                        }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant="destructive"
                        data-action="destination-remove"
                        @select="askRemove(destination)"
                    >
                        <Icon name="delete" :size="20" />
                        {{ t('backup.destinations.remove') }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>

        <div
            class="grid gap-3 px-5 py-4"
            :class="{ 'border-t border-outline-variant/60': hasDestinations }"
            data-backups="add"
        >
            <p
                v-if="!hasDestinations"
                class="type-body-medium text-on-surface-variant"
            >
                {{ t('backup.destinations.empty') }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <span class="me-1 type-label-large text-on-surface-variant">
                    {{ t('backup.destinations.add') }}
                </span>
                <Button
                    v-if="!hasDisk"
                    variant="outlined"
                    size="sm"
                    :disabled="!restic"
                    data-action="add-disk"
                    @click="diskOpen = true"
                >
                    <Icon name="hard_drive" :size="18" />
                    {{ t('backup.destinations.kinds.disk') }}
                </Button>
                <Button
                    variant="outlined"
                    size="sm"
                    :disabled="!restic"
                    data-action="add-sftp"
                    @click="sftpOpen = true"
                >
                    <Icon name="dns" :size="18" />
                    {{ t('backup.destinations.kinds.sftp') }}
                </Button>
                <Button
                    variant="outlined"
                    size="sm"
                    :disabled="!restic"
                    data-action="add-s3"
                    @click="s3Open = true"
                >
                    <Icon name="cloud" :size="18" />
                    {{ t('backup.destinations.kinds.s3') }}
                </Button>
            </div>
            <p v-if="!restic" class="type-body-small text-error">
                {{ t('backup.reasons.not_installed') }}
            </p>
        </div>
    </SettingsSection>

    <!-- When and how many; the recovery key -->
    <div class="grid gap-4 md:grid-cols-2">
        <SettingsSection
            :title="t('backup.schedule.title')"
            padded
            data-backups="schedule"
        >
            <div class="grid gap-4">
                <div class="grid gap-2">
                    <Label id="backup-time-label">{{
                        t('backup.schedule.time')
                    }}</Label>
                    <Select
                        :model-value="schedule.time"
                        :disabled="savingSchedule"
                        @update:model-value="onTime"
                    >
                        <SelectTrigger
                            class="w-full"
                            aria-labelledby="backup-time-label"
                            data-backup-time
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent class="max-h-72">
                            <SelectItem
                                v-for="time in timeOptions"
                                :key="time"
                                :value="time"
                            >
                                {{ t('backup.schedule.at', { time }) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <div class="grid gap-2">
                    <Label id="backup-keep-label">{{
                        t('backup.schedule.keep')
                    }}</Label>
                    <Select
                        :model-value="keepKey(schedule.keep)"
                        :disabled="savingSchedule"
                        @update:model-value="onKeep"
                    >
                        <SelectTrigger
                            class="w-full"
                            aria-labelledby="backup-keep-label"
                            data-backup-keep
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="option in keepOptions"
                                :key="keepKey(option)"
                                :value="keepKey(option)"
                            >
                                {{ keepLabel(option) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <p class="type-body-small text-on-surface-variant">
                    {{
                        t('backup.schedule.check', {
                            time: schedule.check_time,
                        })
                    }}
                    {{ t('backup.schedule.zone', { zone: schedule.timezone }) }}
                </p>
            </div>
        </SettingsSection>

        <section class="grid content-start gap-2" data-backups="key">
            <h2 class="px-4 type-title-small text-primary">
                {{ t('backup.key.title') }}
            </h2>
            <div
                class="grid gap-3 rounded-3xl bg-tertiary-container p-4 text-on-tertiary-container sm:p-5"
            >
                <p class="flex items-center gap-2 type-title-medium">
                    <Icon name="key" :size="22" class="shrink-0" />
                    {{
                        recoveryKey.exists && !recoveryKey.seen_at
                            ? t('backup.key.saveTitle')
                            : t('backup.key.title')
                    }}
                </p>
                <p class="type-body-medium">
                    {{
                        recoveryKey.exists
                            ? t('backup.key.text')
                            : t('backup.key.none')
                    }}
                </p>
                <p
                    v-if="recoveryKey.seen_at"
                    class="type-body-small opacity-85"
                >
                    {{
                        t('backup.key.seen', {
                            when: formatDateTime(recoveryKey.seen_at),
                        })
                    }}
                </p>
                <div v-if="recoveryKey.exists" class="flex flex-wrap gap-2">
                    <Button
                        variant="filled"
                        data-action="key-download"
                        @click="downloadKey"
                    >
                        <Icon name="download" :size="18" />
                        {{ t('backup.key.download') }}
                    </Button>
                    <Button
                        variant="outlined"
                        data-action="key-show"
                        @click="showKey"
                    >
                        <Icon name="visibility" :size="18" />
                        {{ t('backup.key.show') }}
                    </Button>
                </div>
            </div>
        </section>
    </div>

    <!-- What is inside -->
    <SettingsSection :title="t('backup.inside.title')" data-backups="inside">
        <SettingsRow
            icon="check_circle"
            :label="t('backup.inside.has')"
            :description="t('backup.inside.hasDetail')"
        />
        <SettingsRow
            icon="do_not_disturb_on"
            :label="t('backup.inside.lacks')"
            :description="t('backup.inside.lacksDetail')"
        />
        <SettingsRow
            icon="lock"
            :label="t('backup.inside.encrypted')"
            :description="t('backup.inside.encryptedDetail')"
        />
    </SettingsSection>

    <!-- The last runs -->
    <SettingsSection
        v-if="hasDestinations || runs.length"
        :title="t('backup.history.title')"
        :padded="!runs.length"
        data-backups="history"
    >
        <template v-if="runs.length">
            <div
                v-for="run in runs"
                :key="run.id"
                class="flex items-center gap-3 py-2.5 ps-5 pe-4 sm:gap-4"
                data-settings-row
                data-run
                :data-status="run.status"
                :data-kind="run.kind"
            >
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-full max-sm:hidden"
                    :class="toneClasses[runTone(run)].icon"
                    aria-hidden="true"
                >
                    <Icon
                        :name="run.kind === 'check' ? 'fact_check' : 'backup'"
                        :size="18"
                    />
                </span>
                <div class="grid min-w-0 flex-1 gap-0.5">
                    <p class="type-body-large text-on-surface">
                        {{ formatDateTime(run.started_at) }}
                        <span class="text-on-surface-variant">
                            ·
                            {{
                                run.destination ??
                                t('backup.history.removedDestination')
                            }}</span
                        >
                    </p>
                    <p
                        class="type-body-medium wrap-anywhere text-on-surface-variant"
                        :title="run.error ?? undefined"
                    >
                        {{ runDetail(run) }}
                    </p>
                </div>
                <span
                    class="shrink-0 rounded-full px-2.5 py-0.5 type-label-small"
                    :class="toneClasses[runTone(run)].pill"
                >
                    {{
                        run.kind === 'check'
                            ? t(`backup.history.check.${run.status}`)
                            : t(`backup.history.status.${run.status}`)
                    }}
                </span>
            </div>
        </template>
        <p v-else class="type-body-medium text-on-surface-variant">
            {{ t('backup.history.empty') }}
        </p>
    </SettingsSection>

    <!-- Getting things back -->
    <SettingsSection
        v-if="destinations.some((d) => d.has_backups)"
        data-backups="recover"
    >
        <SettingsRow
            icon="settings_backup_restore"
            :label="t('backup.recover.title')"
            :description="t('backup.recover.row')"
            :href="recoverRoute.url()"
            data-action="recover-files"
        />
        <SettingsRow
            icon="healing"
            :label="t('backup.broken.title')"
            :description="t('backup.broken.row')"
            clickable
            data-action="server-broken"
            @click="brokenOpen = true"
        >
            <Icon
                name="chevron_right"
                :size="22"
                class="text-on-surface-variant"
            />
        </SettingsRow>
    </SettingsSection>

    <!-- Who hears about a failed backup -->
    <SettingsSection data-backups="alerts">
        <SettingsRow
            icon="outgoing_mail"
            :label="t('backup.emails.title')"
            :description="
                alertsTo.length
                    ? t('backup.emails.on', { address: alertsTo.join(', ') })
                    : t('backup.emails.off')
            "
            :href="emailSettings.url()"
            data-action="backup-alerts"
        />
    </SettingsSection>

    <!-- On this server: the dump, the integrity check, the host's own job -->
    <SettingsSection
        :title="t('backup.server.title')"
        :description="t('backup.server.description')"
        data-backups="parts"
    >
        <div
            v-for="row in serverRows"
            :key="row.key"
            class="flex items-start gap-4 px-5 py-3"
            data-settings-row
            :data-status-row="row.key"
            :data-state="row.state"
        >
            <span
                class="mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-full"
                :class="toneClasses[row.tone].icon"
                aria-hidden="true"
            >
                <Icon :name="row.icon" :size="20" />
            </span>
            <div class="grid min-w-0 flex-1 gap-0.5">
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span class="type-body-large text-on-surface">
                        {{ row.title }}
                    </span>
                    <span
                        class="rounded-full px-2.5 py-0.5 type-label-small"
                        :class="toneClasses[row.tone].pill"
                    >
                        {{ t(`backup.status.states.${row.state}`) }}
                    </span>
                </p>
                <p
                    class="type-body-medium wrap-anywhere text-on-surface-variant"
                    :title="row.headlineTitle"
                >
                    {{ row.headline }}
                </p>
                <p
                    v-for="(line, index) in row.lines"
                    :key="index"
                    class="type-body-small wrap-anywhere text-on-surface-variant"
                    :class="{
                        'mt-0.5 max-h-28 overflow-y-auto rounded-xl bg-surface-container-highest px-2.5 py-2 font-mono break-all text-on-surface':
                            line.mono,
                    }"
                >
                    {{ line.text }}
                </p>
            </div>
        </div>
    </SettingsSection>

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
                {{ t('backup.list.emptyHint', { time: schedule.time }) }}
            </p>
        </div>
    </SettingsSection>

    <!-- A host with its own backup job: what it has to copy -->
    <template v-if="hostJob">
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
                            t('backup.coverage.noLocal', {
                                disk: paths.blob_disk,
                            })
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
                        :name="
                            copiedKey === item.key ? 'check' : 'content_copy'
                        "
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
    </template>

    <!-- Dialogs -->
    <AddDiskDialog v-model:open="diskOpen" :disk="disk" @added="onAdded" />
    <AddSftpDialog v-model:open="sftpOpen" @added="onAdded" />
    <AddS3Dialog v-model:open="s3Open" @added="onAdded" />
    <ServerBrokenDialog v-model:open="brokenOpen" />

    <RecoveryKeyDialog
        v-model:open="keyOpen"
        :sheet="keySheet"
        :fresh="keyFresh"
        @saved="keySaved"
    />

    <ConfirmDialog
        v-model:open="removeOpen"
        destructive
        icon="delete"
        :busy="removing"
        :title="t('backup.destinations.removeTitle')"
        :description="
            t('backup.destinations.removeDescription', {
                name: removeTarget?.name ?? '',
                location: removeTarget?.location ?? '',
            })
        "
        :confirm-label="
            removing
                ? t('backup.destinations.removing')
                : t('backup.destinations.remove')
        "
        :confirm-attrs="{ 'data-action': 'confirm-remove' }"
        @confirm="confirmRemove"
    />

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

    <!-- Password before a dump download or the recovery key -->
    <Dialog v-model:open="passwordOpen">
        <DialogContent class="sm:max-w-[28rem]">
            <form class="grid gap-6" @submit.prevent="confirmPassword">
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
                            {{
                                passwordPurpose === 'key'
                                    ? t('backup.password.keyDescription')
                                    : t('backup.password.description')
                            }}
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
                                confirming ? 'progress_activity' : 'lock_open'
                            "
                            :size="18"
                            :class="{ 'animate-spin': confirming }"
                        />
                        {{
                            confirming
                                ? t('backup.password.confirming')
                                : passwordPurpose === 'key'
                                  ? t('backup.password.continue')
                                  : t('backup.password.confirm')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
