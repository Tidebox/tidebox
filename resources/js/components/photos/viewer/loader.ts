import type { Size } from './types';

/**
 * Loads and decodes images off the main thread (HTMLImageElement.decode),
 * so swapping one in never stalls a frame. Natural sizes of what was
 * already decoded are remembered: a slide that comes back (the viewer
 * moved away and back) is drawn at once from the browser cache.
 */

const decoded = new Map<string, Size>();
const pending = new Map<string, Promise<Size>>();

/** Bounded memory: oldest entries go first. */
const MAX_ENTRIES = 400;

function remember(src: string, size: Size): void {
    decoded.delete(src);
    decoded.set(src, size);

    if (decoded.size > MAX_ENTRIES) {
        const oldest = decoded.keys().next().value;

        if (oldest !== undefined) {
            decoded.delete(oldest);
        }
    }
}

/** Natural size of an image already decoded in this session, if any. */
export function decodedSize(src: string | null | undefined): Size | null {
    return src ? (decoded.get(src) ?? null) : null;
}

export function loadImage(src: string): Promise<Size> {
    const known = decoded.get(src);

    if (known) {
        return Promise.resolve(known);
    }

    const running = pending.get(src);

    if (running) {
        return running;
    }

    const promise = new Promise<Size>((resolve, reject) => {
        const image = new Image();

        image.decoding = 'async';

        const done = () => {
            const size = {
                width: image.naturalWidth,
                height: image.naturalHeight,
            };

            if (size.width > 0 && size.height > 0) {
                remember(src, size);
                resolve(size);
            } else {
                reject(new Error('empty image'));
            }
        };

        image.src = src;

        if (typeof image.decode === 'function') {
            image.decode().then(done, () => {
                // decode() also rejects for images that load fine but are
                // too large to decode up front: fall back to onload.
                if (image.complete) {
                    if (image.naturalWidth > 0) {
                        done();
                    } else {
                        reject(new Error('load failed'));
                    }
                } else {
                    image.onload = done;
                    image.onerror = () => reject(new Error('load failed'));
                }
            });
        } else {
            image.onload = done;
            image.onerror = () => reject(new Error('load failed'));
        }
    }).finally(() => {
        pending.delete(src);
    });

    pending.set(src, promise);

    return promise;
}

/** Warms the cache; errors are ignored (the slide reports them). */
export function preloadImage(src: string | null | undefined): void {
    if (src && !decoded.has(src) && !pending.has(src)) {
        void loadImage(src).catch(() => undefined);
    }
}
