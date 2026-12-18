<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import UploadConflictDialog from '@/components/UploadConflictDialog.vue';
import { useFormat } from '@/composables/useFormat';
import { useUpload } from '@/composables/useUpload';
import type { ConflictChoice, UploadItem } from '@/composables/useUpload';

/**
 * The upload panel, mounted once in AppLayout so it stays on screen (and
 * the uploads keep going) while the user moves between pages: a bar with
 * the progress of everything, which opens into one row per file.
 */
const { t, te } = useI18n();
const { formatBytes } = useFormat();
const page = usePage();
const uploads = useUpload();
const { items, totals, authPaused, offline, pendingConflict } = uploads;

/** Rows rendered at most (thousands of rows would freeze the page). */
const MAX_ROWS = 200;

/** The panel goes away this long after everything went up. */
const AUTO_HIDE_MS = 4000;

const expanded = ref(false);
const hovered = ref(false);

const visible = computed(() => items.value.length > 0);
const active = computed(() => totals.value.active > 0);

// ── Rows ─────────────────────────────────────────────────────────────────────
function isActive(item: UploadItem): boolean {
    return (
        item.status === 'queued' ||
        item.status === 'uploading' ||
        item.status === 'retrying' ||
        item.status === 'paused'
    );
}

/** Past MAX_ROWS the unfinished and failed rows are shown first. */
const rows = computed<UploadItem[]>(() => {
    const list = items.value;

    if (list.length <= MAX_ROWS) {
        return list;
    }

    const important = list.filter(
        (item) => isActive(item) || item.status === 'error',
    );
    const rest = list.filter(
        (item) => !isActive(item) && item.status !== 'error',
    );

    return [...important, ...rest].slice(0, MAX_ROWS);
});

const hiddenRows = computed(() =>
    Math.max(0, items.value.length - rows.value.length),
);

// A clock for the retry countdowns, ticking only while one is shown.
const clock = ref(Date.now());
let clockTimer: ReturnType<typeof setInterval> | null = null;

watch(
    () => totals.value.retrying > 0,
    (retrying) => {
        if (retrying && clockTimer === null) {
            clock.value = Date.now();
            clockTimer = setInterval(() => (clock.value = Date.now()), 500);
        } else if (!retrying && clockTimer !== null) {
            clearInterval(clockTimer);
            clockTimer = null;
        }
    },
    { immediate: true },
);

function errorText(item: UploadItem): string {
    const code = item.errorCode ?? 'unknown';

    if (te(`upload.errors.${code}`)) {
        return t(`upload.errors.${code}`);
    }

    if (item.errorDetail) {
        return item.errorDetail;
    }

    return t('upload.errors.unknown', { status: item.errorStatus ?? '?' });
}

function percent(item: UploadItem): number {
    return item.size > 0
        ? Math.min(100, Math.floor((item.sent / item.size) * 100))
        : 0;
}

function rowText(item: UploadItem): string {
    switch (item.status) {
        case 'queued':
            if (item.stage === 'check') {
                return t('upload.row.checking');
            }

            return item.stage === 'decision'
                ? t('upload.row.decision')
                : t('upload.row.queued');
        case 'uploading': {
            const parts = [`${percent(item)}%`];

            if (item.size > 0) {
                parts.push(
                    `${formatBytes(item.sent)} / ${formatBytes(item.size)}`,
                );
            }

            if (item.speed > 0) {
                parts.push(
                    t('upload.panel.speed', {
                        speed: formatBytes(item.speed),
                    }),
                );
            }

            return parts.join(' · ');
        }
        case 'retrying': {
            const seconds =
                item.retryAt === null
                    ? 0
                    : Math.ceil((item.retryAt - clock.value) / 1000);

            return seconds > 0
                ? t('upload.row.retryingIn', { s: seconds })
                : t('upload.row.retryingNow');
        }
        case 'paused':
            return item.pauseReason === 'auth'
                ? t('upload.row.pausedAuth')
                : t('upload.row.pausedOffline');
        case 'done':
            switch (item.outcome) {
                case 'replaced':
                    return t('upload.row.replaced');
                case 'renamed':
                    return t('upload.row.renamed', {
                        name: item.storedName ?? item.name,
                    });
                case 'unchanged':
                    return t('upload.row.unchanged');
                default:
                    return t('upload.row.done');
            }
        case 'skipped':
            return t('upload.row.skipped');
        case 'canceled':
            return t('upload.row.canceled');
        case 'error':
            return errorText(item);
    }

    return '';
}

function rowIcon(item: UploadItem): { name: string; tone: string } {
    switch (item.status) {
        case 'done':
            return {
                name: 'check_circle',
                tone: 'text-success',
            };
        case 'skipped':
            return { name: 'redo', tone: 'text-on-surface-variant' };
        case 'canceled':
            return { name: 'block', tone: 'text-on-surface-variant' };
        case 'error':
            return { name: 'error', tone: 'text-error' };
        case 'retrying':
            return { name: 'sync_problem', tone: 'text-tertiary' };
        case 'paused':
            return { name: 'pause_circle', tone: 'text-tertiary' };
        case 'uploading':
            return { name: 'upload', tone: 'text-primary' };
        default:
            return { name: 'schedule', tone: 'text-on-surface-variant' };
    }
}

// ── Summary ──────────────────────────────────────────────────────────────────
function duration(seconds: number): string {
    if (seconds >= 3600) {
        return t('upload.duration.hours', {
            h: Math.floor(seconds / 3600),
            m: Math.floor((seconds % 3600) / 60),
        });
    }

    if (seconds >= 60) {
        return t('upload.duration.minutes', { m: Math.ceil(seconds / 60) });
    }

    return t('upload.duration.seconds', { s: Math.max(1, seconds) });
}

const preparing = computed(
    () =>
        active.value &&
        items.value.every(
            (item) =>
                !isActive(item) ||
                (item.status === 'queued' && item.stage === 'check'),
        ),
);

const summary = computed(() => {
    const total = totals.value;

    if (authPaused.value && total.active > 0) {
        return t('upload.panel.pausedAuth');
    }

    if (offline.value && total.active > 0) {
        return t('upload.panel.pausedOffline');
    }

    if (pendingConflict.value) {
        return t('upload.panel.waitingDecision');
    }

    if (total.active > 0) {
        if (preparing.value) {
            return t('upload.panel.preparing', total.active);
        }

        if (total.retrying > 0 && total.uploading === 0) {
            return t('upload.panel.retrying');
        }

        return t('upload.panel.uploading', {
            done: total.count - total.active,
            n: total.count,
        });
    }

    if (total.failed > 0) {
        return total.done + total.skipped > 0
            ? t('upload.panel.completeWithFailures', {
                  done: total.done + total.skipped,
                  failed: total.failed,
              })
            : t('upload.panel.allFailed', total.failed);
    }

    if (total.done + total.skipped > 0) {
        return t('upload.panel.complete', total.done + total.skipped);
    }

    return t('upload.panel.allCanceled', total.canceled);
});

const detail = computed(() => {
    const total = totals.value;

    if (total.active === 0 || preparing.value || total.bytes === 0) {
        return '';
    }

    const parts = [`${formatBytes(total.sent)} / ${formatBytes(total.bytes)}`];

    if (total.speed > 0) {
        parts.push(
            t('upload.panel.speed', { speed: formatBytes(total.speed) }),
        );
    }

    if (total.eta !== null && total.eta > 0) {
        parts.push(t('upload.panel.eta', { time: duration(total.eta) }));
    }

    return parts.join(' · ');
});

const summaryIcon = computed(() => {
    const total = totals.value;

    if (total.active > 0) {
        if (authPaused.value || offline.value) {
            return { name: 'pause_circle', tone: 'text-tertiary' };
        }

        return total.retrying > 0 && total.uploading === 0
            ? { name: 'sync_problem', tone: 'text-tertiary' }
            : { name: 'cloud_upload', tone: 'text-primary' };
    }

    if (total.failed > 0) {
        return { name: 'error', tone: 'text-error' };
    }

    return total.done + total.skipped > 0
        ? { name: 'check_circle', tone: 'text-success' }
        : { name: 'block', tone: 'text-on-surface-variant' };
});

// A new failure opens the list so the reason is seen.
watch(
    () => totals.value.failed,
    (failed, before) => {
        if (failed > (before ?? 0)) {
            expanded.value = true;
        }
    },
);

// ── Actions ──────────────────────────────────────────────────────────────────
function close(): void {
    uploads.clearFinished();
    expanded.value = false;
}

function onChoose(choice: ConflictChoice): void {
    const request = pendingConflict.value;

    if (request) {
        uploads.resolveConflict(request.batchId, choice);
    }
}

// ── Auto-hide after success ──────────────────────────────────────────────────
let hideTimer: ReturnType<typeof setTimeout> | null = null;

function clearHideTimer(): void {
    if (hideTimer !== null) {
        clearTimeout(hideTimer);
        hideTimer = null;
    }
}

function scheduleHide(): void {
    clearHideTimer();

    const total = totals.value;

    if (
        total.count === 0 ||
        total.active > 0 ||
        total.failed > 0 ||
        hovered.value
    ) {
        return;
    }

    hideTimer = setTimeout(() => {
        hideTimer = null;

        const now = totals.value;

        if (now.active === 0 && now.failed === 0 && !hovered.value) {
            close();
        }
    }, AUTO_HIDE_MS);
}

watch(
    () => [
        totals.value.count,
        totals.value.active,
        totals.value.failed,
        hovered.value,
    ],
    scheduleHide,
);

// ── Refresh the page underneath as files land ───────────────────────────────
let reloadTimer: ReturnType<typeof setTimeout> | null = null;

function reloadListing(): void {
    reloadTimer = null;

    const props = page.props as Record<string, unknown>;
    const only = ['storage'];

    if (page.component === 'files/Index') {
        only.push('items');

        if ('itemsMeta' in props) {
            only.push('itemsMeta');
        }
    } else if (page.component === 'photos/Index' && 'photos' in props) {
        // 'photos' is an infinite-scroll prop: reload it from the top
        // (the new photos land anywhere in the timeline) instead of
        // merging page 1 onto the pages already loaded.
        only.push('photos', 'total', 'undated');
        router.reload({ only, reset: ['photos'] });

        return;
    }

    router.reload({ only });
}

watch(uploads.completions, () => {
    if (reloadTimer !== null) {
        clearTimeout(reloadTimer);
    }

    // Debounced: a batch of small files makes one request, not hundreds.
    reloadTimer = setTimeout(reloadListing, 800);
});

// ── Leaving the page stops the uploads: ask first ───────────────────────────
useEventListener(window, 'beforeunload', (event: BeforeUnloadEvent) => {
    if (totals.value.active > 0) {
        event.preventDefault();
        // Older browsers need a value to show the confirmation.
        event.returnValue = '';
    }
});

onUnmounted(() => {
    clearHideTimer();

    if (clockTimer !== null) {
        clearInterval(clockTimer);
    }

    if (reloadTimer !== null) {
        clearTimeout(reloadTimer);
    }
});
</script>

<template>
    <UploadConflictDialog :request="pendingConflict" @choose="onChoose" />

    <Teleport to="body">
        <section
            v-if="visible"
            class="fixed inset-x-0 bottom-0 z-45 flex max-h-[80dvh] flex-col overflow-hidden rounded-t-2xl border border-b-0 border-outline-variant bg-surface pb-[env(safe-area-inset-bottom)] shadow-xl sm:inset-x-auto sm:right-4 sm:bottom-4 sm:max-h-[70dvh] sm:w-96 sm:rounded-2xl sm:border-b sm:pb-0"
            :aria-label="t('upload.panel.label')"
            data-upload-panel
            :data-active="active ? 'true' : 'false'"
            @pointerenter="hovered = true"
            @pointerleave="hovered = false"
            @focusin="hovered = true"
            @focusout="hovered = false"
        >
            <!-- Aggregate bar -->
            <div class="shrink-0 px-4 pt-3 pb-3">
                <div class="flex items-center gap-2.5">
                    <Icon
                        :name="summaryIcon.name"
                        :size="20"
                        class="shrink-0"
                        :class="summaryIcon.tone"
                    />
                    <div
                        class="min-w-0 flex-1"
                        role="status"
                        aria-live="polite"
                    >
                        <p
                            class="truncate text-[13px] font-medium text-on-surface"
                            data-upload-summary
                        >
                            {{ summary }}
                        </p>
                        <p
                            v-if="detail"
                            class="truncate text-[11px] text-on-surface-variant tabular-nums"
                        >
                            {{ detail }}
                        </p>
                    </div>
                    <span
                        v-if="active && !preparing"
                        class="shrink-0 text-[12px] font-medium text-on-surface-variant tabular-nums"
                    >
                        {{ totals.percent }}%
                    </span>
                    <button
                        type="button"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        :aria-expanded="expanded"
                        :aria-label="
                            expanded
                                ? t('upload.panel.collapse')
                                : t('upload.panel.expand')
                        "
                        :title="
                            expanded
                                ? t('upload.panel.collapse')
                                : t('upload.panel.expand')
                        "
                        data-upload-toggle
                        @click="expanded = !expanded"
                    >
                        <Icon
                            :name="expanded ? 'expand_more' : 'expand_less'"
                            :size="20"
                        />
                    </button>
                    <button
                        v-if="!active"
                        type="button"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        :aria-label="t('upload.panel.close')"
                        :title="t('upload.panel.close')"
                        data-upload-close
                        @click="close"
                    >
                        <Icon name="close" :size="20" />
                    </button>
                </div>

                <div
                    v-if="active"
                    class="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-container-high"
                    role="progressbar"
                    :aria-valuenow="totals.percent"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-label="t('upload.panel.label')"
                >
                    <div
                        class="h-full rounded-full bg-primary transition-all duration-300"
                        :class="
                            totals.sent === 0
                                ? 'w-full animate-pulse opacity-25'
                                : ''
                        "
                        :style="
                            totals.sent > 0
                                ? { width: `${totals.percent}%` }
                                : {}
                        "
                    ></div>
                </div>
            </div>

            <!-- Signed out: the queue waits for the user -->
            <div
                v-if="authPaused && active"
                class="mx-4 mb-3 shrink-0 rounded-xl bg-error-container px-3 py-2.5 text-on-error-container"
                data-upload-auth
            >
                <p class="text-[13px] font-medium">
                    {{ t('upload.panel.authTitle') }}
                </p>
                <p class="mt-0.5 text-[12px]">
                    {{ t('upload.panel.authHint') }}
                </p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <a
                        href="/login"
                        target="_blank"
                        rel="noopener"
                        class="rounded-lg border border-current px-3 py-1.5 text-[12px] font-medium hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    >
                        {{ t('upload.panel.signIn') }}
                    </a>
                    <button
                        type="button"
                        class="rounded-lg bg-primary px-3 py-1.5 text-[12px] font-medium text-on-primary hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                        data-upload-resume
                        @click="uploads.resume()"
                    >
                        {{ t('upload.panel.resume') }}
                    </button>
                </div>
            </div>

            <p
                v-else-if="offline && active"
                class="mx-4 mb-3 shrink-0 rounded-xl bg-surface-container-high px-3 py-2 text-[12px] text-on-surface-variant"
            >
                {{ t('upload.panel.offlineHint') }}
            </p>

            <!-- One row per file -->
            <template v-if="expanded">
                <ul
                    class="min-h-0 flex-1 overflow-y-auto border-t border-outline-variant/60"
                    data-upload-rows
                >
                    <li
                        v-for="item in rows"
                        :key="item.id"
                        class="flex items-center gap-2.5 px-4 py-2"
                        data-upload-row
                        :data-status="item.status"
                    >
                        <Icon
                            :name="rowIcon(item).name"
                            :size="18"
                            class="shrink-0"
                            :class="rowIcon(item).tone"
                        />
                        <div class="min-w-0 flex-1">
                            <p
                                class="truncate text-[13px] text-on-surface"
                                :title="
                                    item.relativePath
                                        ? `${item.relativePath}/${item.name}`
                                        : item.name
                                "
                            >
                                {{ item.name }}
                                <span
                                    v-if="item.relativePath"
                                    class="text-[11px] text-on-surface-variant"
                                >
                                    {{
                                        t('upload.row.in', {
                                            path: item.relativePath,
                                        })
                                    }}
                                </span>
                            </p>
                            <p
                                class="truncate text-[11px] tabular-nums"
                                :class="
                                    item.status === 'error'
                                        ? 'text-error'
                                        : 'text-on-surface-variant'
                                "
                                :title="rowText(item)"
                            >
                                {{ rowText(item) }}
                            </p>
                            <div
                                v-if="
                                    item.status === 'uploading' ||
                                    item.status === 'retrying' ||
                                    item.status === 'paused'
                                "
                                class="mt-1 h-1 overflow-hidden rounded-full bg-surface-container-high"
                            >
                                <div
                                    class="h-full rounded-full transition-all duration-300"
                                    :class="
                                        item.status === 'uploading'
                                            ? 'bg-primary'
                                            : 'bg-tertiary'
                                    "
                                    :style="{ width: `${percent(item)}%` }"
                                ></div>
                            </div>
                        </div>
                        <button
                            v-if="isActive(item)"
                            type="button"
                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container hover:text-error focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                            :aria-label="
                                t('upload.row.cancel', { name: item.name })
                            "
                            :title="t('upload.row.cancel', { name: item.name })"
                            data-upload-cancel
                            @click="uploads.cancel(item.id)"
                        >
                            <Icon name="close" :size="18" />
                        </button>
                        <button
                            v-else-if="
                                item.status === 'error' ||
                                item.status === 'canceled'
                            "
                            type="button"
                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                            :aria-label="
                                t('upload.row.retry', { name: item.name })
                            "
                            :title="t('upload.row.retry', { name: item.name })"
                            data-upload-retry
                            @click="uploads.retry(item.id)"
                        >
                            <Icon name="refresh" :size="18" />
                        </button>
                    </li>
                    <li
                        v-if="hiddenRows > 0"
                        class="px-4 py-2 text-[12px] text-on-surface-variant"
                    >
                        {{ t('upload.panel.more', hiddenRows) }}
                    </li>
                </ul>

                <div
                    class="flex shrink-0 flex-wrap justify-end gap-1 border-t border-outline-variant/60 px-3 py-2"
                >
                    <button
                        v-if="totals.failed > 0"
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-[12px] font-medium text-primary transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        data-upload-retry-failed
                        @click="uploads.retry()"
                    >
                        {{ t('upload.panel.retryFailed') }}
                    </button>
                    <button
                        v-if="totals.count > totals.active"
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-[12px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        data-upload-clear
                        @click="uploads.clearFinished()"
                    >
                        {{ t('upload.panel.clearFinished') }}
                    </button>
                    <button
                        v-if="active"
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-[12px] font-medium text-error transition-colors hover:bg-error-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        data-upload-cancel-all
                        @click="uploads.cancelAll()"
                    >
                        {{ t('upload.panel.cancelAll') }}
                    </button>
                </div>
            </template>
        </section>
    </Teleport>
</template>
