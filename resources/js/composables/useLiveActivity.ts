import axios from 'axios';
import { computed, reactive, ref } from 'vue';
import { followAccountAppearance } from '@/composables/useAppearance';
import { clientKey } from '@/lib/clientKey';

/**
 * Live activity of the user's OTHER clients (the phone app, a desktop
 * client, other browser tabs, visitors of upload-only links), polled from
 * GET /activity (App\Services\UploadActivity):
 *
 *  - every 2 s while something is uploading, every 10 s when all is quiet;
 *  - never while the tab is hidden; at once when it comes back or gets
 *    the focus again.
 *
 * Uploads are grouped per client into batches ("Pixel 8: 3 of 12 files");
 * a batch ends when nothing of that client is going up any more and shows
 * its summary for a while. The change log position (seq) comes with every
 * answer: subscribers of onChanges() learn which folders and items changed
 * (shell/liveRefresh.ts reloads the listing on screen).
 *
 * One poller for the whole app: the state lives in this module, start()
 * and stop() count their callers.
 */

export type ActivitySourceKind = 'device' | 'link' | 'browser';

export type ActivitySource = {
    kind: ActivitySourceKind;
    name: string | null;
    platform: string | null;
    same_browser?: boolean;
};

export type ActivityStatus =
    | 'active'
    | 'stalled'
    | 'error'
    | 'completed'
    | 'cancelled'
    | 'failed'
    | 'gone';

type ActivityRow = {
    id: string;
    source: string;
    name: string;
    size: number;
    received: number;
    parent_id: string | null;
    /** The destination's name; null = the root, false = gone or in the trash. */
    folder: string | null | false;
    status: ActivityStatus;
    reason: string | null;
    outcome: string | null;
    file_id: string | null;
    started_at: number;
    updated_at: number;
    ended_at: number | null;
    rate: number;
};

export type ActivityChanges = {
    reset: boolean;
    overflow: boolean;
    /** Folder ids ("root" for the top level) that got, lost or changed an item. */
    folders: string[];
    /** Ids of the items that changed. */
    ids: string[];
};

type ActivityAnswer = {
    now: number;
    cursor: number;
    more: boolean;
    sources: Record<string, ActivitySource>;
    uploads: ActivityRow[];
    ended: ActivityRow[];
    seq: number;
    changes: ActivityChanges | null;
    /** The theme of the account; null when it was never chosen. */
    appearance?: string | null;
};

export type ActivityFile = {
    id: string;
    name: string;
    size: number;
    received: number;
    status: ActivityStatus;
    reason: string | null;
    outcome: string | null;
    parentId: string | null;
    folder: string | null | false;
    fileId: string | null;
    /** Bytes per second, smoothed from poll to poll. */
    rate: number;
    updatedAt: number;
    seenAt: number;
};

export type ActivityBatch = {
    key: string;
    source: ActivitySource;
    files: ActivityFile[];
    startedAt: number;
    /** When the last file of the batch stopped going up; null while it runs. */
    finishedAt: number | null;
    dismissed: boolean;
};

/** Polling intervals, in ms. */
const BUSY_MS = 2_000;
const IDLE_MS = 10_000;
const MORE_MS = 300;
const ERROR_MS = 30_000;

/** A client that starts again within this long continues its batch. */
const REOPEN_MS = 90_000;

/** A finished batch is forgotten after this long (one with errors later). */
const KEEP_MS = 5 * 60_000;
const KEEP_ERRORS_MS = 30 * 60_000;

const OPEN_STATUSES: ActivityStatus[] = ['active', 'stalled'];

export function isOpenStatus(status: ActivityStatus): boolean {
    return OPEN_STATUSES.includes(status);
}

export function isProblem(status: ActivityStatus): boolean {
    return status === 'error' || status === 'failed' || status === 'gone';
}

// ── State ───────────────────────────────────────────────────────────────────

const batches = reactive(new Map<string, ActivityBatch>());
const seq = ref<number | null>(null);
/** Ids of ended sessions already taken in (the cursor overlaps a little). */
const seenEnded = new Set<string>();
/** Server clock minus ours, from the last answer. */
let clockSkew = 0;
let cursor: number | null = null;
let first = true;

type FinishListener = (batch: ActivityBatch) => void;
type ChangeListener = (changes: ActivityChanges) => void;

const finishListeners = new Set<FinishListener>();
const changeListeners = new Set<ChangeListener>();

let users = 0;
let timer: ReturnType<typeof setTimeout> | null = null;
let inFlight = false;
let lastError = false;
let lastMore = false;
let listenersInstalled = false;

// ── Folding an answer into the batches ──────────────────────────────────────

function batchFor(
    key: string,
    source: ActivitySource,
    now: number,
): ActivityBatch {
    let batch = batches.get(key);

    if (
        batch &&
        batch.finishedAt !== null &&
        now - batch.finishedAt > REOPEN_MS
    ) {
        // A new round from the same client: start a fresh batch.
        batches.delete(key);
        batch = undefined;
    }

    if (!batch) {
        batch = {
            key,
            source,
            files: [],
            startedAt: now,
            finishedAt: null,
            dismissed: false,
        };
        batches.set(key, batch);
        // The reactive copy: changes below must go through it.
        batch = batches.get(key)!;
    }

    batch.source = source;

    return batch;
}

function upsert(batch: ActivityBatch, row: ActivityRow, now: number): void {
    const existing = batch.files.find((file) => file.id === row.id);

    if (!existing) {
        batch.files.push({
            id: row.id,
            name: row.name,
            size: row.size,
            received: row.received,
            status: row.status,
            reason: row.reason,
            outcome: row.outcome,
            parentId: row.parent_id,
            folder: row.folder,
            fileId: row.file_id,
            rate: isOpenStatus(row.status) ? row.rate : 0,
            updatedAt: row.updated_at,
            seenAt: now,
        });

        return;
    }

    // Speed from the progress between two answers (updated_at is the
    // server's time of the last chunk), smoothed.
    if (
        row.updated_at > existing.updatedAt &&
        row.received >= existing.received
    ) {
        const instant =
            ((row.received - existing.received) * 1000) /
            (row.updated_at - existing.updatedAt);

        existing.rate =
            existing.rate > 0 ? existing.rate * 0.5 + instant * 0.5 : instant;
    }

    existing.name = row.name;
    existing.size = row.size;
    existing.received = Math.max(existing.received, row.received);
    existing.status = row.status;
    existing.reason = row.reason;
    existing.outcome = row.outcome ?? existing.outcome;
    existing.parentId = row.parent_id;
    existing.folder = row.folder;
    existing.fileId = row.file_id ?? existing.fileId;
    existing.updatedAt = Math.max(existing.updatedAt, row.updated_at);
    existing.seenAt = now;

    if (!isOpenStatus(row.status)) {
        existing.rate = 0;
    }
}

function absorb(answer: ActivityAnswer): void {
    const now = Date.now();
    clockSkew = answer.now - now;

    const openKeys = new Set(answer.uploads.map((row) => row.source));
    const touched = new Set<string>();
    const unknown: ActivitySource = {
        kind: 'browser',
        name: null,
        platform: null,
    };

    for (const row of answer.uploads) {
        const batch = batchFor(
            row.source,
            answer.sources[row.source] ?? unknown,
            now,
        );
        batch.finishedAt = null;
        batch.dismissed = false;
        upsert(batch, row, now);
        touched.add(batch.key);
    }

    for (const row of answer.ended) {
        if (seenEnded.has(row.id)) {
            continue;
        }

        seenEnded.add(row.id);

        // The first answer looks back ten minutes: only what belongs to a
        // client still uploading counts (for "3 of 12"), not old rounds.
        if (first && !openKeys.has(row.source) && !batches.has(row.source)) {
            continue;
        }

        const batch = batchFor(
            row.source,
            answer.sources[row.source] ?? unknown,
            now,
        );
        upsert(batch, row, now);
        touched.add(batch.key);
    }

    // Open uploads that are neither open nor ended any more: given up
    // without a word (expired, or removed while the server was busy).
    if (!answer.more) {
        const open = new Set(answer.uploads.map((row) => row.id));

        for (const batch of batches.values()) {
            for (const file of batch.files) {
                if (
                    (isOpenStatus(file.status) || file.status === 'error') &&
                    !open.has(file.id)
                ) {
                    file.status = 'gone';
                    file.rate = 0;
                    touched.add(batch.key);
                }
            }
        }
    }

    // Batches whose last upload stopped going up have finished.
    for (const batch of batches.values()) {
        const running = batch.files.some((file) => isOpenStatus(file.status));

        if (running || batch.finishedAt !== null || batch.files.length === 0) {
            continue;
        }

        batch.finishedAt = now;

        if (!first) {
            finishListeners.forEach((listener) => listener(batch));
        }
    }

    // Forget old rounds.
    for (const [key, batch] of batches) {
        if (batch.finishedAt === null) {
            continue;
        }

        const keep = batch.files.some((file) => isProblem(file.status))
            ? KEEP_ERRORS_MS
            : KEEP_MS;

        if (now - batch.finishedAt > keep) {
            batches.delete(key);
            batch.files.forEach((file) => seenEnded.delete(file.id));
        }
    }

    if (seenEnded.size > 5000) {
        seenEnded.clear();
    }

    cursor = answer.cursor;
    first = false;

    followAccountAppearance(answer.appearance);

    const previous = seq.value;
    seq.value = answer.seq;

    if (
        previous !== null &&
        answer.changes &&
        (answer.changes.reset ||
            answer.changes.overflow ||
            answer.changes.ids.length > 0)
    ) {
        const changes = answer.changes;
        changeListeners.forEach((listener) => listener(changes));
    }
}

// ── Polling ─────────────────────────────────────────────────────────────────

const busy = computed(() =>
    [...batches.values()].some((batch) =>
        batch.files.some((file) => isOpenStatus(file.status)),
    ),
);

function visible(): boolean {
    return (
        typeof document === 'undefined' ||
        document.visibilityState === 'visible'
    );
}

function schedule(ms: number): void {
    if (timer !== null) {
        clearTimeout(timer);
    }

    timer = users > 0 && visible() ? setTimeout(poll, ms) : null;
}

function nextDelay(): number {
    if (lastError) {
        return ERROR_MS;
    }

    if (lastMore) {
        return MORE_MS;
    }

    return busy.value ? BUSY_MS : IDLE_MS;
}

async function poll(): Promise<void> {
    timer = null;

    if (inFlight || users === 0 || !visible()) {
        return;
    }

    inFlight = true;

    try {
        const params: Record<string, string> = { client: clientKey() };

        if (cursor !== null) {
            params.since = String(cursor);
        }

        if (seq.value !== null) {
            params.seq = String(seq.value);
        }

        const response = await axios.get<ActivityAnswer>('/activity', {
            params,
            headers: { Accept: 'application/json' },
            timeout: 15_000,
        });

        absorb(response.data);
        lastError = false;
        lastMore = response.data.more;
    } catch {
        // Offline, signed out, a deploy: try again later, quietly.
        lastError = true;
        lastMore = false;
    } finally {
        inFlight = false;
        schedule(nextDelay());
    }
}

/** Ask now (the tab came back, or the caller knows something happened). */
export function pollNow(): void {
    if (users > 0 && visible() && !inFlight) {
        lastError = false;
        schedule(0);
    }
}

function onVisibility(): void {
    if (visible()) {
        pollNow();
    } else if (timer !== null) {
        clearTimeout(timer);
        timer = null;
    }
}

function installListeners(): void {
    if (listenersInstalled || typeof document === 'undefined') {
        return;
    }

    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('focus', pollNow);
    window.addEventListener('online', pollNow);
    listenersInstalled = true;
}

function removeListeners(): void {
    if (!listenersInstalled) {
        return;
    }

    document.removeEventListener('visibilitychange', onVisibility);
    window.removeEventListener('focus', pollNow);
    window.removeEventListener('online', pollNow);
    listenersInstalled = false;
}

export function startLiveActivity(): void {
    users++;

    if (users === 1) {
        installListeners();
        pollNow();
    }
}

export function stopLiveActivity(): void {
    users = Math.max(0, users - 1);

    if (users === 0) {
        removeListeners();

        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }
}

/** Called when a batch of another client finishes. Returns the unsubscribe. */
export function onBatchFinished(listener: FinishListener): () => void {
    finishListeners.add(listener);

    return () => finishListeners.delete(listener);
}

/** Called with what changed in the file tree since the previous answer. */
export function onChanges(listener: ChangeListener): () => void {
    changeListeners.add(listener);

    return () => changeListeners.delete(listener);
}

export function dismissBatch(key: string): void {
    const batch = batches.get(key);

    if (!batch) {
        return;
    }

    if (batch.finishedAt !== null) {
        batches.delete(key);
    } else {
        batch.dismissed = true;
    }
}

/** The server's idea of "now" in ms (for "x seconds ago" next to server times). */
export function serverNow(): number {
    return Date.now() + clockSkew;
}

// ── Newly arrived items (highlighted for a moment in the listing) ──────────

const ARRIVED_MS = 4_000;
const arrived = ref(new Set<string>());
let arrivedTimer: ReturnType<typeof setTimeout> | null = null;

export function markArrived(ids: string[]): void {
    if (ids.length === 0) {
        return;
    }

    arrived.value = new Set([...arrived.value, ...ids]);

    if (arrivedTimer !== null) {
        clearTimeout(arrivedTimer);
    }

    arrivedTimer = setTimeout(() => {
        arrived.value = new Set();
        arrivedTimer = null;
    }, ARRIVED_MS);
}

export function isArrived(id: string): boolean {
    return arrived.value.has(id);
}

// ── For the widget ──────────────────────────────────────────────────────────

export type BatchSummary = {
    total: number;
    done: number;
    failed: number;
    open: number;
    bytes: number;
    received: number;
    /** 0..1 over the bytes known so far. */
    progress: number;
    rate: number;
    /** The folder most of the files went to (for the "open" link). */
    folderId: string | null;
    folderName: string | null | false;
    /** All files went to that one folder. */
    oneFolder: boolean;
};

export function summarize(batch: ActivityBatch): BatchSummary {
    let done = 0;
    let failed = 0;
    let open = 0;
    let bytes = 0;
    let received = 0;
    let rate = 0;
    const folders = new Map<
        string,
        { count: number; name: string | null | false; id: string | null }
    >();

    for (const file of batch.files) {
        if (file.status === 'completed') {
            done++;
        } else if (isProblem(file.status)) {
            failed++;
        } else if (file.status !== 'cancelled') {
            open++;
        }

        if (file.status !== 'cancelled') {
            bytes += file.size;
            received += file.status === 'completed' ? file.size : file.received;
        }

        if (file.status === 'active') {
            rate += file.rate;
        }

        if (file.status === 'completed' || isOpenStatus(file.status)) {
            const key = file.parentId ?? 'root';
            const entry = folders.get(key) ?? {
                count: 0,
                name: file.folder,
                id: file.parentId,
            };
            entry.count++;
            folders.set(key, entry);
        }
    }

    let best: {
        count: number;
        name: string | null | false;
        id: string | null;
    } | null = null;

    for (const entry of folders.values()) {
        if (!best || entry.count > best.count) {
            best = entry;
        }
    }

    const total = batch.files.filter(
        (file) => file.status !== 'cancelled',
    ).length;

    return {
        total,
        done,
        failed,
        open,
        bytes,
        received,
        progress: bytes > 0 ? Math.min(1, received / bytes) : open > 0 ? 0 : 1,
        rate,
        folderId: best?.id ?? null,
        folderName: best ? best.name : false,
        oneFolder: folders.size <= 1,
    };
}

export function useLiveActivity() {
    const list = computed(() =>
        [...batches.values()]
            .filter((batch) => !batch.dismissed && batch.files.length > 0)
            .sort((a, b) => {
                // Running first, then the most recent.
                const runA = a.finishedAt === null ? 1 : 0;
                const runB = b.finishedAt === null ? 1 : 0;

                return runB - runA || b.startedAt - a.startedAt;
            }),
    );

    return {
        batches: list,
        busy,
        seq,
        dismiss: dismissBatch,
        pollNow,
    };
}
