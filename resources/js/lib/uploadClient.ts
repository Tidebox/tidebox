import axios from 'axios';
import type { AxiosProgressEvent, AxiosRequestConfig } from 'axios';
import { CLIENT_HEADER, clientKey } from '@/lib/clientKey';

/**
 * Client of the resumable upload protocol (routes/web/uploads.php, see
 * App\Services\UploadSessionService). No Vue in here: the queue in
 * composables/useUpload.ts drives it through hooks.
 *
 *   POST   {base}/check   which names of a batch are taken
 *   POST   {base}         open an upload (or resume the same one)
 *   PATCH  {base}/{id}    raw bytes at the Upload-Offset header
 *   GET    {base}/{id}    the offset the server really has
 *   DELETE {base}/{id}    give the upload up
 *
 * The server owns the offset: after any failure the upload continues from
 * what the server reports, never from what the browser believes it sent.
 *
 * The same client drives the uploads of an upload-only public link
 * (routes/web/share-upload.php) with baseUrl "/s/{token}/uploads": there a
 * finished upload is answered with only {name, size}, which this client
 * reads as a completion like any answer that is not a running session.
 * Nothing here needs a secure context (no crypto.randomUUID, no
 * crypto.subtle), so it also works on a plain-HTTP origin.
 */

export type ConflictPolicy = 'fail' | 'replace' | 'keep_both' | 'skip';

export type UploadOutcome =
    | 'created'
    | 'replaced'
    | 'renamed'
    | 'unchanged'
    | 'skipped';

export interface CheckItem {
    name: string;
    relative_path?: string | null;
}

export interface ExistingItem {
    id: string;
    type: 'file' | 'folder';
    size_raw: number | null;
    modified_at: string | null;
}

export interface CheckConflict {
    index: number;
    name: string;
    reason: 'conflict' | 'type_conflict' | 'path_conflict';
    path?: string;
    existing?: ExistingItem;
}

export interface CheckInvalid {
    index: number;
    reason: string;
    path?: string;
}

export interface CheckResult {
    conflicts: CheckConflict[];
    invalid: CheckInvalid[];
}

/** What the server answers while an upload is still receiving bytes. */
export interface UploadSessionState {
    id: string;
    complete: false;
    offset: number;
    size: number;
    name: string;
    parent_id: string | null;
    chunk_size: number;
    max_chunk: number;
    expires_at: string;
}

/**
 * What the server answers once the file is stored (FileData + outcome).
 * A public upload link answers only {name, size}; the other fields are
 * then filled in here (outcome "created", no ids).
 */
export interface UploadCompletion {
    complete: true;
    outcome: UploadOutcome;
    /** The stored file (null only if it vanished right after, and always on a public link). */
    id: string | null;
    name?: string;
    size?: number;
    upload_id: string | null;
}

export type UploadAnswer = UploadSessionState | UploadCompletion;

export type UploadErrorKind = 'http' | 'network' | 'timeout' | 'canceled';

/**
 * Every failure of this client, with the machine code the server sent (or
 * one made up here for network trouble), so the UI can translate it.
 */
export class UploadError extends Error {
    constructor(
        public readonly kind: UploadErrorKind,
        public readonly status: number | null,
        public readonly code: string,
        public readonly body: Record<string, unknown> = {},
        public readonly retryAfter: number | null = null,
    ) {
        super(
            typeof body.message === 'string' && body.message !== ''
                ? body.message
                : code,
        );
        this.name = 'UploadError';
    }

    /** Worth another try: the network, the server or a lock, not the request. */
    get retryable(): boolean {
        if (this.kind === 'network' || this.kind === 'timeout') {
            return true;
        }

        if (this.kind !== 'http' || this.status === null) {
            return false;
        }

        return (
            this.status >= 500 ||
            this.status === 408 ||
            this.status === 423 ||
            this.status === 429
        );
    }

    get canceled(): boolean {
        return this.kind === 'canceled';
    }

    /** The offset the server reported with the failure, if any. */
    get serverOffset(): number | null {
        const offset = this.body.offset;

        return typeof offset === 'number' && Number.isFinite(offset)
            ? offset
            : null;
    }
}

export interface UploadClientOptions {
    /** Prefix of the upload endpoints (default "/uploads"). */
    baseUrl?: string;
    /**
     * Any cheap GET of the same session: it hands out a fresh XSRF cookie
     * after a 419 (a signed-in page, or the public link's own page).
     */
    xsrfRefreshUrl?: string;
    /** Endpoint that creates folders by path (used for empty dropped folders). */
    ensureFoldersUrl?: string;
    /** A chunk whose upload makes no progress for this long is given up. */
    stallTimeoutMs?: number;
    /** Time the server may take to answer once a chunk is fully sent. */
    responseTimeoutMs?: number;
    /** Time limit of the small requests (check, init, status, cancel). */
    requestTimeoutMs?: number;
}

/** One file to send. */
export interface UploadTask {
    file: File;
    parentId: string | null;
    /** Folder path under parentId ("a/b"); missing folders are created. */
    relativePath: string | null;
    onConflict: ConflictPolicy;
    /** Aborting it stops the upload (the caller deletes the session). */
    signal: AbortSignal;
    /** Called once, right before the first init. */
    makeThumb?: (file: File) => Promise<Blob | null>;
}

export interface RetryInfo {
    /** 1 for the first retry of a run of failures. */
    attempt: number;
    /** Wait in seconds. */
    delay: number;
    /** Date.now() at which the next try starts. */
    until: number;
    error: UploadError;
}

/**
 * How the caller follows and steers one upload. Every waiting hook must
 * reject (or resolve) when the task's signal is aborted.
 */
export interface UploadHooks {
    /** The server session is known (after init, also after a restart). */
    session?: (session: UploadSessionState) => void;
    /**
     * Bytes the server has confirmed, and bytes sent so far including the
     * chunk in flight.
     */
    progress?: (confirmed: number, sent: number) => void;
    /** Bytes that just went over the wire (for the speed). */
    transferred?: (bytes: number) => void;
    /** A retry is scheduled. */
    retrying?: (info: RetryInfo) => void;
    /** Sending again after a retry, an offline spell or a pause. */
    active?: () => void;
    /** Wait for the browser to be online again. */
    waitOnline: (signal: AbortSignal) => Promise<void>;
    /** The sign-in is gone (401): wait until the user resumes the queue. */
    authExpired: (error: UploadError, signal: AbortSignal) => Promise<void>;
    /** Wait before a retry; may end early (the network came back). */
    sleep: (ms: number, signal: AbortSignal) => Promise<void>;
}

/** Waits before retrying, in seconds (the counter is reset by any chunk that gets in). */
export const RETRY_DELAYS = [1, 2, 4, 8, 16, 30, 30, 30];

/** Smallest chunk the client falls back to when a proxy refuses big bodies. */
const MIN_CHUNK = 256 * 1024;

/** A 409 offset_mismatch loop that never settles is a bug, not a race. */
const MAX_MISMATCHES = 20;

interface ErrorBody {
    code?: unknown;
    message?: unknown;
    offset?: unknown;
    [key: string]: unknown;
}

function isOffline(): boolean {
    return typeof navigator !== 'undefined' && navigator.onLine === false;
}

function canceledError(): UploadError {
    return new UploadError('canceled', null, 'canceled');
}

function retryAfterSeconds(value: unknown): number | null {
    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }

    const seconds = Number(value);

    if (Number.isFinite(seconds) && seconds >= 0) {
        return seconds;
    }

    const date = Date.parse(value);

    return Number.isNaN(date)
        ? null
        : Math.max(0, Math.round((date - Date.now()) / 1000));
}

/** Turn whatever axios threw into an UploadError. */
function normalize(error: unknown, timedOut: boolean): UploadError {
    if (error instanceof UploadError) {
        return error;
    }

    if (timedOut) {
        return new UploadError('timeout', null, 'timeout');
    }

    if (axios.isCancel(error)) {
        return canceledError();
    }

    if (axios.isAxiosError(error) && error.response) {
        const { status, data, headers } = error.response;
        const body: ErrorBody =
            data && typeof data === 'object' ? (data as ErrorBody) : {};
        const code =
            typeof body.code === 'string' && body.code !== ''
                ? body.code
                : statusCode(status);

        return new UploadError(
            'http',
            status,
            code,
            body,
            retryAfterSeconds(
                (headers as Record<string, unknown> | undefined)?.[
                    'retry-after'
                ],
            ),
        );
    }

    return new UploadError('network', null, 'network');
}

/** A code for answers without one (a proxy, the framework). */
function statusCode(status: number): string {
    switch (status) {
        case 401:
            return 'unauthenticated';
        case 403:
            return 'forbidden';
        case 404:
            return 'not_found';
        case 413:
            return 'request_too_large';
        case 419:
            return 'csrf_expired';
        case 422:
            return 'invalid';
        case 429:
            return 'too_many_requests';
        default:
            return status >= 500 ? 'server_error' : `http_${status}`;
    }
}

/** Wait for a promise unless the signal is aborted first. */
function abortable<T>(promise: Promise<T>, signal: AbortSignal): Promise<T> {
    if (signal.aborted) {
        return Promise.reject(canceledError());
    }

    return new Promise<T>((resolve, reject) => {
        const onAbort = () => reject(canceledError());

        signal.addEventListener('abort', onAbort, { once: true });
        promise.then(
            (value) => {
                signal.removeEventListener('abort', onAbort);
                resolve(value);
            },
            (error: unknown) => {
                signal.removeEventListener('abort', onAbort);
                reject(error);
            },
        );
    });
}

export function createUploadClient(options: UploadClientOptions = {}) {
    const base = (options.baseUrl ?? '/uploads').replace(/\/+$/, '');
    const xsrfRefreshUrl = options.xsrfRefreshUrl ?? '/files/folders';
    const ensureFoldersUrl =
        options.ensureFoldersUrl ?? '/files/folders/ensure';
    const stallTimeout = options.stallTimeoutMs ?? 60_000;
    const responseTimeout = options.responseTimeoutMs ?? 300_000;
    const requestTimeout = options.requestTimeoutMs ?? 120_000;

    interface RequestOptions {
        signal?: AbortSignal;
        /** Upload progress of the body; switches on the stall timer. */
        onUpload?: (loaded: number) => void;
        bodySize?: number;
    }

    /**
     * One HTTP request with the time limits of this client: small requests
     * get a plain deadline; a chunk is given up when its upload stalls, and
     * gets a longer deadline once every byte is sent.
     */
    async function request<T>(
        config: AxiosRequestConfig,
        opts: RequestOptions = {},
    ): Promise<{ data: T; status: number }> {
        const outer = opts.signal;

        if (outer?.aborted) {
            throw canceledError();
        }

        const controller = new AbortController();
        let timedOut = false;
        let timer: ReturnType<typeof setTimeout> | null = null;

        const arm = (ms: number) => {
            if (timer !== null) {
                clearTimeout(timer);
            }

            timer = setTimeout(() => {
                timedOut = true;
                controller.abort();
            }, ms);
        };

        const onOuterAbort = () => controller.abort();
        outer?.addEventListener('abort', onOuterAbort, { once: true });

        arm(opts.onUpload ? stallTimeout : requestTimeout);

        try {
            const response = await axios.request<T>({
                ...config,
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    // Which tab uploads (see lib/clientKey.ts).
                    [CLIENT_HEADER]: clientKey(),
                    ...(config.headers ?? {}),
                },
                onUploadProgress: opts.onUpload
                    ? (event: AxiosProgressEvent) => {
                          const loaded = event.loaded ?? 0;

                          opts.onUpload?.(loaded);
                          // Every byte is out: now the server works.
                          arm(
                              opts.bodySize !== undefined &&
                                  loaded >= opts.bodySize
                                  ? responseTimeout
                                  : stallTimeout,
                          );
                      }
                    : undefined,
            });

            return { data: response.data, status: response.status };
        } catch (error) {
            if (outer?.aborted) {
                throw canceledError();
            }

            throw normalize(error, timedOut);
        } finally {
            if (timer !== null) {
                clearTimeout(timer);
            }

            outer?.removeEventListener('abort', onOuterAbort);
        }
    }

    async function checkConflicts(
        parentId: string | null,
        items: CheckItem[],
        signal?: AbortSignal,
    ): Promise<CheckResult> {
        const { data } = await request<Partial<CheckResult>>(
            {
                method: 'post',
                url: `${base}/check`,
                data: { parent_id: parentId, items },
            },
            { signal },
        );

        return {
            conflicts: Array.isArray(data?.conflicts) ? data.conflicts : [],
            invalid: Array.isArray(data?.invalid) ? data.invalid : [],
        };
    }

    async function createSession(
        task: Pick<
            UploadTask,
            'file' | 'parentId' | 'relativePath' | 'onConflict'
        >,
        thumb: Blob | null,
        signal?: AbortSignal,
    ): Promise<UploadAnswer> {
        const { file } = task;
        const form = new FormData();

        form.append('name', file.name);
        form.append('size', String(file.size));

        // The file's own modification time instead of the upload time.
        if (Number.isFinite(file.lastModified) && file.lastModified > 0) {
            form.append('last_modified', String(file.lastModified));
        }

        form.append('on_conflict', task.onConflict);

        if (file.type) {
            form.append('mime', file.type);
        }

        if (task.parentId) {
            form.append('parent_id', task.parentId);
        }

        if (task.relativePath) {
            form.append('relative_path', task.relativePath);
        }

        if (thumb) {
            form.append('thumb', thumb, 'thumb.webp');
        }

        const { data } = await request<unknown>(
            { method: 'post', url: base, data: form },
            { signal },
        );

        return toAnswer(data);
    }

    async function getSession(
        id: string,
        signal?: AbortSignal,
    ): Promise<UploadAnswer> {
        const { data } = await request<unknown>(
            {
                method: 'get',
                url: `${base}/${encodeURIComponent(id)}`,
                // Never a cached offset.
                headers: { 'Cache-Control': 'no-cache' },
            },
            { signal },
        );

        return toAnswer(data);
    }

    async function sendChunk(
        id: string,
        chunk: Blob,
        offset: number,
        onProgress: (loaded: number) => void,
        signal?: AbortSignal,
    ): Promise<UploadAnswer> {
        const { data } = await request<unknown>(
            {
                method: 'patch',
                url: `${base}/${encodeURIComponent(id)}`,
                data: chunk,
                headers: {
                    'Content-Type': 'application/octet-stream',
                    'Upload-Offset': String(offset),
                },
                // The Blob goes out as it is.
                transformRequest: [(body: unknown) => body],
            },
            { signal, onUpload: onProgress, bodySize: chunk.size },
        );

        return toAnswer(data);
    }

    async function deleteSession(
        id: string,
        signal?: AbortSignal,
    ): Promise<void> {
        try {
            await request(
                {
                    method: 'delete',
                    url: `${base}/${encodeURIComponent(id)}`,
                },
                { signal },
            );
        } catch (error) {
            // Already gone is what we wanted.
            if (error instanceof UploadError && error.status === 404) {
                return;
            }

            throw error;
        }
    }

    /**
     * Any GET of the session answers with a fresh XSRF-TOKEN cookie. Sent
     * as an XHR so a public link's page does not count it as a visit.
     */
    async function refreshXsrf(signal?: AbortSignal): Promise<void> {
        await request(
            {
                method: 'get',
                url: xsrfRefreshUrl,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            },
            { signal },
        );
    }

    /** Create folders by path under parentId (all or none). */
    async function ensureFolders(
        parentId: string | null,
        paths: string[],
        signal?: AbortSignal,
    ): Promise<void> {
        await request(
            {
                method: 'post',
                url: ensureFoldersUrl,
                data: { parent_id: parentId, paths },
            },
            { signal },
        );
    }

    /**
     * Shared reaction to a failed request of a running upload. Returns when
     * the request should be tried again, throws when the failure is final.
     */
    interface FailureState {
        failures: number;
        xsrfRefreshed: boolean;
    }

    async function handleFailure(
        error: UploadError,
        state: FailureState,
        hooks: UploadHooks,
        signal: AbortSignal,
    ): Promise<void> {
        if (error.canceled || signal.aborted) {
            throw canceledError();
        }

        // Offline: nothing to count, just wait for the network.
        if (
            (error.kind === 'network' || error.kind === 'timeout') &&
            isOffline()
        ) {
            await hooks.waitOnline(signal);
            hooks.active?.();

            return;
        }

        if (error.status === 401) {
            await hooks.authExpired(error, signal);
            state.xsrfRefreshed = false;
            hooks.active?.();

            return;
        }

        if (error.status === 419) {
            if (!state.xsrfRefreshed) {
                state.xsrfRefreshed = true;

                try {
                    await refreshXsrf(signal);
                } catch (refreshError) {
                    const failure = normalize(refreshError, false);

                    if (failure.canceled) {
                        throw failure;
                    }

                    if (failure.status === 401) {
                        await hooks.authExpired(failure, signal);
                        state.xsrfRefreshed = false;
                        hooks.active?.();

                        return;
                    }

                    if (failure.retryable) {
                        // The network, not the token: wait as for any
                        // failure, then get a token again.
                        state.xsrfRefreshed = false;

                        return handleFailure(failure, state, hooks, signal);
                    }

                    // Anything else: the next try tells.
                }

                return;
            }

            // A fresh token did not help: the sign-in itself is gone.
            await hooks.authExpired(error, signal);
            state.xsrfRefreshed = false;
            hooks.active?.();

            return;
        }

        if (!error.retryable || state.failures >= RETRY_DELAYS.length) {
            throw error;
        }

        let delay = RETRY_DELAYS[state.failures];

        state.failures++;

        // The server asked for a longer pause (429, 503).
        if (error.retryAfter !== null) {
            delay = Math.min(120, Math.max(delay, error.retryAfter));
        }

        hooks.retrying?.({
            attempt: state.failures,
            delay,
            until: Date.now() + delay * 1000,
            error,
        });
        await hooks.sleep(delay * 1000, signal);

        if (isOffline()) {
            await hooks.waitOnline(signal);
        }

        hooks.active?.();
    }

    /** Run a request until it succeeds or fails for good. */
    async function persist<T>(
        run: () => Promise<T>,
        state: FailureState,
        hooks: UploadHooks,
        signal: AbortSignal,
    ): Promise<T> {
        for (;;) {
            if (signal.aborted) {
                throw canceledError();
            }

            if (isOffline()) {
                await hooks.waitOnline(signal);
                hooks.active?.();
            }

            try {
                const result = await run();

                state.xsrfRefreshed = false;

                return result;
            } catch (error) {
                await handleFailure(
                    normalize(error, false),
                    state,
                    hooks,
                    signal,
                );
            }
        }
    }

    /**
     * The conflict pre-check of a batch, with the same patience as an
     * upload (network, expired sign-in, busy server).
     */
    function checkWithRetry(
        parentId: string | null,
        items: CheckItem[],
        hooks: UploadHooks,
        signal: AbortSignal,
    ): Promise<CheckResult> {
        const state: FailureState = { failures: 0, xsrfRefreshed: false };

        return persist(
            () => checkConflicts(parentId, items, signal),
            state,
            hooks,
            signal,
        );
    }

    /** Delete a session, retrying while the server is busy with it. */
    async function cancelSession(id: string): Promise<void> {
        const delays = [1, 2, 4, 8];

        for (let attempt = 0; ; attempt++) {
            try {
                await deleteSession(id);

                return;
            } catch (error) {
                const failure = normalize(error, false);

                if (!failure.retryable || attempt >= delays.length) {
                    // The server sweeps abandoned sessions on its own.
                    return;
                }

                await new Promise((resolve) =>
                    setTimeout(resolve, delays[attempt] * 1000),
                );
            }
        }
    }

    /**
     * Send one file: init, then PATCH slices from the offset the server
     * reports, until the server answers with the stored file.
     */
    async function uploadOne(
        task: UploadTask,
        hooks: UploadHooks,
    ): Promise<UploadCompletion> {
        const { file, signal } = task;
        const state: FailureState = { failures: 0, xsrfRefreshed: false };
        let thumb: Blob | null | undefined;
        let restarted = false;

        for (;;) {
            if (thumb === undefined) {
                thumb = task.makeThumb
                    ? await abortable(
                          task.makeThumb(file).catch(() => null),
                          signal,
                      )
                    : null;
            }

            const opened = await persist(
                () => createSession(task, thumb ?? null, signal),
                state,
                hooks,
                signal,
            );

            if (opened.complete) {
                hooks.progress?.(file.size, file.size);

                return opened;
            }

            hooks.session?.(opened);

            try {
                return await sendFrom(task, opened, state, hooks);
            } catch (error) {
                const failure = normalize(error, false);

                // The server lost or swept the session: start once more.
                if (
                    !restarted &&
                    (failure.code === 'not_found' ||
                        failure.code === 'upload_lost' ||
                        failure.status === 404 ||
                        failure.status === 410)
                ) {
                    restarted = true;
                    hooks.progress?.(0, 0);

                    continue;
                }

                throw failure;
            }
        }
    }

    async function sendFrom(
        task: UploadTask,
        session: UploadSessionState,
        state: FailureState,
        hooks: UploadHooks,
    ): Promise<UploadCompletion> {
        const { file, signal } = task;
        const id = session.id;
        let chunkSize = Math.max(
            1,
            Math.min(
                session.chunk_size || MIN_CHUNK,
                session.max_chunk || Number.MAX_SAFE_INTEGER,
            ),
        );
        let offset = clampOffset(session.offset, file.size);
        let mismatches = 0;

        hooks.progress?.(offset, offset);

        /** Ask the server where it is; returns the completion if it is done. */
        const resync = async (): Promise<UploadCompletion | null> => {
            const answer = await persist(
                () => getSession(id, signal),
                state,
                hooks,
                signal,
            );

            if (answer.complete) {
                hooks.progress?.(file.size, file.size);

                return answer;
            }

            offset = clampOffset(answer.offset, file.size);
            hooks.progress?.(offset, offset);

            return null;
        };

        for (;;) {
            if (signal.aborted) {
                throw canceledError();
            }

            if (offset >= file.size) {
                // Every byte is there but no completion was seen (the last
                // answer got lost): the status request finishes it.
                const done = await resync();

                if (done) {
                    return done;
                }

                if (offset >= file.size) {
                    throw new UploadError('http', 422, 'incomplete');
                }

                continue;
            }

            if (isOffline()) {
                await hooks.waitOnline(signal);
                hooks.active?.();
            }

            const start = offset;
            const end = Math.min(start + chunkSize, file.size);
            // Bytes of this chunk already counted as transferred.
            let reported = 0;

            try {
                const answer = await sendChunk(
                    id,
                    file.slice(start, end),
                    start,
                    (loaded) => {
                        const now = Math.min(end - start, loaded);

                        if (now > reported) {
                            hooks.transferred?.(now - reported);
                            reported = now;
                        }

                        hooks.progress?.(start, start + now);
                    },
                    signal,
                );

                // A chunk got in: the patience starts afresh.
                state.failures = 0;
                state.xsrfRefreshed = false;
                mismatches = 0;

                if (answer.complete) {
                    hooks.progress?.(file.size, file.size);

                    return answer;
                }

                offset = clampOffset(answer.offset, file.size);
                hooks.progress?.(offset, offset);
            } catch (error) {
                const failure = normalize(error, false);

                if (failure.canceled) {
                    throw failure;
                }

                // The server has another offset: continue from there.
                if (
                    failure.status === 409 &&
                    failure.code === 'offset_mismatch' &&
                    failure.serverOffset !== null &&
                    mismatches < MAX_MISMATCHES
                ) {
                    mismatches++;
                    offset = clampOffset(failure.serverOffset, file.size);
                    hooks.progress?.(offset, offset);

                    continue;
                }

                if (failure.status === 404 || failure.status === 410) {
                    throw failure;
                }

                // Chunks too big for the server or a proxy in front of it:
                // smaller ones, as long as that makes sense.
                if (
                    failure.status === 413 &&
                    failure.code !== 'too_large' &&
                    failure.code !== 'length_required' &&
                    chunkSize > MIN_CHUNK
                ) {
                    const allowed = failure.body.max_chunk;

                    chunkSize = Math.max(
                        MIN_CHUNK,
                        typeof allowed === 'number' && allowed > 0
                            ? Math.min(allowed, Math.floor(chunkSize / 2))
                            : Math.floor(chunkSize / 2),
                    );

                    continue;
                }

                hooks.progress?.(offset, offset);
                await handleFailure(failure, state, hooks, signal);

                // Before anything is sent again: where is the server?
                const done = await resync();

                if (done) {
                    return done;
                }
            }
        }
    }

    return {
        checkConflicts,
        checkWithRetry,
        createSession,
        getSession,
        sendChunk,
        deleteSession,
        cancelSession,
        refreshXsrf,
        ensureFolders,
        uploadOne,
    };
}

/**
 * An answer of the server as this client works with it: a running session
 * (complete: false), a finished upload (complete: true), or the reduced
 * {name, size} a public upload link answers a finished upload with.
 * Anything else (an HTML page from a proxy or a captive portal) is an
 * error: it must never be taken for a stored file.
 */
function toAnswer(data: unknown): UploadAnswer {
    const body =
        data && typeof data === 'object' && !Array.isArray(data)
            ? (data as Record<string, unknown>)
            : null;

    if (body === null) {
        throw new UploadError('http', 200, 'invalid_response');
    }

    if (body.complete === false && typeof body.id === 'string') {
        return body as unknown as UploadSessionState;
    }

    const publicCompletion =
        !('complete' in body) &&
        typeof body.name === 'string' &&
        typeof body.size === 'number';

    if (body.complete !== true && !publicCompletion) {
        throw new UploadError('http', 200, 'invalid_response', body);
    }

    return {
        ...body,
        complete: true,
        outcome:
            typeof body.outcome === 'string'
                ? (body.outcome as UploadOutcome)
                : 'created',
        id: typeof body.id === 'string' ? body.id : null,
        upload_id: typeof body.upload_id === 'string' ? body.upload_id : null,
    } as UploadCompletion;
}

function clampOffset(value: unknown, size: number): number {
    const offset = typeof value === 'number' && value > 0 ? value : 0;

    return Math.min(Math.floor(offset), size);
}

export type UploadClient = ReturnType<typeof createUploadClient>;

/** The client of this application (same origin, default endpoints). */
export const uploadClient: UploadClient = createUploadClient();
