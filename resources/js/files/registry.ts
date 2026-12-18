import type { Component } from 'vue';
import type { FileContext } from '@/components/files/context';
import type { FileUi } from '@/composables/useFileUi';
import type { FileItem, FileView, FolderRef } from '@/lib/files';

/**
 * Extension points of the files page. A feature adds a FILE to one of the
 * folders below and never edits the page or its components:
 *
 *   actions/*.ts     default export: FileActionDef | FileActionDef[]
 *                    entries of the context menu, the bulk bar and the
 *                    preview header
 *   overlays/*.vue   modal layers opened with ui.open('<file name>', payload);
 *                    props: { payload }, emits: close, ONE root element
 *   toolbar/*.vue    controls of the toolbar: below TOOLBAR_ORDER.split on
 *                    the left (adding content), from it on the right (how
 *                    the listing is shown)
 *   banners/*.vue    notices above the listing
 *   footers/*.vue    content below the listing
 *   panels/*.vue     side panel opened with ui.togglePanel('<file name>'):
 *                    a column on the right from lg up, a full-screen sheet
 *                    below; emits: close
 *   behaviors/*.ts   default export: (files: FileContext) => void, called
 *                    once in the page setup (lifecycle hooks are allowed):
 *                    for features without markup, e.g. drag and drop
 *
 * Toolbar, banner, footer and panel components may describe themselves in
 * a second, plain script block:
 *
 *   <script lang="ts">
 *   import type { ExtensionMeta } from '@/files/registry';
 *
 *   export const meta: ExtensionMeta = {
 *       order: 300,
 *       views: ['files', 'starred'],
 *   };
 *   </script>
 *
 * That block comes next to the component's own <script setup>. A component
 * that needs no <script setup> (template only) must end the block with
 * `export default {};`: an empty <script setup> is dropped by the compiler
 * and the build then fails with "default is not exported".
 *
 * `order` sorts within the extension point (default 500, ties by file
 * name); `views` limits the listing kinds the file appears in (default:
 * all three); `titleKey` names a panel in its small-screen header. Inside
 * the components, useFileContext() gives the listing and useFileUi() the
 * overlays and panels.
 *
 * Toolbar order: "+ New" (toolbar/NewMenu.vue) is 100, the View menu
 * (toolbar/ViewMenu.vue) 700, the details toggle 900; an order below
 * TOOLBAR_ORDER.split (500) puts an extension on the left, from it on the
 * right.
 */

export type ActionPlacement = 'item' | 'bulk' | 'preview';

/** What an action is applied to. */
export interface ActionTarget {
    /** One item for 'item' and 'preview', the selection for 'bulk'. */
    items: FileItem[];
    /** The first (or only) item. */
    item: FileItem;
    placement: ActionPlacement;
    view: FileView;
    /** The listed folder, null at the root and outside the files view. */
    folder: FolderRef | null;
    ui: FileUi;
    files: FileContext;
}

/** Groups are drawn in this order with a divider between them. */
export const ACTION_GROUPS = [
    'open',
    'organize',
    'share',
    'transfer',
    'info',
    'danger',
] as const;

export type ActionGroup = (typeof ACTION_GROUPS)[number];

export interface FileActionDef {
    /** Unique; also the `data-action` attribute of the rendered control. */
    key: string;
    /** Material Symbols name, fixed or per item. */
    icon: string | ((item: FileItem) => string);
    /** Draw the filled glyph (preview header: an active toggle). */
    iconFill?: boolean | ((item: FileItem) => boolean);
    /**
     * vue-i18n key, fixed or per item. The message may use {n}, the number
     * of targeted items.
     */
    labelKey: string | ((item: FileItem) => string);
    group: ActionGroup;
    /** Position inside the group, ascending. */
    order: number;
    /** Destructive: drawn in the error colour. */
    danger?: boolean;
    placement: ActionPlacement | ActionPlacement[];
    /** Hide the action for this target. Default: always shown. */
    visible?: (target: ActionTarget) => boolean;
    /**
     * Render the entry as a plain link (downloads). Takes precedence over
     * `run` in menus; `run` is still used where a link cannot be drawn.
     */
    href?: (target: ActionTarget) => string;
    run?: (target: ActionTarget) => void | Promise<void>;
}

export interface ExtensionMeta {
    order?: number;
    views?: FileView[];
    /** vue-i18n key of the title shown above a panel on small screens. */
    titleKey?: string;
}

export interface Extension {
    /** File name without extension. */
    name: string;
    component: Component;
    order: number;
    views: FileView[] | null;
    titleKey: string | null;
}

export type FileBehavior = (files: FileContext) => void;

type ComponentModule = { default: Component; meta?: ExtensionMeta };
type ActionModule = { default?: FileActionDef | FileActionDef[] };
type BehaviorModule = { default?: FileBehavior };

const DEFAULT_ORDER = 500;

function nameOf(path: string): string {
    return path.slice(path.lastIndexOf('/') + 1).replace(/\.[^.]+$/, '');
}

function extensions(modules: Record<string, ComponentModule>): Extension[] {
    return Object.entries(modules)
        .map(([path, module]) => ({
            name: nameOf(path),
            component: module.default,
            order: module.meta?.order ?? DEFAULT_ORDER,
            views: module.meta?.views ?? null,
            titleKey: module.meta?.titleKey ?? null,
        }))
        .sort((a, b) => a.order - b.order || a.name.localeCompare(b.name));
}

function forView(list: Extension[], view: FileView): Extension[] {
    return list.filter((item) => !item.views || item.views.includes(view));
}

const actionModules = import.meta.glob<ActionModule>('./actions/*.ts', {
    eager: true,
});
const behaviorModules = import.meta.glob<BehaviorModule>('./behaviors/*.ts', {
    eager: true,
});
const overlayList = extensions(
    import.meta.glob<ComponentModule>('./overlays/*.vue', { eager: true }),
);
const toolbarList = extensions(
    import.meta.glob<ComponentModule>('./toolbar/*.vue', { eager: true }),
);
const bannerList = extensions(
    import.meta.glob<ComponentModule>('./banners/*.vue', { eager: true }),
);
const footerList = extensions(
    import.meta.glob<ComponentModule>('./footers/*.vue', { eager: true }),
);
const panelList = extensions(
    import.meta.glob<ComponentModule>('./panels/*.vue', { eager: true }),
);

function groupIndex(group: string): number {
    const index = (ACTION_GROUPS as readonly string[]).indexOf(group);

    // An unknown group goes right before the destructive one.
    return index === -1 ? ACTION_GROUPS.length - 1.5 : index;
}

/** Every registered action, in menu order. */
export const fileActions: FileActionDef[] = Object.entries(actionModules)
    .sort(([a], [b]) => a.localeCompare(b))
    .flatMap(([, module]) => module.default ?? [])
    .sort(
        (a, b) =>
            groupIndex(a.group) - groupIndex(b.group) ||
            a.order - b.order ||
            a.key.localeCompare(b.key),
    );

export const fileBehaviors: FileBehavior[] = Object.entries(behaviorModules)
    .sort(([a], [b]) => a.localeCompare(b))
    .flatMap(([, module]) => module.default ?? []);

export function overlayComponent(name: string): Component | null {
    return overlayList.find((item) => item.name === name)?.component ?? null;
}

export function panelExtension(
    name: string | null,
    view: FileView,
): Extension | null {
    return forView(panelList, view).find((item) => item.name === name) ?? null;
}

export function toolbarExtensions(view: FileView): Extension[] {
    return forView(toolbarList, view);
}

export function bannerExtensions(view: FileView): Extension[] {
    return forView(bannerList, view);
}

export function footerExtensions(view: FileView): Extension[] {
    return forView(footerList, view);
}

export const TOOLBAR_ORDER = {
    split: 500,
} as const;
