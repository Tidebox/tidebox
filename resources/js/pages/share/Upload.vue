<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { formatBytes, formatDateTime } from '@/composables/useFormat';
import { createUploadClient, UploadError } from '@/lib/uploadClient';
import type { RetryInfo, UploadHooks } from '@/lib/uploadClient';

/**
 * The drop page of an upload-only link (a "file request"). Visitors send
 * files into the shared folder with the resumable upload protocol
 * (routes/web/share-upload.php); they never see what is in the folder, and
 * a finished upload tells them only that it arrived. Two files go at a
 * time; each can be canceled or tried again.
 */
const props = defineProps<{
    token: string;
    folder_name: string;
    /** Largest file the link takes, in bytes (0: no limit of its own). */
    max_bytes: number;
    expires_at: string | null;
}>();

const { t } = useI18n();

const pageUrl = `/s/${encodeURIComponent(props.token)}`;

const client = createUploadClient({
    baseUrl: `${pageUrl}/uploads`,
    // The link's own page hands out a fresh CSRF cookie after a 419.
    xsrfRefreshUrl: pageUrl,
});

/** Files sent at the same time. */
const PARALLEL = 2;

type ItemState =
    | 'waiting'
    | 'preparing'
    | 'uploading'
    | 'retrying'
    | 'offline'
    | 'done'
    | 'failed'
    | 'canceled';

interface QueueItem {
    key: number;
    file: File;
    state: ItemState;
    /** Bytes the server confirmed. */
    confirmed: number;
    /** Bytes sent, the chunk in flight included. */
    sent: number;
    sessionId: string | null;
    controller: AbortController | null;
    retryUntil: number | null;
    error: string | null;
}

const items = ref<QueueItem[]>([]);
let nextKey = 1;

const dragging = ref(false);
let dragDepth = 0;

const input = ref<HTMLInputElement | null>(null);
const foldersSkipped = ref(0);
/** The session is gone for good: the page reloads. */
const sessionExpired = ref(false);
/** A 403: the link was closed, expired or needs its password again. */
const linkClosed = ref(false);

/** Ticks once a second while a retry is pending, for its countdown. */
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | null = null;

const active = computed(() =>
    items.value.filter((item) =>
        ['preparing', 'uploading', 'retrying', 'offline'].includes(item.state),
    ),
);
const busy = computed(
    () =>
        active.value.length > 0 ||
        items.value.some((item) => item.state === 'waiting'),
);
const doneCount = computed(
    () => items.value.filter((item) => item.state === 'done').length,
);
const countable = computed(
    () => items.value.filter((item) => item.state !== 'canceled').length,
);
const finished = computed(
    () =>
        items.value.length > 0 &&
        !busy.value &&
        items.value.every((item) => item.state !== 'failed'),
);
const hasFinishedItems = computed(() =>
    items.value.some((item) =>
        ['done', 'canceled', 'failed'].includes(item.state),
    ),
);

const maxLabel = computed(() =>
    props.max_bytes > 0 ? formatBytes(props.max_bytes) : null,
);

// ── Adding files ────────────────────────────────────────────────────────────
function addFiles(files: Iterable<File>) {
    if (sessionExpired.value) {
        return;
    }

    for (const file of files) {
        const item = reactive<QueueItem>({
            key: nextKey++,
            file,
            state: 'waiting',
            confirmed: 0,
            sent: 0,
            sessionId: null,
            controller: null,
            retryUntil: null,
            error: null,
        });

        if (props.max_bytes > 0 && file.size > props.max_bytes) {
            item.state = 'failed';
            item.error = t('shareUpload.errors.too_large', {
                size: formatBytes(props.max_bytes),
            });
        }

        items.value.push(item);
    }

    pump();
}

function onPick(event: Event) {
    const target = event.target as HTMLInputElement;

    if (target.files) {
        foldersSkipped.value = 0;
        addFiles(Array.from(target.files));
    }

    // The same file can be picked again later.
    target.value = '';
}

function choose() {
    input.value?.click();
}

function onDragEnter(event: DragEvent) {
    if (!hasFiles(event)) {
        return;
    }

    dragDepth++;
    dragging.value = true;
}

function onDragLeave() {
    dragDepth = Math.max(0, dragDepth - 1);

    if (dragDepth === 0) {
        dragging.value = false;
    }
}

function onDragOver(event: DragEvent) {
    if (hasFiles(event) && event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy';
    }
}

function onDrop(event: DragEvent) {
    dragDepth = 0;
    dragging.value = false;

    const transfer = event.dataTransfer;

    if (!transfer) {
        return;
    }

    const files: File[] = [];
    let folders = 0;
    const entries = Array.from(transfer.items ?? []);

    if (entries.length > 0) {
        for (const entry of entries) {
            if (entry.kind !== 'file') {
                continue;
            }

            // A dropped folder arrives as a File that cannot be read.
            const fsEntry =
                typeof entry.webkitGetAsEntry === 'function'
                    ? entry.webkitGetAsEntry()
                    : null;

            if (fsEntry?.isDirectory) {
                folders++;

                continue;
            }

            const file = entry.getAsFile();

            if (file) {
                files.push(file);
            }
        }
    } else {
        files.push(...Array.from(transfer.files));
    }

    foldersSkipped.value = folders;
    addFiles(files);
}

function hasFiles(event: DragEvent): boolean {
    return Array.from(event.dataTransfer?.types ?? []).includes('Files');
}

// ── Sending ─────────────────────────────────────────────────────────────────
function pump() {
    if (sessionExpired.value) {
        return;
    }

    while (active.value.length < PARALLEL) {
        const next = items.value.find((item) => item.state === 'waiting');

        if (!next) {
            break;
        }

        void send(next);
    }

    updateClock();
}

function hooksFor(item: QueueItem): UploadHooks {
    return {
        session(session) {
            item.sessionId = session.id;
            item.state = 'uploading';
        },
        progress(confirmed, sent) {
            item.confirmed = confirmed;
            item.sent = sent;

            if (item.state === 'preparing') {
                item.state = 'uploading';
            }
        },
        retrying(info: RetryInfo) {
            item.state = 'retrying';
            item.retryUntil = info.until;
            updateClock();
        },
        active() {
            item.state = 'uploading';
            item.retryUntil = null;
            updateClock();
        },
        waitOnline(signal) {
            item.state = 'offline';

            return waitForOnline(signal);
        },
        authExpired(_error, signal) {
            // The visitor's session is gone (a 419 that a fresh token did
            // not cure): their uploads belong to it, so start afresh.
            expireSession();

            return new Promise<void>((_resolve, reject) => {
                signal.addEventListener(
                    'abort',
                    () => reject(new UploadError('canceled', null, 'canceled')),
                    { once: true },
                );
            });
        },
        sleep(ms, signal) {
            return new Promise<void>((resolve, reject) => {
                const timer = setTimeout(resolve, ms);
                const onOnline = () => {
                    clearTimeout(timer);
                    window.removeEventListener('online', onOnline);
                    resolve();
                };

                window.addEventListener('online', onOnline);
                signal.addEventListener(
                    'abort',
                    () => {
                        clearTimeout(timer);
                        window.removeEventListener('online', onOnline);
                        reject(new UploadError('canceled', null, 'canceled'));
                    },
                    { once: true },
                );
            });
        },
    };
}

function waitForOnline(signal: AbortSignal): Promise<void> {
    if (navigator.onLine) {
        return Promise.resolve();
    }

    return new Promise<void>((resolve, reject) => {
        const onOnline = () => {
            window.removeEventListener('online', onOnline);
            resolve();
        };

        window.addEventListener('online', onOnline);
        signal.addEventListener(
            'abort',
            () => {
                window.removeEventListener('online', onOnline);
                reject(new UploadError('canceled', null, 'canceled'));
            },
            { once: true },
        );
    });
}

async function send(item: QueueItem) {
    const controller = new AbortController();

    item.controller = controller;
    item.state = 'preparing';
    item.error = null;
    item.confirmed = 0;
    item.sent = 0;
    item.retryUntil = null;

    try {
        await client.uploadOne(
            {
                file: item.file,
                // The server decides where the file goes and never
                // replaces anything: these are ignored on a public link.
                parentId: null,
                relativePath: null,
                onConflict: 'keep_both',
                signal: controller.signal,
            },
            hooksFor(item),
        );

        item.state = 'done';
        item.confirmed = item.file.size;
        item.sent = item.file.size;
        item.sessionId = null;
    } catch (error) {
        if (controller.signal.aborted) {
            // Canceled by the visitor (cancel() already took care of the
            // server side) or by an expired session.
            // (hooks and cancel() change the state while the upload runs)
            if ((item.state as ItemState) !== 'canceled') {
                item.state = sessionExpired.value ? 'failed' : 'canceled';
            }
        } else {
            item.state = 'failed';
            item.error = describe(error);

            if (error instanceof UploadError && error.status === 403) {
                linkClosed.value = true;
            }
        }
    } finally {
        item.controller = null;
        item.retryUntil = null;
        pump();
    }
}

function describe(error: unknown): string {
    if (!(error instanceof UploadError)) {
        // A file that cannot be read any more (moved, deleted, revoked
        // permission) makes slice() or the request fail.
        return t('shareUpload.errors.unreadable');
    }

    if (error.kind === 'network' || error.kind === 'timeout') {
        return t('shareUpload.errors.network');
    }

    switch (error.code) {
        case 'too_large':
        case 'request_too_large': {
            const max = error.body.max;

            return typeof max === 'number' && max > 0
                ? t('shareUpload.errors.too_large', { size: formatBytes(max) })
                : t('shareUpload.errors.too_large_plain');
        }
        case 'daily_limit': {
            const max = error.body.max;

            return t('shareUpload.errors.daily_limit', {
                size: typeof max === 'number' ? formatBytes(max) : '',
            });
        }
        case 'cannot_accept':
        case 'disk_full':
        case 'invalid_name':
        case 'folder_gone':
        case 'forbidden':
        case 'too_many_uploads':
        case 'too_many_requests':
            return t(`shareUpload.errors.${error.code}`);
        default:
            if (error.status === 403) {
                return t('shareUpload.errors.forbidden');
            }

            if (error.status === 404) {
                return t('shareUpload.errors.folder_gone');
            }

            return t('shareUpload.errors.generic');
    }
}

function cancel(item: QueueItem) {
    if (item.state === 'waiting') {
        item.state = 'canceled';
        pump();

        return;
    }

    const sessionId = item.sessionId;

    item.state = 'canceled';
    item.controller?.abort();
    item.sessionId = null;

    // Give the upload up on the server too (its partial bytes go).
    if (sessionId) {
        void client.cancelSession(sessionId);
    }
}

function retry(item: QueueItem) {
    if (props.max_bytes > 0 && item.file.size > props.max_bytes) {
        return;
    }

    item.state = 'waiting';
    item.error = null;
    pump();
}

function remove(item: QueueItem) {
    items.value = items.value.filter((other) => other.key !== item.key);
}

function clearFinished() {
    items.value = items.value.filter(
        (item) => !['done', 'canceled', 'failed'].includes(item.state),
    );
    foldersSkipped.value = 0;
}

function uploadMore() {
    clearFinished();
    choose();
}

function canRetry(item: QueueItem): boolean {
    return (
        (item.state === 'failed' || item.state === 'canceled') &&
        !(props.max_bytes > 0 && item.file.size > props.max_bytes) &&
        !sessionExpired.value
    );
}

// ── Session expiry: the page reloads itself ─────────────────────────────────
let reloadTimer: ReturnType<typeof setTimeout> | null = null;

function expireSession() {
    if (sessionExpired.value) {
        return;
    }

    sessionExpired.value = true;

    for (const item of items.value) {
        if (item.state === 'waiting') {
            item.state = 'canceled';
        }

        item.controller?.abort();
    }

    reloadTimer = setTimeout(reload, 4000);
}

function reload() {
    window.removeEventListener('beforeunload', onBeforeUnload);
    window.location.reload();
}

// ── Progress display ────────────────────────────────────────────────────────
function percent(item: QueueItem): number {
    if (item.state === 'done') {
        return 100;
    }

    const size = item.file.size;

    if (size <= 0) {
        return 0;
    }

    return Math.min(100, Math.floor((item.sent / size) * 100));
}

function statusLabel(item: QueueItem): string {
    switch (item.state) {
        case 'uploading':
            return t('shareUpload.status.uploading', {
                percent: percent(item),
            });
        case 'retrying':
            return t('shareUpload.status.retrying', {
                seconds: Math.max(
                    0,
                    Math.ceil(
                        ((item.retryUntil ?? now.value) - now.value) / 1000,
                    ),
                ),
            });
        default:
            return t(`shareUpload.status.${item.state}`);
    }
}

function updateClock() {
    const needed = items.value.some((item) => item.state === 'retrying');

    if (needed && clock === null) {
        clock = setInterval(() => {
            now.value = Date.now();
        }, 1000);
    } else if (!needed && clock !== null) {
        clearInterval(clock);
        clock = null;
    }
}

// ── Leaving the page ────────────────────────────────────────────────────────
function onBeforeUnload(event: BeforeUnloadEvent) {
    if (!busy.value) {
        return;
    }

    event.preventDefault();
    // Older browsers show their own text but need a value.
    event.returnValue = t('shareUpload.leaveWarning');
}

/** Files dropped next to the drop zone must not open in the tab. */
function preventWindowDrop(event: DragEvent) {
    if (hasFiles(event)) {
        event.preventDefault();
    }
}

onMounted(() => {
    window.addEventListener('beforeunload', onBeforeUnload);
    window.addEventListener('dragover', preventWindowDrop);
    window.addEventListener('drop', preventWindowDrop);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', onBeforeUnload);
    window.removeEventListener('dragover', preventWindowDrop);
    window.removeEventListener('drop', preventWindowDrop);

    for (const item of items.value) {
        item.controller?.abort();
    }

    if (clock !== null) {
        clearInterval(clock);
    }

    if (reloadTimer !== null) {
        clearTimeout(reloadTimer);
    }
});
</script>

<template>
    <Head :title="t('shareUpload.headTitle')" />

    <div
        class="flex min-h-screen flex-col items-center bg-background px-4 py-8 font-sans text-on-background antialiased sm:px-6 sm:py-14"
    >
        <div
            class="w-full max-w-xl rounded-2xl border border-outline-variant bg-surface-container-lowest p-5 shadow-sm sm:p-8"
        >
            <!-- Header -->
            <div class="mb-5 flex items-start gap-3">
                <div
                    class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-secondary-container"
                >
                    <Icon
                        name="drive_folder_upload"
                        fill
                        :size="26"
                        class="text-primary"
                    />
                </div>
                <div class="min-w-0">
                    <h1
                        class="text-[19px] leading-snug font-semibold break-words text-on-surface"
                    >
                        {{ t('shareUpload.title', { folder: folder_name }) }}
                    </h1>
                    <p class="mt-1 text-[13px] text-on-surface-variant">
                        {{ t('shareUpload.intro') }}
                    </p>
                    <p
                        v-if="expires_at || maxLabel"
                        class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[12px] text-on-surface-variant"
                    >
                        <span
                            v-if="expires_at"
                            class="inline-flex items-center gap-1"
                        >
                            <Icon name="schedule" :size="14" />
                            {{
                                t('shareUpload.expiresOn', {
                                    date: formatDateTime(expires_at),
                                })
                            }}
                        </span>
                        <span
                            v-if="maxLabel"
                            class="inline-flex items-center gap-1"
                        >
                            <Icon name="straighten" :size="14" />
                            {{ t('shareUpload.maxSize', { size: maxLabel }) }}
                        </span>
                    </p>
                </div>
            </div>

            <!-- Session expired / link closed -->
            <div
                v-if="sessionExpired"
                class="mb-4 flex items-start gap-2 rounded-xl bg-tertiary-container px-3 py-2.5 text-[13px] text-on-tertiary-container"
                role="alert"
            >
                <Icon name="history" :size="18" class="mt-px shrink-0" />
                <span class="flex-1">{{
                    t('shareUpload.sessionExpired')
                }}</span>
            </div>
            <div
                v-else-if="linkClosed"
                class="mb-4 flex flex-wrap items-center gap-2 rounded-xl bg-error-container px-3 py-2.5 text-[13px] text-error"
                role="alert"
            >
                <Icon name="link_off" :size="18" class="shrink-0" />
                <span class="min-w-0 flex-1">{{
                    t('shareUpload.linkClosed')
                }}</span>
                <button
                    type="button"
                    class="rounded-lg px-2.5 py-1 text-[13px] font-medium underline-offset-2 hover:underline"
                    @click="reload"
                >
                    {{ t('shareUpload.reload') }}
                </button>
            </div>

            <!-- Drop zone -->
            <input
                ref="input"
                type="file"
                multiple
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                data-field="files"
                @change="onPick"
            />
            <button
                type="button"
                class="flex w-full flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed px-4 py-10 text-center transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60"
                :class="
                    dragging
                        ? 'border-primary bg-secondary-container/50'
                        : 'border-outline-variant hover:border-primary hover:bg-surface-container-low'
                "
                :disabled="sessionExpired"
                data-dropzone
                @click="choose"
                @dragenter.prevent="onDragEnter"
                @dragleave.prevent="onDragLeave"
                @dragover.prevent="onDragOver"
                @drop.prevent="onDrop"
            >
                <Icon
                    :name="dragging ? 'file_download' : 'cloud_upload'"
                    :size="40"
                    class="text-primary"
                />
                <span class="text-[15px] font-medium text-on-surface">
                    {{
                        dragging
                            ? t('shareUpload.dropActive')
                            : t('shareUpload.dropTitle')
                    }}
                </span>
                <span
                    v-if="!dragging"
                    class="text-[13px] text-on-surface-variant"
                >
                    {{ t('shareUpload.dropHint') }}
                </span>
            </button>

            <p
                v-if="foldersSkipped > 0"
                class="mt-3 flex gap-1.5 text-[12px] text-on-surface-variant"
                role="status"
            >
                <Icon name="info" :size="15" class="mt-px shrink-0" />
                <span>{{
                    t('shareUpload.foldersSkipped', foldersSkipped)
                }}</span>
            </p>

            <!-- Queue -->
            <template v-if="items.length > 0">
                <div
                    class="mt-5 mb-2 flex flex-wrap items-center gap-2 text-[13px]"
                >
                    <p
                        class="min-w-0 flex-1 font-medium text-on-surface"
                        role="status"
                        aria-live="polite"
                    >
                        {{
                            busy
                                ? t('shareUpload.summary', {
                                      done: doneCount,
                                      total: countable,
                                  })
                                : t('shareUpload.allDone', doneCount)
                        }}
                    </p>
                    <button
                        v-if="hasFinishedItems && !busy"
                        type="button"
                        class="rounded-lg px-2.5 py-1 text-[13px] font-medium text-on-surface-variant hover:bg-surface-container"
                        data-action="clear-finished"
                        @click="clearFinished"
                    >
                        {{ t('shareUpload.clearFinished') }}
                    </button>
                </div>

                <ul class="space-y-2" data-upload-list>
                    <li
                        v-for="item in items"
                        :key="item.key"
                        class="rounded-xl border border-outline-variant px-3 py-2.5"
                        :data-state="item.state"
                    >
                        <div class="flex items-center gap-2">
                            <Icon
                                :name="
                                    item.state === 'done'
                                        ? 'check_circle'
                                        : item.state === 'failed'
                                          ? 'error'
                                          : item.state === 'canceled'
                                            ? 'block'
                                            : 'description'
                                "
                                :fill="
                                    item.state === 'done' ||
                                    item.state === 'failed'
                                "
                                :size="20"
                                class="shrink-0"
                                :class="
                                    item.state === 'done'
                                        ? 'text-primary'
                                        : item.state === 'failed'
                                          ? 'text-error'
                                          : 'text-on-surface-variant'
                                "
                            />
                            <div class="min-w-0 flex-1">
                                <p
                                    class="truncate text-[13px] font-medium text-on-surface"
                                    :title="item.file.name"
                                >
                                    {{ item.file.name }}
                                </p>
                                <p
                                    class="text-[12px]"
                                    :class="
                                        item.state === 'failed'
                                            ? 'text-error'
                                            : 'text-on-surface-variant'
                                    "
                                >
                                    {{ formatBytes(item.file.size) }} ·
                                    {{ statusLabel(item) }}
                                </p>
                            </div>
                            <button
                                v-if="
                                    !['done', 'failed', 'canceled'].includes(
                                        item.state,
                                    )
                                "
                                type="button"
                                class="flex shrink-0 rounded-lg p-1.5 text-on-surface-variant hover:bg-surface-container hover:text-error"
                                :title="t('shareUpload.cancel')"
                                :aria-label="
                                    t('shareUpload.cancelFile', {
                                        name: item.file.name,
                                    })
                                "
                                data-action="cancel-upload"
                                @click="cancel(item)"
                            >
                                <Icon name="close" :size="18" />
                            </button>
                            <template v-else>
                                <button
                                    v-if="canRetry(item)"
                                    type="button"
                                    class="flex shrink-0 rounded-lg p-1.5 text-primary hover:bg-secondary-container"
                                    :title="t('shareUpload.retry')"
                                    :aria-label="
                                        t('shareUpload.retryFile', {
                                            name: item.file.name,
                                        })
                                    "
                                    data-action="retry-upload"
                                    @click="retry(item)"
                                >
                                    <Icon name="refresh" :size="18" />
                                </button>
                                <button
                                    v-if="item.state !== 'done'"
                                    type="button"
                                    class="flex shrink-0 rounded-lg p-1.5 text-on-surface-variant hover:bg-surface-container"
                                    :title="t('shareUpload.remove')"
                                    :aria-label="t('shareUpload.remove')"
                                    data-action="remove-upload"
                                    @click="remove(item)"
                                >
                                    <Icon name="delete" :size="18" />
                                </button>
                            </template>
                        </div>

                        <div
                            v-if="
                                !['done', 'failed', 'canceled'].includes(
                                    item.state,
                                )
                            "
                            class="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-container"
                            role="progressbar"
                            :aria-valuenow="percent(item)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            :aria-label="item.file.name"
                        >
                            <div
                                class="h-full rounded-full bg-primary transition-[width] duration-300"
                                :style="{ width: `${percent(item)}%` }"
                            />
                        </div>
                        <p
                            v-if="item.state === 'failed' && item.error"
                            class="mt-1.5 text-[12px] text-error"
                        >
                            {{ item.error }}
                        </p>
                    </li>
                </ul>

                <!-- All sent -->
                <div
                    v-if="finished && doneCount > 0"
                    class="mt-5 flex flex-col items-center gap-3 rounded-xl bg-secondary-container/40 px-4 py-4 text-center"
                    data-notice="all-done"
                >
                    <p class="text-[13px] text-on-surface">
                        {{ t('shareUpload.allDoneHint') }}
                    </p>
                    <button
                        type="button"
                        class="flex items-center gap-2 rounded-xl bg-primary px-4 py-2 text-[14px] font-medium text-on-primary shadow-sm transition-colors hover:bg-primary-hover"
                        data-action="upload-more"
                        @click="uploadMore"
                    >
                        <Icon name="add" :size="18" />
                        {{ t('shareUpload.uploadMore') }}
                    </button>
                </div>
            </template>
        </div>

        <div
            class="mt-6 flex items-center gap-2 text-[13px] font-medium text-on-surface-variant"
        >
            <img
                src="/favicon.svg"
                alt=""
                width="24"
                height="24"
                class="h-6 w-6 shrink-0"
                aria-hidden="true"
                draggable="false"
            />
            {{ t('share.poweredBy') }}
        </div>
    </div>
</template>
