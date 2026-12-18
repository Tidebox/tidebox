import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import type { Ref, ShallowRef } from 'vue';

export interface FileBytesSource {
    /** URL the bytes are fetched from (same origin, session cookie). */
    src: string;
    /** Size when known up front; lets the loader refuse without a request. */
    size?: number | null;
    /** Largest body the loader accepts, in bytes. */
    max: number;
}

export type FileBytesState =
    | 'idle'
    | 'loading'
    | 'ready'
    | 'too-large'
    | 'error';

export interface UseFileBytes {
    state: Ref<FileBytesState>;
    /** The loaded content, only while `state` is 'ready'. */
    bytes: ShallowRef<Uint8Array | null>;
    reload: () => void;
}

/**
 * Loads a file into memory for the viewers that need the whole content
 * (text, and later documents and spreadsheets).
 *
 * - A file known to be larger than `max` is refused up front: no request.
 * - A response that turns out to be larger (unknown size, or the file grew)
 *   is aborted as soon as the limit is passed.
 * - When the source changes or the owner goes away, the running request is
 *   aborted and its result can never land in the new state, so a slow file
 *   cannot overwrite the one opened after it.
 */
export function useFileBytes(
    source: () => FileBytesSource | null | undefined,
): UseFileBytes {
    const state = ref<FileBytesState>('idle');
    const bytes = shallowRef<Uint8Array | null>(null);
    let controller: AbortController | null = null;

    async function load(current: FileBytesSource | null | undefined) {
        controller?.abort();
        controller = null;
        bytes.value = null;

        if (!current) {
            state.value = 'idle';

            return;
        }

        if (typeof current.size === 'number' && current.size > current.max) {
            state.value = 'too-large';

            return;
        }

        const own = new AbortController();

        controller = own;
        state.value = 'loading';

        try {
            const response = await fetch(current.src, {
                signal: own.signal,
                credentials: 'same-origin',
            });

            // A redirect means the session ended and this is the sign-in
            // page, not the file: never show that as the content.
            if (!response.ok || response.redirected) {
                throw new Error(`HTTP ${response.status}`);
            }

            const declared = Number(response.headers.get('Content-Length'));

            if (Number.isFinite(declared) && declared > current.max) {
                own.abort();

                if (controller === own) {
                    state.value = 'too-large';
                }

                return;
            }

            const data = await readCapped(response, current.max, own);

            if (controller !== own) {
                return;
            }

            if (data === null) {
                state.value = 'too-large';

                return;
            }

            bytes.value = data;
            state.value = 'ready';
        } catch {
            // An aborted request belongs to a source that is no longer
            // shown: whoever aborted it owns the state now.
            if (controller === own && !own.signal.aborted) {
                state.value = 'error';
            }
        }
    }

    // Keyed on the values, not on the object identity, so an unrelated
    // re-render of the owner never restarts a download.
    watch(
        () => {
            const current = source();

            return current
                ? `${current.src}\n${current.size ?? ''}\n${current.max}`
                : null;
        },
        () => void load(source()),
        { immediate: true },
    );

    onScopeDispose(() => {
        controller?.abort();
        controller = null;
    });

    return { state, bytes, reload: () => void load(source()) };
}

/** Reads the body, giving up (null) once more than `max` bytes arrived. */
async function readCapped(
    response: Response,
    max: number,
    controller: AbortController,
): Promise<Uint8Array | null> {
    if (!response.body) {
        const buffer = new Uint8Array(await response.arrayBuffer());

        return buffer.byteLength > max ? null : buffer;
    }

    const reader = response.body.getReader();
    const chunks: Uint8Array[] = [];
    let received = 0;

    for (;;) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        received += value.byteLength;

        if (received > max) {
            controller.abort();

            return null;
        }

        chunks.push(value);
    }

    const out = new Uint8Array(received);
    let offset = 0;

    for (const chunk of chunks) {
        out.set(chunk, offset);
        offset += chunk.byteLength;
    }

    return out;
}
