<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import { formatBytes } from '@/composables/useFormat';
import {
    isOpenStatus,
    isProblem,
    onBatchFinished,
    startLiveActivity,
    stopLiveActivity,
    summarize,
    useLiveActivity,
} from '@/composables/useLiveActivity';
import type {
    ActivityBatch,
    ActivityFile,
    BatchSummary,
} from '@/composables/useLiveActivity';
import { platformIcon } from '@/lib/devices';

/**
 * What the user's other clients are uploading (the phone app, a desktop
 * client, another browser tab, visitors of an upload-only link), as a
 * pill in the header that opens a card: who, how far ("3 of 12 files,
 * 45%"), each file with its progress, and a summary with a link to the
 * folder once they are done. Uploads of this tab are not here: they have
 * the upload panel. Data: composables/useLiveActivity.ts.
 */
const { t, te } = useI18n();
const activity = useLiveActivity();

const open = ref(false);
/** Batches whose file list is unfolded in the card. */
const expanded = ref(new Set<string>());

/** Most file rows listed per batch. */
const FILE_ROWS = 50;

/** A finished batch stays in the pill this long (the card keeps it longer). */
const PILL_DONE_MS = 12_000;

// ── Labels ─────────────────────────────────────────────────────────────────

function sourceName(batch: ActivityBatch): string {
    const source = batch.source;

    switch (source.kind) {
        case 'device':
            return source.name
                ? t('activity.source.device', { name: source.name })
                : t('activity.source.deviceUnknown');
        case 'link':
            return source.name
                ? t('activity.source.link', { name: source.name })
                : t('activity.source.linkUnknown');
        default:
            if (source.same_browser) {
                return t('activity.source.otherTab');
            }

            return source.name
                ? t('activity.source.browser', { name: source.name })
                : t('activity.source.browserUnknown');
    }
}

/** The short name for the pill and toasts ("Pixel 8", "Camera"). */
function shortName(batch: ActivityBatch): string {
    if (batch.source.kind === 'link') {
        return batch.source.name ?? t('activity.source.linkUnknown');
    }

    return sourceName(batch);
}

function sourceIcon(batch: ActivityBatch): string {
    switch (batch.source.kind) {
        case 'device':
            return platformIcon(batch.source.platform);
        case 'link':
            return 'link';
        default:
            return batch.source.same_browser ? 'tab' : 'language';
    }
}

function percent(value: number): string {
    return `${Math.floor(value * 100)}%`;
}

function reasonText(reason: string | null): string {
    if (reason && te(`activity.reasons.${reason}`)) {
        return t(`activity.reasons.${reason}`);
    }

    if (reason && te(`upload.errors.${reason}`)) {
        return t(`upload.errors.${reason}`);
    }

    return t('activity.reasons.unknown');
}

function fileStatus(file: ActivityFile): string {
    const sizes = {
        received: formatBytes(file.received),
        size: formatBytes(file.size),
    };

    switch (file.status) {
        case 'active':
            return file.rate > 0
                ? `${t('activity.file.progress', sizes)} · ${t('activity.batch.speed', { speed: formatBytes(file.rate) })}`
                : t('activity.file.progress', sizes);
        case 'stalled':
            return t('activity.file.stalled', sizes);
        case 'completed': {
            const outcome = file.outcome ?? 'created';

            return te(`activity.file.${outcome}`)
                ? t(`activity.file.${outcome}`)
                : t('activity.file.created');
        }
        case 'cancelled':
            return t('activity.file.cancelled');
        case 'gone':
            return t('activity.file.gone');
        case 'error':
            return t('activity.file.error', {
                reason: reasonText(file.reason),
            });
        default:
            return t('activity.file.failed', {
                reason: reasonText(file.reason),
            });
    }
}

function folderLabel(name: string | null | false): string | null {
    if (name === false) {
        return null;
    }

    return name ?? t('activity.rootFolder');
}

function folderHref(id: string | null): string {
    return id === null ? '/files' : `/files/${id}`;
}

function title(batch: ActivityBatch): string {
    if (batch.source.kind === 'link') {
        return sourceName(batch);
    }

    return batch.finishedAt === null
        ? t('activity.batch.uploading', { name: sourceName(batch) })
        : t('activity.batch.uploaded', { name: sourceName(batch) });
}

function subtitle(batch: ActivityBatch, sum: BatchSummary): string {
    if (batch.finishedAt === null) {
        const running = batch.files.some((file) => file.status === 'active');

        if (!running) {
            return t('activity.batch.stalled', { name: shortName(batch) });
        }

        const parts = [
            t(
                'activity.batch.progress',
                {
                    done: sum.done,
                    total: sum.total,
                    percent: percent(sum.progress),
                },
                sum.total,
            ),
        ];

        if (sum.rate > 0) {
            parts.push(
                t('activity.batch.speed', { speed: formatBytes(sum.rate) }),
            );
        }

        return parts.join(' · ');
    }

    if (sum.done === 0 && sum.failed === 0) {
        return t('activity.batch.allCancelled');
    }

    if (sum.done === 0) {
        return t('activity.batch.allFailed', { n: sum.failed }, sum.failed);
    }

    if (sum.failed > 0) {
        return t('activity.batch.summaryFailures', {
            done: sum.done,
            failed: sum.failed,
        });
    }

    if (!sum.oneFolder || sum.folderName === false) {
        return t('activity.batch.summaryMany', { n: sum.done }, sum.done);
    }

    return sum.folderName === null
        ? t('activity.batch.summaryRoot', { n: sum.done }, sum.done)
        : t(
              'activity.batch.summary',
              { n: sum.done, folder: sum.folderName },
              sum.done,
          );
}

// ── What the pill shows ─────────────────────────────────────────────────────

const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | null = null;

const entries = computed(() =>
    activity.batches.value.map((batch) => ({
        batch,
        sum: summarize(batch),
    })),
);

/** Batches the pill speaks for: running ones, fresh results, problems. */
const pillEntries = computed(() =>
    entries.value.filter(
        ({ batch, sum }) =>
            batch.finishedAt === null ||
            sum.failed > 0 ||
            now.value - batch.finishedAt < PILL_DONE_MS,
    ),
);

const visible = computed(() => pillEntries.value.length > 0 || open.value);

const lead = computed(() => pillEntries.value[0] ?? entries.value[0] ?? null);

const running = computed(() =>
    pillEntries.value.filter(({ batch }) => batch.finishedAt === null),
);

const hasProblem = computed(() =>
    pillEntries.value.some(({ sum }) => sum.failed > 0),
);

/** Progress over every running batch, for the ring. */
const overall = computed(() => {
    let bytes = 0;
    let received = 0;

    for (const { sum } of running.value) {
        bytes += sum.bytes;
        received += sum.received;
    }

    return bytes > 0 ? received / bytes : 0;
});

const pillText = computed(() => {
    const entry = lead.value;

    if (!entry) {
        return '';
    }

    const name = shortName(entry.batch);

    if (entry.batch.finishedAt === null) {
        return t('activity.pill.uploading', {
            name,
            percent: percent(entry.sum.progress),
        });
    }

    if (entry.sum.failed > 0) {
        return t('activity.pill.problem', { name });
    }

    return t('activity.pill.done', { n: entry.sum.done, name }, entry.sum.done);
});

const extra = computed(() => Math.max(0, pillEntries.value.length - 1));

const pillLabel = computed(() =>
    [t('activity.label'), pillText.value].filter(Boolean).join(': '),
);

// Ring geometry (r = 14 in a 32 x 32 box).
const RING = 2 * Math.PI * 14;

// ── Files of a batch ───────────────────────────────────────────────────────

function toggle(key: string): void {
    const next = new Set(expanded.value);

    if (next.has(key)) {
        next.delete(key);
    } else {
        next.add(key);
    }

    expanded.value = next;
}

/** Running first, then problems, then the most recent. */
function orderedFiles(batch: ActivityBatch): ActivityFile[] {
    const rank = (file: ActivityFile) =>
        isOpenStatus(file.status) ? 0 : isProblem(file.status) ? 1 : 2;

    return [...batch.files]
        .sort((a, b) => rank(a) - rank(b) || b.updatedAt - a.updatedAt)
        .slice(0, FILE_ROWS);
}

function fileProgress(file: ActivityFile): number {
    if (file.status === 'completed') {
        return 1;
    }

    return file.size > 0 ? Math.min(1, file.received / file.size) : 0;
}

function dismiss(key: string): void {
    activity.dismiss(key);

    if (activity.batches.value.length === 0) {
        open.value = false;
    }
}

// ── Toasts when another client finishes (only with the card closed) ────────

function announce(batch: ActivityBatch): void {
    if (open.value) {
        return;
    }

    const sum = summarize(batch);
    const name = shortName(batch);

    if (sum.done === 0 && sum.failed === 0) {
        return;
    }

    const action =
        sum.done > 0 && sum.folderName !== false && sum.oneFolder
            ? {
                  label: t('activity.toast.open'),
                  onClick: () => router.visit(folderHref(sum.folderId)),
              }
            : undefined;

    if (sum.done === 0) {
        toast.error(
            t('activity.toast.failed', { name, n: sum.failed }, sum.failed),
        );
    } else if (sum.failed > 0) {
        toast.warning(
            t('activity.toast.doneWithFailures', {
                name,
                done: sum.done,
                failed: sum.failed,
            }),
            { action },
        );
    } else {
        toast.success(
            t('activity.toast.done', { name, n: sum.done }, sum.done),
            {
                action,
            },
        );
    }
}

let offFinished: (() => void) | null = null;

onMounted(() => {
    startLiveActivity();
    offFinished = onBatchFinished(announce);
    // "x seconds" in the pill window: a light tick, only while shown.
    clock = setInterval(() => {
        if (entries.value.length > 0) {
            now.value = Date.now();
        }
    }, 2_000);
});

onBeforeUnmount(() => {
    stopLiveActivity();
    offFinished?.();

    if (clock !== null) {
        clearInterval(clock);
    }
});

// Nothing left to show: the card closes itself.
watch(
    () => activity.batches.value.length,
    (count) => {
        if (count === 0) {
            open.value = false;
        }
    },
);
</script>

<template>
    <PopoverRoot v-model:open="open">
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0 scale-90"
            leave-active-class="transition duration-150 ease-in"
            leave-to-class="opacity-0 scale-90"
        >
            <PopoverTrigger
                v-if="visible && lead"
                class="flex h-9 max-w-[16rem] shrink-0 items-center gap-2 rounded-full border py-0.5 pr-3 pl-0.5 text-[13px] font-medium transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none max-sm:pr-0.5"
                :class="
                    hasProblem && running.length === 0
                        ? 'border-error/40 bg-error-container text-on-error-container hover:bg-error-container/80'
                        : 'border-outline-variant bg-surface-container-low text-on-surface hover:bg-surface-container'
                "
                :aria-label="pillLabel"
                :title="pillLabel"
                data-shell="live-activity"
            >
                <span
                    class="relative flex h-8 w-8 shrink-0 items-center justify-center"
                >
                    <svg
                        v-if="running.length > 0"
                        class="absolute inset-0 -rotate-90"
                        viewBox="0 0 32 32"
                        aria-hidden="true"
                    >
                        <circle
                            cx="16"
                            cy="16"
                            r="14"
                            fill="none"
                            stroke-width="2.5"
                            class="stroke-outline-variant/60"
                        />
                        <circle
                            cx="16"
                            cy="16"
                            r="14"
                            fill="none"
                            stroke-width="2.5"
                            stroke-linecap="round"
                            class="stroke-primary transition-[stroke-dashoffset] duration-700 ease-out"
                            :stroke-dasharray="RING"
                            :stroke-dashoffset="RING * (1 - overall)"
                        />
                    </svg>
                    <span
                        class="flex h-6 w-6 items-center justify-center rounded-full"
                        :class="
                            running.length > 0
                                ? 'text-primary'
                                : hasProblem
                                  ? 'text-error'
                                  : 'bg-primary text-on-primary'
                        "
                    >
                        <Icon
                            :name="
                                running.length > 0
                                    ? sourceIcon(lead.batch)
                                    : hasProblem
                                      ? 'error'
                                      : 'check'
                            "
                            :size="running.length > 0 ? 17 : 15"
                        />
                    </span>
                </span>
                <span class="truncate max-sm:hidden">{{ pillText }}</span>
                <span
                    v-if="extra > 0"
                    class="rounded-full bg-primary/12 px-1.5 text-[11px] font-semibold text-primary max-sm:hidden"
                >
                    {{ t('activity.pill.more', { n: extra }) }}
                </span>
            </PopoverTrigger>
        </Transition>

        <PopoverPortal>
            <PopoverContent
                side="bottom"
                align="end"
                :side-offset="8"
                :collision-padding="12"
                class="z-50 flex max-h-[min(70dvh,34rem)] w-[min(24rem,calc(100vw-1.5rem))] flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface text-on-surface shadow-xl data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95"
                data-shell="live-activity-card"
            >
                <div
                    class="flex items-center gap-2 border-b border-outline-variant px-4 py-3"
                >
                    <Icon
                        name="devices"
                        :size="18"
                        class="text-on-surface-variant"
                    />
                    <h2 class="text-[14px] font-semibold">
                        {{ t('activity.label') }}
                    </h2>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto">
                    <section
                        v-for="{ batch, sum } in entries"
                        :key="batch.key"
                        class="border-b border-outline-variant/60 px-4 py-3 last:border-b-0"
                        :data-activity-source="batch.source.kind"
                    >
                        <div class="flex items-start gap-3">
                            <span
                                class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl"
                                :class="
                                    batch.finishedAt === null
                                        ? 'bg-primary-container/25 text-primary'
                                        : sum.failed > 0
                                          ? 'bg-error-container text-on-error-container'
                                          : 'bg-surface-container text-on-surface-variant'
                                "
                            >
                                <Icon :name="sourceIcon(batch)" :size="20" />
                            </span>

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[14px] font-medium">
                                    {{ title(batch) }}
                                </p>
                                <p
                                    class="text-[12px] text-on-surface-variant"
                                    aria-live="polite"
                                >
                                    {{ subtitle(batch, sum) }}
                                </p>
                            </div>

                            <button
                                v-if="batch.finishedAt !== null"
                                type="button"
                                class="-mt-1 -mr-2 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                                :aria-label="t('activity.batch.dismiss')"
                                :title="t('activity.batch.dismiss')"
                                @click="dismiss(batch.key)"
                            >
                                <Icon name="close" :size="18" />
                            </button>
                        </div>

                        <div
                            v-if="batch.finishedAt === null"
                            class="mt-2.5 h-1.5 overflow-hidden rounded-full bg-surface-container-high"
                            role="progressbar"
                            :aria-valuenow="Math.floor(sum.progress * 100)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <div
                                class="h-full rounded-full bg-primary transition-[width] duration-700 ease-out"
                                :style="{ width: percent(sum.progress) }"
                            />
                        </div>

                        <div
                            class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1"
                        >
                            <button
                                type="button"
                                class="flex items-center gap-1 rounded-md text-[12px] font-medium text-on-surface-variant hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                                :aria-expanded="expanded.has(batch.key)"
                                @click="toggle(batch.key)"
                            >
                                <Icon
                                    :name="
                                        expanded.has(batch.key)
                                            ? 'expand_less'
                                            : 'expand_more'
                                    "
                                    :size="16"
                                />
                                {{
                                    expanded.has(batch.key)
                                        ? t('activity.batch.hideFiles')
                                        : t('activity.batch.showFiles')
                                }}
                            </button>

                            <Link
                                v-if="sum.done > 0 && sum.folderName !== false"
                                :href="folderHref(sum.folderId)"
                                class="ml-auto flex items-center gap-1 rounded-md text-[12px] font-medium text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                                @click="open = false"
                            >
                                <Icon name="folder_open" :size="16" />
                                {{ t('activity.batch.openFolder') }}
                            </Link>
                        </div>

                        <ul
                            v-if="expanded.has(batch.key)"
                            class="mt-2 space-y-2"
                        >
                            <li
                                v-for="file in orderedFiles(batch)"
                                :key="file.id"
                                class="min-w-0"
                                :data-activity-status="file.status"
                            >
                                <div class="flex items-center gap-2">
                                    <Icon
                                        :name="
                                            file.status === 'completed'
                                                ? 'check_circle'
                                                : isProblem(file.status)
                                                  ? 'error'
                                                  : file.status === 'cancelled'
                                                    ? 'block'
                                                    : file.status === 'stalled'
                                                      ? 'pause_circle'
                                                      : 'upload'
                                        "
                                        :size="16"
                                        :fill="file.status === 'completed'"
                                        class="shrink-0"
                                        :class="
                                            file.status === 'completed'
                                                ? 'text-primary'
                                                : isProblem(file.status)
                                                  ? 'text-error'
                                                  : 'text-on-surface-variant'
                                        "
                                    />
                                    <span
                                        class="min-w-0 flex-1 truncate text-[13px]"
                                    >
                                        {{ file.name }}
                                    </span>
                                </div>
                                <div
                                    v-if="isOpenStatus(file.status)"
                                    class="mt-1 ml-6 h-1 overflow-hidden rounded-full bg-surface-container-high"
                                >
                                    <div
                                        class="h-full rounded-full transition-[width] duration-700 ease-out"
                                        :class="
                                            file.status === 'stalled'
                                                ? 'bg-outline'
                                                : 'bg-primary'
                                        "
                                        :style="{
                                            width: percent(fileProgress(file)),
                                        }"
                                    />
                                </div>
                                <p
                                    class="mt-0.5 ml-6 truncate text-[11.5px]"
                                    :class="
                                        isProblem(file.status)
                                            ? 'text-error'
                                            : 'text-on-surface-variant'
                                    "
                                >
                                    {{ fileStatus(file) }}
                                    <template
                                        v-if="
                                            !sum.oneFolder &&
                                            folderLabel(file.folder)
                                        "
                                    >
                                        ·
                                        {{
                                            t('activity.batch.in', {
                                                folder: folderLabel(
                                                    file.folder,
                                                ),
                                            })
                                        }}
                                    </template>
                                </p>
                            </li>
                            <li
                                v-if="batch.files.length > FILE_ROWS"
                                class="ml-6 text-[12px] text-on-surface-variant"
                            >
                                {{
                                    t(
                                        'activity.batch.moreFiles',
                                        { n: batch.files.length - FILE_ROWS },
                                        batch.files.length - FILE_ROWS,
                                    )
                                }}
                            </li>
                        </ul>
                    </section>
                </div>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
