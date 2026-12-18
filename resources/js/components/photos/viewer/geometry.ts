import type { Size } from './types';

/** Images whose long edge is below this are not enlarged past 1:1. */
const SMALL_EDGE = 1024;

/**
 * The size an image of `natural` pixels is drawn at to fit `stage`
 * (contain). Small images keep their own size instead of being blown up.
 */
export function fitSize(natural: Size | null, stage: Size): Size | null {
    if (!natural || natural.width <= 0 || natural.height <= 0) {
        return null;
    }

    if (stage.width <= 0 || stage.height <= 0) {
        return null;
    }

    let scale = Math.min(
        stage.width / natural.width,
        stage.height / natural.height,
    );

    if (Math.max(natural.width, natural.height) < SMALL_EDGE) {
        scale = Math.min(scale, 1);
    }

    return {
        width: Math.max(1, Math.round(natural.width * scale)),
        height: Math.max(1, Math.round(natural.height * scale)),
    };
}

export interface ZoomState {
    scale: number;
    x: number;
    y: number;
}

export const NO_ZOOM: ZoomState = Object.freeze({ scale: 1, x: 0, y: 0 });

/** Keeps a zoomed image covering the stage: no empty band on a side. */
export function clampZoom(
    zoom: ZoomState,
    fit: Size | null,
    stage: Size,
    maxScale: number,
): ZoomState {
    const scale = Math.min(maxScale, Math.max(1, zoom.scale));

    if (!fit || scale <= 1.001) {
        return { scale: 1, x: 0, y: 0 };
    }

    const maxX = Math.max(0, (fit.width * scale - stage.width) / 2);
    const maxY = Math.max(0, (fit.height * scale - stage.height) / 2);

    return {
        scale,
        x: Math.min(maxX, Math.max(-maxX, zoom.x)),
        y: Math.min(maxY, Math.max(-maxY, zoom.y)),
    };
}

/**
 * Zoom to `scale` keeping the image point under `point` (relative to the
 * stage centre) where it is.
 */
export function zoomAround(
    zoom: ZoomState,
    scale: number,
    point: { x: number; y: number },
): ZoomState {
    const ratio = scale / zoom.scale;

    return {
        scale,
        x: point.x - (point.x - zoom.x) * ratio,
        y: point.y - (point.y - zoom.y) * ratio,
    };
}
