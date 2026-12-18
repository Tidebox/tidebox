import { router } from '@inertiajs/vue3';
import {
    computed,
    inject,
    mergeProps,
    onBeforeUnmount,
    provide,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type {
    ComputedRef,
    InjectionKey,
    ObjectDirective,
    Ref,
    ShallowRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { useFilePrefs } from '@/composables/useFilePrefs';
import type { FileUi } from '@/composables/useFileUi';
import { useSelection } from '@/composables/useSelection';
import type {
    ActionPlacement,
    ActionTarget,
    FileActionDef,
} from '@/files/registry';
import { previewKind } from '@/lib/fileKinds';
import {
    badgeOnTile,
    canDo,
    fileTypeBadge,
    fileTypeBadgeClass,
    fileTypeTintClass,
    folderUrl,
    formatDuration,
} from '@/lib/files';
import type { FileItem, FileView, FolderRef, ViewMode } from '@/lib/files';

/**
 * Shared state of the files page, created once by pages/files/Index.vue
 * and injected by its components and by the extension files under
 * resources/js/files (see registry.ts).
 */

export interface ResolvedAction {
    key: string;
    icon: string;
    iconFill: boolean;
    label: string;
    group: string;
    danger: boolean;
    /** Set when the action is a plain link (render an <a>). */
    href: string | null;
    run: () => void;
}

export interface ContextMenuState {
    x: number;
    y: number;
    items: FileItem[];
    placement: ActionPlacement;
}

/** Where dragged items can be dropped. `id` null is the root folder. */
export interface DropTarget {
    id: string | null;
    kind: 'folder' | 'breadcrumb';
}

/**
 * Attribute and listener sets (as for v-bind) that make items draggable
 * and folders / breadcrumb entries drop targets. Registered by the feature
 * that implements moving by drag and drop.
 */
export interface DragImplementation {
    itemProps: (item: FileItem) => Record<string, unknown>;
    dropTargetProps: (target: DropTarget) => Record<string, unknown>;
}

export interface FileContext {
    view: ComputedRef<FileView>;
    /** True in the folder listing; starred and search are read-only. */
    isFilesView: ComputedRef<boolean>;
    /**
     * True when things can be added to the folder on screen: a folder
     * listing of the user's own, or of a folder shared with "Can edit".
     */
    canWrite: ComputedRef<boolean>;
    folder: ComputedRef<FolderRef | null>;
    query: ComputedRef<string>;
    /** The listing in render order (selection ranges walk this order). */
    items: ComputedRef<FileItem[]>;
    /** The files of the listing, for previous / next in the preview. */
    files: ComputedRef<FileItem[]>;
    viewMode: Ref<ViewMode>;
    uploading: Readonly<Ref<boolean>>;
    ui: FileUi;

    selection: ReturnType<typeof useSelection<FileItem>>;
    selectedItems: ComputedRef<FileItem[]>;
    selectAll: () => void;
    /**
     * Item with the keyboard cursor (arrow keys, see useFileKeyboard); null
     * until the keyboard or a click puts it somewhere.
     */
    cursorId: Ref<string | null>;

    /** Click on an item: selection gesture, toggle, or open. */
    open: (item: FileItem, index: number, event?: MouseEvent) => void;
    /** Opens a folder or previews a file, whatever the selection. */
    openItem: (item: FileItem) => void;
    onCheckboxClick: (item: FileItem, index: number, event: MouseEvent) => void;

    renamingId: Ref<string | null>;
    renameValue: Ref<string>;
    startRename: (item: FileItem) => void;
    commitRename: (source?: 'enter' | 'blur') => void;
    cancelRename: () => void;

    /** The New folder dialog (components/files/FolderDialog.vue). */
    newFolderOpen: Ref<boolean>;
    /** The folder whose colour and icon the same dialog is editing. */
    customizingFolder: ShallowRef<FileItem | null>;
    upload: (files: File[]) => void;

    contextMenu: ShallowRef<ContextMenuState | null>;
    openContext: (event: MouseEvent, item: FileItem) => void;
    closeContext: () => void;

    /** Registered actions that apply to these items in this placement. */
    actions: (
        placement: ActionPlacement,
        items: FileItem[],
    ) => ResolvedAction[];

    itemDragProps: (item: FileItem) => Record<string, unknown>;
    dropTargetProps: (target: DropTarget) => Record<string, unknown>;
    /** Returns a function that removes the implementation again. */
    registerDrag: (implementation: DragImplementation) => () => void;
}

export interface FileContextOptions {
    items: () => FileItem[];
    view: () => FileView;
    folder: () => FolderRef | null;
    query: () => string;
    ui: FileUi;
    actions: FileActionDef[];
    upload: (files: File[]) => void;
    uploading: Readonly<Ref<boolean>>;
}

const contextKey: InjectionKey<FileContext> = Symbol('tidebox-files');

/** A touch held this long selects the item. */
const LONG_PRESS_MS = 450;

/** A finger that moves farther than this is scrolling, not pressing. */
const LONG_PRESS_SLOP_PX = 10;

/** The click / context menu that ends a long press comes within this time. */
const LONG_PRESS_GRACE_MS = 1000;

export function createFileContext(options: FileContextOptions): FileContext {
    const { t } = useI18n();
    const { ui } = options;

    const view = computed(options.view);
    const isFilesView = computed(() => view.value === 'files');
    const folder = computed(options.folder);
    const canWrite = computed(
        () => isFilesView.value && canDo(folder.value ?? {}, 'edit'),
    );
    const query = computed(options.query);
    const items = computed(options.items);
    const files = computed(() =>
        items.value.filter((item) => item.type === 'file'),
    );

    // Grid or list: remembered per device (see useFilePrefs).
    const viewMode = useFilePrefs().view;

    // ── Selection ────────────────────────────────────────────────────────
    const selection = useSelection(items);
    const selectedItems = computed(() =>
        items.value.filter((item) => selection.selected.value.has(item.id)),
    );
    // The keyboard cursor lives in the selection (see useSelection); it is
    // exposed here for the item components and the extension files.
    const cursorId = selection.cursorId;

    function selectAll() {
        selection.selectAll();
    }

    // Another folder, view or search: the cursor starts over. (A reload of
    // the same listing keeps it on its item.)
    watch(
        () => [view.value, folder.value?.id ?? '', query.value].join('|'),
        () => selection.resetCursor(),
    );

    // Ids that left the listing (trashed, moved) leave the selection too.
    watch(items, (list) => {
        const selected = selection.selected.value;

        if (!selected.size) {
            return;
        }

        const present = new Set(list.map((item) => item.id));
        const kept = [...selected].filter((id) => present.has(id));

        if (kept.length !== selected.size) {
            selection.selected.value = new Set(kept);
        }
    });

    // ── Context menu ─────────────────────────────────────────────────────
    const contextMenu = shallowRef<ContextMenuState | null>(null);

    function closeContext() {
        contextMenu.value = null;
    }

    function openContext(event: MouseEvent, item: FileItem) {
        event.preventDefault();

        // On one of several selected items the menu acts on all of them.
        const selected = selection.selected.value;
        const onSelection = selected.size > 1 && selected.has(item.id);

        let x = event.clientX;
        let y = event.clientY;

        // Opened from the keyboard (Enter or Space on the "more" button):
        // there is no pointer position, so the menu opens under the control.
        if (x === 0 && y === 0 && event.currentTarget instanceof HTMLElement) {
            const rect = event.currentTarget.getBoundingClientRect();

            x = rect.left;
            y = rect.bottom;
        }

        contextMenu.value = {
            x,
            y,
            items: onSelection ? selectedItems.value : [item],
            placement: onSelection ? 'bulk' : 'item',
        };
    }

    // ── Rename ───────────────────────────────────────────────────────────
    const renamingId = ref<string | null>(null);
    const renameValue = ref('');
    let renameBusy = false;
    /** Name the server refused last, so leaving the field does not retry it. */
    let refusedName: string | null = null;

    function startRename(item: FileItem) {
        closeContext();
        refusedName = null;
        renamingId.value = item.id;
        renameValue.value = item.name;
    }

    function cancelRename() {
        renamingId.value = null;
    }

    function commitRename(source: 'enter' | 'blur' = 'enter') {
        const id = renamingId.value;

        if (!id || renameBusy) {
            return;
        }

        const name = renameValue.value.trim();
        const item = items.value.find((candidate) => candidate.id === id);

        if (
            !name ||
            !item ||
            name === item.name ||
            (source === 'blur' && name === refusedName)
        ) {
            cancelRename();

            return;
        }

        renameBusy = true;
        router.patch(
            `/files/${id}`,
            { name },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (renamingId.value === id) {
                        renamingId.value = null;
                    }
                },
                onError: (errors) => {
                    refusedName = name;
                    toast.error(errors.name ?? t('common.error'));

                    // After Enter the field still has the focus and can be
                    // corrected. Once the focus is elsewhere it is closed:
                    // an open field nobody is typing in blocks every click
                    // on the listing.
                    const editing =
                        source === 'enter' &&
                        document.activeElement instanceof HTMLElement &&
                        document.activeElement.hasAttribute(
                            'data-rename-input',
                        );

                    if (!editing && renamingId.value === id) {
                        renamingId.value = null;
                    }
                },
                onFinish: () => {
                    renameBusy = false;
                },
            },
        );
    }

    // ── Open ─────────────────────────────────────────────────────────────
    function openItem(item: FileItem) {
        closeContext();

        if (item.type === 'folder') {
            router.visit(folderUrl(item.id));
        } else {
            ui.open('preview', { fileId: item.id });
        }
    }

    function open(item: FileItem, index: number, event?: MouseEvent) {
        if (renamingId.value) {
            return;
        }

        if (event && selection.handleClick(item, index, event)) {
            return;
        }

        // While a selection is active, a click toggles instead of opening.
        if (selection.selected.value.size > 0) {
            selection.toggle(item.id, index);

            return;
        }

        openItem(item);
    }

    function onCheckboxClick(item: FileItem, index: number, event: MouseEvent) {
        selection.placeCursor(item.id);

        if (event.shiftKey) {
            selection.selectRange(index);

            return;
        }

        selection.toggle(item.id, index);
    }

    // ── Drag hooks ───────────────────────────────────────────────────────
    const drag = shallowRef<DragImplementation | null>(null);

    function registerDrag(implementation: DragImplementation) {
        drag.value = implementation;

        return () => {
            if (drag.value === implementation) {
                drag.value = null;
            }
        };
    }

    // ── Actions ──────────────────────────────────────────────────────────
    function placements(def: FileActionDef): ActionPlacement[] {
        return Array.isArray(def.placement) ? def.placement : [def.placement];
    }

    function actions(
        placement: ActionPlacement,
        targets: FileItem[],
    ): ResolvedAction[] {
        if (!targets.length) {
            return [];
        }

        const target: ActionTarget = {
            items: targets,
            item: targets[0],
            placement,
            view: view.value,
            folder: folder.value,
            ui,
            files: context,
        };
        const pick = <T>(value: T | ((item: FileItem) => T)): T =>
            typeof value === 'function'
                ? (value as (item: FileItem) => T)(target.item)
                : value;

        return options.actions
            .filter(
                (def) =>
                    placements(def).includes(placement) &&
                    (def.visible?.(target) ?? true),
            )
            .map((def) => ({
                key: def.key,
                icon: pick(def.icon),
                iconFill: pick(def.iconFill ?? false),
                label: t(pick(def.labelKey), { n: targets.length }),
                group: def.group,
                danger: def.danger ?? false,
                href: def.href?.(target) ?? null,
                run: () => {
                    closeContext();
                    void def.run?.(target);
                },
            }));
    }

    const context: FileContext = {
        view,
        isFilesView,
        canWrite,
        folder,
        query,
        items,
        files,
        viewMode,
        uploading: options.uploading,
        ui,
        selection,
        selectedItems,
        selectAll,
        cursorId,
        open,
        openItem,
        onCheckboxClick,
        renamingId,
        renameValue,
        startRename,
        commitRename,
        cancelRename,
        newFolderOpen: ref(false),
        customizingFolder: shallowRef<FileItem | null>(null),
        upload: options.upload,
        contextMenu,
        openContext,
        closeContext,
        actions,
        itemDragProps: (item) => drag.value?.itemProps(item) ?? {},
        dropTargetProps: (target) => drag.value?.dropTargetProps(target) ?? {},
        registerDrag,
    };

    provide(contextKey, context);

    return context;
}

export function useFileContext(): FileContext {
    const context = inject(contextKey, null);

    if (!context) {
        throw new Error(
            'useFileContext() is only available on the files page.',
        );
    }

    return context;
}

/**
 * What the grid card and the list row have in common: selection, rename
 * and cursor state of one item, its badges and its drag attributes.
 */
export function useFileItem(source: () => FileItem) {
    const files = useFileContext();
    const { t } = useI18n();
    const thumbFailed = ref(false);

    watch(
        () => source().thumb_url,
        () => {
            thumbFailed.value = false;
        },
    );

    /** True for a video: its thumbnail gets the play overlay. */
    const isVideo = computed(() => {
        const item = source();

        if (item.type !== 'file') {
            return false;
        }

        return (
            (item.mime_type ?? '').startsWith('video/') ||
            previewKind(item.name, item.mime_type, item.size_raw) === 'video'
        );
    });

    /** Compact type badge (extension), null for folders. */
    const typeBadge = computed(() => {
        const badge = fileTypeBadge(source());

        return badge === null
            ? null
            : { ...badge, class: fileTypeBadgeClass(badge.family) };
    });

    /**
     * Muted "where is it" line, only for listings that span folders. Items
     * someone shared with the user say whose they are; their path starts
     * at the folder that was shared.
     */
    const location = computed<string | null>(() => {
        const item = source();
        const path = item.parent_path;

        if (files.isFilesView.value) {
            return null;
        }

        if (item.can) {
            const owner = t('sharedWithMe.ownedBy', {
                name: item.owner_name ?? '',
            });

            return path ? `${path} · ${owner}` : owner;
        }

        if (path === undefined) {
            return null;
        }

        return path || t('files.myFiles');
    });

    /**
     * Whether the location line leads somewhere: not for the topmost item
     * of a share, whose folder belongs to someone else.
     */
    const locationLinked = computed(() => {
        const item = source();

        return (
            !item.can || (files.view.value !== 'shared' && !!item.parent_path)
        );
    });

    // Items are draggable and folders are drop targets once a feature
    // registered an implementation; until then both sets are empty.
    const dragProps = computed(() => {
        const item = source();

        return mergeProps(
            files.itemDragProps(item),
            item.type === 'folder'
                ? files.dropTargetProps({ id: item.id, kind: 'folder' })
                : {},
        );
    });

    // ── Long press (touch): selects instead of opening ─────────────────────
    // A finger held still on an item toggles it into the selection, the
    // way gallery apps do; the click and the system context menu that
    // follow the same press are swallowed (see consumeLongPress).
    let pressTimer: number | null = null;
    let pressOrigin: { x: number; y: number } | null = null;
    let pressedAt = 0;

    function cancelPress() {
        if (pressTimer !== null) {
            window.clearTimeout(pressTimer);
            pressTimer = null;
        }

        pressOrigin = null;
    }

    function firePress() {
        cancelPress();
        pressedAt = Date.now();

        const item = source();
        const index = files.items.value.findIndex(
            (candidate) => candidate.id === item.id,
        );

        files.selection.placeCursor(item.id);
        files.selection.toggle(item.id, index);
        navigator.vibrate?.(12);
    }

    onBeforeUnmount(cancelPress);

    const pressProps = {
        onPointerdown(event: PointerEvent) {
            if (event.pointerType !== 'touch' || !event.isPrimary) {
                return;
            }

            cancelPress();
            pressOrigin = { x: event.clientX, y: event.clientY };
            pressTimer = window.setTimeout(firePress, LONG_PRESS_MS);
        },
        onPointermove(event: PointerEvent) {
            if (
                pressOrigin &&
                Math.hypot(
                    event.clientX - pressOrigin.x,
                    event.clientY - pressOrigin.y,
                ) > LONG_PRESS_SLOP_PX
            ) {
                cancelPress();
            }
        },
        onPointerup: cancelPress,
        onPointercancel: cancelPress,
    };

    /**
     * True (once) when the click or context menu event being handled
     * belongs to a long press that already selected the item. A context
     * menu that comes while the finger is still down and before the timer
     * (some phones open it early) is the long press itself.
     */
    function consumeLongPress(event: Event): boolean {
        if (event.type === 'contextmenu' && pressTimer !== null) {
            firePress();
        }

        if (pressedAt !== 0 && Date.now() - pressedAt < LONG_PRESS_GRACE_MS) {
            if (event.type === 'click') {
                pressedAt = 0;
            }

            return true;
        }

        return false;
    }

    function onRenameKeydown(event: KeyboardEvent) {
        // Enter that only confirms an IME composition is not a commit.
        if (event.isComposing) {
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            files.commitRename('enter');
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            files.cancelRename();
        }
    }

    return {
        files,
        selected: computed(() =>
            files.selection.selected.value.has(source().id),
        ),
        /** True while anything is selected: checkboxes stay visible. */
        selecting: computed(() => files.selection.selected.value.size > 0),
        renaming: computed(() => files.renamingId.value === source().id),
        isCursor: computed(
            () =>
                files.selection.cursorShown.value &&
                files.cursorId.value === source().id,
        ),
        shared: computed(() => (source().shares_count ?? 0) > 0),
        /** Own items shared with people of this server. */
        sharedPeople: computed(() => (source().grants_count ?? 0) > 0),
        /** Thumbnail URL, null when there is none or it failed to load. */
        thumb: computed(() =>
            thumbFailed.value ? null : (source().thumb_url ?? null),
        ),
        isVideo,
        typeBadge,
        /** The badge, on tiles that need it (not on photos and videos). */
        tileBadge: computed(() =>
            typeBadge.value && badgeOnTile(typeBadge.value.family)
                ? typeBadge.value
                : null,
        ),
        /** Surface and glyph colours of a tile without a preview. */
        tint: computed(() =>
            fileTypeTintClass(typeBadge.value?.family ?? 'other'),
        ),
        /** Video length as 1:05, '' when unknown. */
        duration: computed(() => formatDuration(source().duration)),
        location,
        locationLinked,
        dragProps,
        pressProps,
        consumeLongPress,
        onThumbError: () => {
            thumbFailed.value = true;
        },
        onRenameKeydown,
        openShare: () => files.ui.open('share', { fileId: source().id }),
        openPeople: () =>
            files.ui.open('share', { fileId: source().id, tab: 'people' }),
    };
}

/**
 * Focuses an inline rename field when it appears and, for a file, selects
 * the base name, so typing replaces the name and keeps the extension.
 * Usage: <input v-model="..." v-rename-focus="item.type" /> (after v-model).
 */
export const vRenameFocus: ObjectDirective<HTMLInputElement, FileItem['type']> =
    {
        mounted(el, binding) {
            const dot =
                binding.value === 'file' ? el.value.lastIndexOf('.') : -1;

            el.focus();
            el.setSelectionRange(0, dot > 0 ? dot : el.value.length);
        },
    };
