/**
 * Motion helpers shared by the pages. The keyframes live in
 * resources/css/app.css; reduced motion is honoured there for CSS and here
 * for the Web Animations API.
 */

/** Items of a listing that appear in a short cascade; later ones appear at once. */
export const ENTER_LIMIT = 24;

export function prefersReducedMotion(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

/** Marks listing items as leaving (they shrink and fade), or clears it. */
export function markLeaving(ids: string[], leaving: boolean): void {
    for (const id of ids) {
        document
            .querySelectorAll(`[data-file-id="${CSS.escape(id)}"]`)
            .forEach((element) =>
                leaving
                    ? element.setAttribute('data-leaving', '')
                    : element.removeAttribute('data-leaving'),
            );
    }
}

/**
 * The page content fades in after a navigation to another page. It grows
 * from 99 % rather than rising: moving it down would stretch the scroll
 * area for a moment and flash a scrollbar.
 */
export function playPageEnter(element: Element | null | undefined): void {
    if (!element || prefersReducedMotion()) {
        return;
    }

    element.animate(
        [
            { opacity: 0, transform: 'scale(0.99)' },
            { opacity: 1, transform: 'none' },
        ],
        { duration: 300, easing: 'cubic-bezier(0.05, 0.7, 0.1, 1)' },
    );
}
