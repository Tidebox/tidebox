import { computed, reactive, ref, shallowRef } from 'vue';
import { toast } from 'vue-sonner';
import { i18n } from '@/i18n';
import { uploadClient, UploadError } from '@/lib/uploadClient';
import type {
    CheckItem,
    ConflictPolicy,
    ExistingItem,
    UploadHooks,
    UploadOutcome,
} from '@/lib/uploadClient';

/**
 * The upload queue of the whole application: one module-level instance,
 * so uploads keep going (and keep their rows in the upload panel) while
 * the user moves between pages.
 *
 *  - enqueue() asks the server which names are taken (POST /uploads/check,
 *    1000 items per request) and, when some are, asks the user once per
 *    batch what to do (UploadConflictDialog).
 *  - 3 files go up at the same time; the chunks of one file go one after
 *    the other (lib/uploadClient.ts).
 *  - Failures are retried with growing pauses from the offset the server
 *    reports; an expired sign-in pauses the whole queue until resume().
 */

export type UploadStatus =
    | 'queued'
    | 'uploading'
    | 'retrying'
    | 'paused'
    | 'done'
    | 'skipped'
    | 'error'
    | 'canceled';

export type ConflictChoice = 'replace' | 'keep_both' | 'skip' | 'cancel';

/** A file to upload, optionally into a folder path under the target. */
export interface UploadEntry {
    file: File;
    /** "a/b": folders under the target folder, created when missing. */
    relativePath?: string | null;
}

export interface UploadItem {
    id: number;
    batchId: number;
    name: string;
    relativePath: string | null;
    parentId: string | null;
    size: number;
    lastModified: number;
    status: UploadStatus;
    /** What a queued item still waits for before it can start. */
    stage: 'check' | 'decision' | null;
    /** How a taken name is handled; null until the batch was checked. */
    policy: ConflictPolicy | null;
    /** Bytes the server has confirmed. */
    confirmed: number;
    /** Bytes sent, including the chunk in flight. */
    sent: number;
    /** Bytes per second over the last seconds. */
    speed: number;
    /** When the next try starts (status 'retrying'). */
    retryAt: number | null;
    attempt: number;
    pauseReason: 'auth' | 'offline' | null;
    errorCode: string | null;
    /** The server's own wording, for codes the client does not know. */
    errorDetail: string | null;
    errorStatus: number | null;
    outcome: UploadOutcome | null;
    /** The name the file was stored under (differs after "keep both"). */
    storedName: string | null;
    fileId: string | null;
    sessionId: string | null;
}

export interface ConflictEntry {
    itemId: number;
    name: string;
    relativePath: string | null;
    reason: 'conflict' | 'type_conflict';
    existing: ExistingItem | null;
    size: number;
    lastModified: number;
}

/** One question of the conflict dialog: a batch with taken names. */
export interface ConflictRequest {
    batchId: number;
    parentId: string | null;
    /** Items of the batch that are still waiting. */
    total: number;
    conflicts: ConflictEntry[];
}

export interface UploadTotals {
    count: number;
    /** Queued, uploading, retrying or paused. */
    active: number;
    uploading: number;
    retrying: number;
    paused: number;
    done: number;
    skipped: number;
    failed: number;
    canceled: number;
    /** Bytes of the items that are or were to be sent. */
    bytes: number;
    sent: number;
    percent: number;
    /** Bytes per second, all files together. */
    speed: number;
    /** Seconds left at the current speed, null when unknown. */
    eta: number | null;
}

/** Files that go up at the same time (browsers allow ~6 connections per origin). */
const PARALLEL = 3;

/** Items per conflict pre-check request. */
const CHECK_BATCH = 1000;

/** Moving window of the speed, in milliseconds. */
const SPEED_WINDOW = 5000;

/** Images above this size get no browser thumbnail (decoding costs memory). */
const THUMB_MAX_SOURCE = 64 * 1024 * 1024;

const THUMB_MAX = 480;

const ACTIVE: UploadStatus[] = ['queued', 'uploading', 'retrying', 'paused'];

/** Codes after which a retry has to ask about the name again. */
const RECHECK_CODES = new Set([
    'conflict',
    'type_conflict',
    'path_conflict',
    'invalid_name',
    'invalid_path',
]);

interface RawState {
    file: File;
    controller: AbortController | null;
    running: boolean;
    transferred: number;
    samples: { t: number; bytes: number }[];
}

// ── State ────────────────────────────────────────────────────────────────────
const items = shallowRef<UploadItem[]>([]);
/** Not reactive: File objects must not be wrapped in proxies. */
const raw = new Map<number, RawState>();
const decisions = shallowRef<ConflictRequest[]>([]);
const decisionResolvers = new Map<number, (choice: ConflictChoice) => void>();
const checkControllers = new Map<number, AbortController>();

const authPaused = ref(false);
const offline = ref(
    typeof navigator !== 'undefined' ? navigator.onLine === false : false,
);
const speed = ref(0);
/** Goes up by one for every file that changed the listing (see UploadPanel). */
const completions = ref(0);

let nextId = 1;
let nextBatch = 1;
let globalTransferred = 0;
let globalSamples: { t: number; bytes: number }[] = [];
let ticker: ReturnType<typeof setInterval> | null = null;

// Waiters released by resume(), the network or the page coming back.
let resumeWaiters: (() => void)[] = [];
let onlineWaiters: (() => void)[] = [];
const sleepers = new Set<() => void>();

function now(): number {
    return Date.now();
}

function isActive(item: UploadItem): boolean {
    return ACTIVE.includes(item.status);
}

function byId(id: number): UploadItem | undefined {
    return items.value.find((item) => item.id === id);
}

function canceledError(): UploadError {
    return new UploadError('canceled', null, 'canceled');
}

// ── Browser events ───────────────────────────────────────────────────────────
function wakeSleepers(): void {
    for (const wake of [...sleepers]) {
        wake();
    }
}

if (typeof window !== 'undefined') {
    window.addEventListener('online', () => {
        offline.value = false;

        const waiters = onlineWaiters;
        onlineWaiters = [];
        waiters.forEach((resolve) => resolve());
        // A retry that waits for a better moment can go now.
        wakeSleepers();
    });

    window.addEventListener('offline', () => {
        offline.value = true;
    });

    // Phones suspend background tabs: back in front, try at once.
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            wakeSleepers();
        }
    });
}

function waitFor(
    register: (resolve: () => void) => void,
    signal: AbortSignal,
): Promise<void> {
    if (signal.aborted) {
        return Promise.reject(canceledError());
    }

    return new Promise<void>((resolve, reject) => {
        const onAbort = () => reject(canceledError());

        signal.addEventListener('abort', onAbort, { once: true });
        register(() => {
            signal.removeEventListener('abort', onAbort);
            resolve();
        });
    });
}

function sleep(ms: number, signal: AbortSignal): Promise<void> {
    if (signal.aborted) {
        return Promise.reject(canceledError());
    }

    return new Promise<void>((resolve, reject) => {
        const done = () => {
            clearTimeout(timer);
            sleepers.delete(done);
            signal.removeEventListener('abort', onAbort);
            resolve();
        };
        const onAbort = () => {
            clearTimeout(timer);
            sleepers.delete(done);
            reject(canceledError());
        };
        const timer = setTimeout(done, ms);

        sleepers.add(done);
        signal.addEventListener('abort', onAbort, { once: true });
    });
}

// ── Speed ────────────────────────────────────────────────────────────────────
function windowSpeed(samples: { t: number; bytes: number }[]): number {
    if (samples.length < 2) {
        return 0;
    }

    const first = samples[0];
    const last = samples[samples.length - 1];
    const seconds = (last.t - first.t) / 1000;

    return seconds > 0 ? Math.max(0, (last.bytes - first.bytes) / seconds) : 0;
}

function sample(
    samples: { t: number; bytes: number }[],
    bytes: number,
    at: number,
) {
    samples.push({ t: at, bytes });

    while (samples.length > 2 && at - samples[0].t > SPEED_WINDOW) {
        samples.shift();
    }
}

function tick(): void {
    const at = now();

    sample(globalSamples, globalTransferred, at);
    speed.value = windowSpeed(globalSamples);

    for (const item of items.value) {
        const state = raw.get(item.id);

        if (!state || !state.running) {
            continue;
        }

        sample(state.samples, state.transferred, at);
        item.speed = windowSpeed(state.samples);
    }

    if (!items.value.some(isActive)) {
        stopTicker();
    }
}

function startTicker(): void {
    if (ticker === null) {
        globalSamples = [{ t: now(), bytes: globalTransferred }];
        ticker = setInterval(tick, 1000);
    }
}

function stopTicker(): void {
    if (ticker !== null) {
        clearInterval(ticker);
        ticker = null;
    }

    speed.value = 0;
    globalSamples = [];
}

// ── Thumbnails ───────────────────────────────────────────────────────────────
// Generated in the browser (canvas → WebP) right before the upload is
// opened, so the server needs no image extension.
async function makeThumb(file: File): Promise<Blob | null> {
    if (
        !file.type.startsWith('image/') ||
        file.type === 'image/svg+xml' ||
        file.size > THUMB_MAX_SOURCE ||
        typeof createImageBitmap !== 'function'
    ) {
        return null;
    }

    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(
            1,
            THUMB_MAX / Math.max(bitmap.width, bitmap.height, 1),
        );
        const canvas = document.createElement('canvas');

        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        canvas
            .getContext('2d')
            ?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();

        return await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/webp', 0.8),
        );
    } catch {
        return null;
    }
}

// ── Hooks shared by the check and the upload of items ───────────────────────
function hooksFor(
    targets: () => UploadItem[],
    activeStatus: UploadStatus,
): UploadHooks {
    const set = (patch: Partial<UploadItem>) => {
        for (const item of targets()) {
            if (isActive(item)) {
                Object.assign(item, patch);
            }
        }
    };

    return {
        waitOnline(signal) {
            offline.value = true;
            set({ status: 'paused', pauseReason: 'offline', retryAt: null });

            return waitFor((resolve) => {
                if (typeof navigator !== 'undefined' && navigator.onLine) {
                    offline.value = false;
                    resolve();

                    return;
                }

                onlineWaiters.push(resolve);
            }, signal);
        },
        authExpired(_error, signal) {
            authPaused.value = true;
            set({ status: 'paused', pauseReason: 'auth', retryAt: null });

            return waitFor((resolve) => {
                if (!authPaused.value) {
                    resolve();

                    return;
                }

                resumeWaiters.push(resolve);
            }, signal);
        },
        sleep,
        retrying(info) {
            set({
                status: 'retrying',
                retryAt: info.until,
                attempt: info.attempt,
                pauseReason: null,
                errorCode: info.error.code,
                errorStatus: info.error.status,
            });
        },
        active() {
            set({
                status: activeStatus,
                retryAt: null,
                pauseReason: null,
                errorCode: null,
                errorStatus: null,
            });
        },
    };
}

// ── Scheduling ───────────────────────────────────────────────────────────────
function runningCount(): number {
    let count = 0;

    for (const state of raw.values()) {
        if (state.running) {
            count++;
        }
    }

    return count;
}

function pump(): void {
    if (authPaused.value) {
        return;
    }

    let free = PARALLEL - runningCount();

    for (const item of items.value) {
        if (free <= 0) {
            break;
        }

        if (
            item.status === 'queued' &&
            item.stage === null &&
            item.policy !== null &&
            !raw.get(item.id)?.running
        ) {
            free--;
            void start(item);
        }
    }
}

async function start(item: UploadItem): Promise<void> {
    const state = raw.get(item.id);

    if (!state || item.policy === null) {
        return;
    }

    const controller = new AbortController();

    state.controller = controller;
    state.running = true;
    state.samples = [];
    Object.assign(item, {
        status: 'uploading' as UploadStatus,
        retryAt: null,
        pauseReason: null,
        errorCode: null,
        errorDetail: null,
        errorStatus: null,
        confirmed: 0,
        sent: 0,
        speed: 0,
    });
    startTicker();

    const hooks: UploadHooks = {
        ...hooksFor(() => [item], 'uploading'),
        session(session) {
            item.sessionId = session.id;
        },
        transferred(bytes) {
            state.transferred += bytes;
            globalTransferred += bytes;
        },
        progress(confirmed, sent) {
            item.confirmed = confirmed;
            item.sent = Math.max(confirmed, sent);
        },
    };

    try {
        const result = await uploadClient.uploadOne(
            {
                file: state.file,
                parentId: item.parentId,
                relativePath: item.relativePath,
                onConflict: item.policy,
                signal: controller.signal,
                makeThumb,
            },
            hooks,
        );

        // Also when a cancel came too late: the file is stored, say so.
        Object.assign(item, {
            status: (result.outcome === 'skipped'
                ? 'skipped'
                : 'done') as UploadStatus,
            outcome: result.outcome,
            storedName: typeof result.name === 'string' ? result.name : null,
            fileId: result.id,
            confirmed: item.size,
            sent: item.size,
            speed: 0,
            retryAt: null,
            pauseReason: null,
            errorCode: null,
            errorDetail: null,
            errorStatus: null,
        });

        if (result.outcome !== 'skipped') {
            completions.value++;
        }
    } catch (error) {
        const failure = error instanceof UploadError ? error : canceledError();

        if (failure.canceled || item.status === 'canceled') {
            item.status = 'canceled';
            item.speed = 0;
            item.retryAt = null;

            if (item.sessionId) {
                const id = item.sessionId;

                item.sessionId = null;
                void uploadClient.cancelSession(id);
            }
        } else {
            Object.assign(item, {
                status: 'error' as UploadStatus,
                errorCode: failure.code,
                errorDetail:
                    typeof failure.body.message === 'string'
                        ? failure.body.message
                        : null,
                errorStatus: failure.status,
                speed: 0,
                retryAt: null,
                pauseReason: null,
            });

            // The session is gone or unusable after these: start afresh next time.
            if (
                failure.status === 404 ||
                failure.status === 410 ||
                RECHECK_CODES.has(failure.code)
            ) {
                item.sessionId = null;
            }
        }
    } finally {
        state.running = false;
        state.controller = null;
        pump();
    }
}

// ── Conflict pre-check ───────────────────────────────────────────────────────
function fail(item: UploadItem, code: string, detail: string | null = null) {
    Object.assign(item, {
        status: 'error' as UploadStatus,
        stage: null,
        errorCode: code,
        errorDetail: detail,
        errorStatus: null,
        retryAt: null,
        pauseReason: null,
    });
}

function askDecision(request: ConflictRequest): Promise<ConflictChoice> {
    return new Promise<ConflictChoice>((resolve) => {
        decisionResolvers.set(request.batchId, resolve);
        decisions.value = [...decisions.value, request];
    });
}

/** Answer the conflict question of a batch (UploadConflictDialog). */
function resolveConflict(batchId: number, choice: ConflictChoice): void {
    const resolve = decisionResolvers.get(batchId);

    decisionResolvers.delete(batchId);
    decisions.value = decisions.value.filter(
        (request) => request.batchId !== batchId,
    );
    resolve?.(choice);
}

/**
 * Check a group of items (one target folder) and decide their conflict
 * policy, asking the user once when names are taken. The whole group waits
 * for the answer, so Cancel really sends nothing.
 */
async function check(batchId: number, group: UploadItem[]): Promise<void> {
    const controller = new AbortController();
    const parentId = group[0]?.parentId ?? null;
    const waiting = () =>
        group.filter((item) => item.status !== 'canceled' && isActive(item));

    checkControllers.set(batchId, controller);

    const conflicts: ConflictEntry[] = [];
    const hooks = hooksFor(waiting, 'queued');

    try {
        for (let from = 0; from < group.length; from += CHECK_BATCH) {
            const slice = group.slice(from, from + CHECK_BATCH);
            const request: CheckItem[] = slice.map((item) => ({
                name: item.name,
                relative_path: item.relativePath,
            }));

            if (!slice.some(isActive)) {
                continue;
            }

            const result = await uploadClient.checkWithRetry(
                parentId,
                request,
                hooks,
                controller.signal,
            );

            for (const invalid of result.invalid) {
                const item = slice[invalid.index];

                if (item && isActive(item)) {
                    fail(
                        item,
                        invalid.path ? 'invalid_path' : 'invalid_name',
                        null,
                    );
                }
            }

            for (const conflict of result.conflicts) {
                const item = slice[conflict.index];

                if (!item || !isActive(item)) {
                    continue;
                }

                if (conflict.reason === 'path_conflict') {
                    fail(item, 'path_conflict');

                    continue;
                }

                conflicts.push({
                    itemId: item.id,
                    name: item.name,
                    relativePath: item.relativePath,
                    reason: conflict.reason,
                    existing: conflict.existing ?? null,
                    size: item.size,
                    lastModified: item.lastModified,
                });
            }
        }
    } catch (error) {
        const failure = error instanceof UploadError ? error : canceledError();

        for (const item of waiting()) {
            if (failure.canceled) {
                item.status = 'canceled';
                item.stage = null;
            } else {
                fail(
                    item,
                    failure.code,
                    typeof failure.body.message === 'string'
                        ? failure.body.message
                        : null,
                );
                item.errorStatus = failure.status;
            }
        }

        return;
    } finally {
        checkControllers.delete(batchId);
    }

    const conflictIds = new Set(conflicts.map((entry) => entry.itemId));
    const live = conflicts.filter((entry) => {
        const item = byId(entry.itemId);

        return item !== undefined && isActive(item);
    });

    if (live.length === 0) {
        for (const item of waiting()) {
            // Sent with replace too: a name taken since the check keeps
            // the previous content as a version instead of failing.
            Object.assign(item, {
                stage: null,
                policy: 'replace' as ConflictPolicy,
                status: 'queued' as UploadStatus,
            });
        }

        pump();

        return;
    }

    for (const item of waiting()) {
        item.stage = 'decision';
        item.status = 'queued';
    }

    const choice = await askDecision({
        batchId,
        parentId,
        total: waiting().length,
        conflicts: live,
    });

    for (const item of waiting()) {
        item.stage = null;

        if (choice === 'cancel') {
            item.status = 'canceled';

            continue;
        }

        if (!conflictIds.has(item.id)) {
            item.policy = 'replace';

            continue;
        }

        const entry = conflicts.find((c) => c.itemId === item.id);

        if (choice === 'skip') {
            Object.assign(item, {
                status: 'skipped' as UploadStatus,
                outcome: 'skipped' as UploadOutcome,
            });

            continue;
        }

        // A folder cannot be replaced by a file: that one is kept beside it.
        item.policy =
            choice === 'replace' && entry?.reason !== 'type_conflict'
                ? 'replace'
                : 'keep_both';
    }

    pump();
}

// ── Public API ───────────────────────────────────────────────────────────────
function normalizePath(path: string | null | undefined): string | null {
    if (!path) {
        return null;
    }

    const clean = path
        .replace(/\\/g, '/')
        .split('/')
        .filter((segment) => segment !== '' && segment !== '.')
        .join('/');

    return clean === '' ? null : clean;
}

function toEntries(
    input: UploadEntry[] | File[] | FileList | null | undefined,
): UploadEntry[] {
    if (!input) {
        return [];
    }

    return Array.from(input as ArrayLike<UploadEntry | File>).map((entry) =>
        entry instanceof File ? { file: entry } : entry,
    );
}

function keyOf(
    parentId: string | null,
    relativePath: string | null,
    file: { name: string; size: number; lastModified: number },
): string {
    return [
        parentId ?? '',
        relativePath ?? '',
        file.name,
        file.size,
        file.lastModified,
    ].join('\u0000');
}

/**
 * Add files to the queue. Returns how many were added (a file that is
 * already waiting or going up to the same place is not added twice).
 */
function enqueue(
    input: UploadEntry[] | File[] | FileList | null | undefined,
    parentId: string | null,
    options: { emptyFolders?: string[] } = {},
): number {
    const entries = toEntries(input);
    const taken = new Set(
        items.value.filter(isActive).map((item) =>
            keyOf(item.parentId, item.relativePath, {
                name: item.name,
                size: item.size,
                lastModified: item.lastModified,
            }),
        ),
    );
    const batchId = nextBatch++;
    const added: UploadItem[] = [];

    for (const { file, relativePath } of entries) {
        const path = normalizePath(relativePath);
        const key = keyOf(parentId, path, file);

        if (taken.has(key)) {
            continue;
        }

        taken.add(key);

        const item = reactive<UploadItem>({
            id: nextId++,
            batchId,
            name: file.name,
            relativePath: path,
            parentId,
            size: file.size,
            lastModified: file.lastModified,
            status: 'queued',
            stage: 'check',
            policy: null,
            confirmed: 0,
            sent: 0,
            speed: 0,
            retryAt: null,
            attempt: 0,
            pauseReason: null,
            errorCode: null,
            errorDetail: null,
            errorStatus: null,
            outcome: null,
            storedName: null,
            fileId: null,
            sessionId: null,
        }) as UploadItem;

        raw.set(item.id, {
            file,
            controller: null,
            running: false,
            transferred: 0,
            samples: [],
        });
        added.push(item);
    }

    const folders = (options.emptyFolders ?? [])
        .map((path) => normalizePath(path))
        .filter((path): path is string => path !== null);

    if (folders.length) {
        void createFolders(parentId, folders);
    }

    if (!added.length) {
        return 0;
    }

    items.value = [...items.value, ...added];
    startTicker();
    void check(batchId, added);

    return added.length;
}

/** Empty folders of a dropped folder: made by path, they carry no file. */
async function createFolders(
    parentId: string | null,
    paths: string[],
): Promise<void> {
    try {
        for (let from = 0; from < paths.length; from += 1000) {
            await uploadClient.ensureFolders(
                parentId,
                paths.slice(from, from + 1000),
            );
        }

        completions.value++;
    } catch {
        toast.error(i18n.global.t('upload.emptyFoldersFailed', paths.length));
    }
}

function cancel(id: number): void {
    const item = byId(id);

    if (!item || !isActive(item)) {
        return;
    }

    const state = raw.get(id);

    item.status = 'canceled';
    item.stage = null;
    item.speed = 0;
    item.retryAt = null;
    item.pauseReason = null;

    if (state?.running && state.controller) {
        // start() deletes the session once the request has stopped.
        state.controller.abort();
    } else if (item.sessionId) {
        const sessionId = item.sessionId;

        item.sessionId = null;
        void uploadClient.cancelSession(sessionId);
    }

    settleDecisions();

    if (!items.value.some(isActive) && authPaused.value) {
        // Nothing left that waits for the sign-in.
        resume();

        return;
    }

    pump();
}

/** Close the conflict questions whose items were all canceled. */
function settleDecisions(): void {
    for (const request of decisions.value) {
        const left = items.value.some(
            (item) => item.batchId === request.batchId && isActive(item),
        );

        if (!left) {
            resolveConflict(request.batchId, 'cancel');
        }
    }

    // Checks still running for nothing.
    for (const [batchId, controller] of checkControllers) {
        const left = items.value.some(
            (item) =>
                item.batchId === batchId &&
                item.stage === 'check' &&
                isActive(item),
        );

        if (!left) {
            controller.abort();
        }
    }
}

function cancelAll(): void {
    for (const item of items.value) {
        if (isActive(item)) {
            cancel(item.id);
        }
    }

    for (const request of [...decisions.value]) {
        resolveConflict(request.batchId, 'cancel');
    }
}

/** Try failed or canceled items again (all failed ones without ids). */
function retry(ids?: number | number[]): void {
    const wanted =
        ids === undefined ? null : new Set(Array.isArray(ids) ? ids : [ids]);
    const recheck: UploadItem[] = [];
    let direct = false;

    for (const item of items.value) {
        const pick = wanted
            ? wanted.has(item.id) &&
              (item.status === 'error' || item.status === 'canceled')
            : item.status === 'error';

        const state = raw.get(item.id);

        // A canceled upload still stopping is retried once it stopped.
        if (!pick || !state || state.running) {
            continue;
        }

        const needsCheck =
            item.policy === null ||
            (item.errorCode !== null && RECHECK_CODES.has(item.errorCode));

        Object.assign(item, {
            status: 'queued' as UploadStatus,
            stage: needsCheck ? ('check' as const) : null,
            policy: needsCheck ? null : item.policy,
            confirmed: 0,
            sent: 0,
            speed: 0,
            retryAt: null,
            attempt: 0,
            pauseReason: null,
            errorCode: null,
            errorDetail: null,
            errorStatus: null,
            outcome: null,
        });

        if (needsCheck) {
            recheck.push(item);
        } else {
            direct = true;
        }
    }

    if (recheck.length) {
        startChecks(recheck);
    }

    if (recheck.length || direct) {
        startTicker();
    }

    if (direct) {
        pump();
    }
}

/** Check retried items: one question per target folder, under fresh batch ids. */
function startChecks(group: UploadItem[]): void {
    const byParent = new Map<string, UploadItem[]>();

    for (const item of group) {
        const key = item.parentId ?? '';
        const list = byParent.get(key) ?? [];

        list.push(item);
        byParent.set(key, list);
    }

    for (const list of byParent.values()) {
        const batchId = nextBatch++;

        for (const item of list) {
            item.batchId = batchId;
        }

        void check(batchId, list);
    }
}

/** Remove the finished rows (and forget their files). */
function clearFinished(): void {
    const kept: UploadItem[] = [];

    for (const item of items.value) {
        if (isActive(item)) {
            kept.push(item);
        } else {
            raw.delete(item.id);
        }
    }

    items.value = kept;
}

/** Continue after the sign-in came back (the queue paused on a 401). */
function resume(): void {
    authPaused.value = false;

    const waiters = resumeWaiters;
    resumeWaiters = [];
    waiters.forEach((resolve) => resolve());
    pump();
}

const totals = computed<UploadTotals>(() => {
    const result: UploadTotals = {
        count: 0,
        active: 0,
        uploading: 0,
        retrying: 0,
        paused: 0,
        done: 0,
        skipped: 0,
        failed: 0,
        canceled: 0,
        bytes: 0,
        sent: 0,
        percent: 0,
        speed: speed.value,
        eta: null,
    };

    for (const item of items.value) {
        result.count++;

        switch (item.status) {
            case 'queued':
                result.active++;
                break;
            case 'uploading':
                result.active++;
                result.uploading++;
                break;
            case 'retrying':
                result.active++;
                result.retrying++;
                break;
            case 'paused':
                result.active++;
                result.paused++;
                break;
            case 'done':
                result.done++;
                break;
            case 'skipped':
                result.skipped++;
                break;
            case 'error':
                result.failed++;
                break;
            case 'canceled':
                result.canceled++;
                break;
        }

        if (item.status === 'skipped' || item.status === 'canceled') {
            continue;
        }

        result.bytes += item.size;
        result.sent +=
            item.status === 'done' ? item.size : Math.min(item.sent, item.size);
    }

    result.percent =
        result.bytes > 0
            ? Math.min(100, Math.floor((result.sent / result.bytes) * 100))
            : result.count > 0 && result.active === 0
              ? 100
              : 0;

    if (result.active > 0 && speed.value > 0) {
        result.eta = Math.max(
            0,
            Math.round((result.bytes - result.sent) / speed.value),
        );
    }

    return result;
});

const pendingConflict = computed<ConflictRequest | null>(
    () => decisions.value[0] ?? null,
);

/** Whether a file is still waiting or going up into that folder. */
function activeIn(parentId: string | null): boolean {
    return items.value.some(
        (item) =>
            isActive(item) &&
            item.parentId === parentId &&
            item.relativePath === null,
    );
}

const api = {
    items,
    totals,
    authPaused,
    offline,
    completions,
    pendingConflict,
    enqueue,
    cancel,
    cancelAll,
    retry,
    clearFinished,
    resume,
    resolveConflict,
    activeIn,
};

export type UploadQueue = typeof api;

/** The application's upload queue (the same one everywhere). */
export function useUpload(): UploadQueue {
    return api;
}
