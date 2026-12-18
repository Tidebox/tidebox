/**
 * An action a page adds to the viewer's menu for the item on screen, such
 * as "Use as album cover" on an album. The viewer renders it like its own
 * actions, with the icon and the label.
 */
export interface ViewerAction {
    /** Stable id, also written to data-viewer-action for tests. */
    id: string;
    /** Material Symbols name. */
    icon: string;
    label: string;
    /** Draw the filled glyph (a state that is on). */
    fill?: boolean;
    disabled?: boolean;
    /** Danger styling (removes something). */
    danger?: boolean;
    run: () => void;
}

/** Natural size of an image, in pixels. */
export interface Size {
    width: number;
    height: number;
}

/** One entry of the viewer's "More" menu. */
export interface ViewerMenuItem {
    id: string;
    icon: string;
    label: string;
    fill?: boolean;
    danger?: boolean;
    disabled?: boolean;
    /** A link instead of a button. */
    href?: string | null;
    download?: boolean;
    external?: boolean;
    run?: () => void;
}
