/**
 * Where a menu opened at a point (pointer or control corner) goes so it
 * stays whole inside the window: below and to the right of the point when
 * it fits, flipped above / to the left when it does not, and otherwise
 * pushed back inside with a margin (a menu taller than the window keeps
 * its max-height and scrolls). Also returns the transform origin, so the
 * opening animation grows from the point.
 *
 * The size is the layout size (offsetWidth / offsetHeight), not
 * getBoundingClientRect(): while the menu plays its opening scale the
 * rect is a few per cent smaller than the menu really is, and a menu
 * placed from that measure ran past the bottom of the window.
 */
export interface MenuPlacement {
    x: number;
    y: number;
    origin: string;
}

export function placeMenu(
    pointX: number,
    pointY: number,
    element: HTMLElement,
    margin = 8,
): MenuPlacement {
    const width = element.offsetWidth;
    const height = element.offsetHeight;
    const viewWidth = document.documentElement.clientWidth || window.innerWidth;
    const viewHeight = window.visualViewport?.height ?? window.innerHeight;

    const clamp = (value: number, size: number, view: number) =>
        Math.max(margin, Math.min(value, view - size - margin));

    let x = pointX;

    if (pointX + width + margin > viewWidth && pointX - width >= margin) {
        x = pointX - width;
    }

    let y = pointY;

    if (pointY + height + margin > viewHeight && pointY - height >= margin) {
        y = pointY - height;
    }

    x = clamp(x, width, viewWidth);
    y = clamp(y, height, viewHeight);

    // Grow from the point, wherever the menu ended up around it.
    const originX = Math.max(0, Math.min(width, pointX - x));
    const originY = Math.max(0, Math.min(height, pointY - y));

    return { x, y, origin: `${originX}px ${originY}px` };
}
