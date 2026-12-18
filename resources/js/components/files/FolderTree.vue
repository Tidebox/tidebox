<script setup lang="ts">
import { nextTick, onMounted, provide, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import FolderTreeNode from '@/components/files/FolderTreeNode.vue';
import { folderTreeKey } from '@/components/files/treeContext';
import type { TreeNode } from '@/components/files/treeContext';
import { listFolders, transferErrorText } from '@/composables/useFileTransfer';
import type { TreeFolder } from '@/composables/useFileTransfer';

/**
 * Folder picker: the user's folders as a tree below "My Files" or, with
 * `rootFolder`, the folders below one folder someone shared (moves inside
 * a shared folder stay inside it). A level is
 * fetched from GET /files/folders the first time it is opened. One folder
 * can be selected (`v-model:selected`, null = nothing chosen yet).
 */
const props = withDefaults(
    defineProps<{
        /** Folders that cannot be chosen or opened (the ones being moved). */
        disabledIds?: string[];
        /**
         * Folder to label as the current location (null = the root);
         * undefined when there is no single one.
         */
        markedId?: string | null;
        /** Folder ids to open at the start, from the root downwards. */
        expandPath?: string[];
        /** Label next to a disabled folder; default "being moved". */
        disabledLabel?: string;
        /** The top of the tree instead of "My Files". */
        rootFolder?: { id: string; name: string } | null;
    }>(),
    {
        disabledIds: () => [],
        markedId: undefined,
        expandPath: () => [],
        disabledLabel: undefined,
        rootFolder: null,
    },
);

const selected = defineModel<TreeNode | null>('selected', { default: null });

const { t } = useI18n();
const container = ref<HTMLElement>();

function makeNode(folder: TreeFolder): TreeNode {
    return reactive({
        id: folder.id,
        name: folder.name,
        hasChildren: folder.has_children,
        hasShare: folder.has_share,
        children: null,
        expanded: false,
        loading: false,
        failed: false,
    });
}

const root: TreeNode = reactive({
    id: props.rootFolder?.id ?? null,
    name: props.rootFolder?.name ?? t('files.myFiles'),
    hasChildren: true,
    hasShare: false,
    children: null,
    expanded: true,
    loading: false,
    failed: false,
});

function isDisabled(node: TreeNode): boolean {
    return (
        node !== root && node.id !== null && props.disabledIds.includes(node.id)
    );
}

/** Fetches the folders inside a node; keeps what is already open below. */
async function load(node: TreeNode): Promise<boolean> {
    if (node.loading) {
        return false;
    }

    node.loading = true;
    node.failed = false;

    const outcome = await listFolders(node.id);

    node.loading = false;

    if (outcome.status === 'error') {
        node.failed = true;

        // The folder itself is gone (deleted in another tab): say why.
        if (outcome.code !== 'network' && outcome.code !== 'unknown') {
            toast.error(transferErrorText(outcome));
        }

        return false;
    }

    const known = new Map(
        (node.children ?? []).map((child) => [child.id, child]),
    );

    node.children = outcome.folders.map((folder) => {
        const existing = known.get(folder.id);

        if (!existing) {
            return makeNode(folder);
        }

        existing.name = folder.name;
        existing.hasChildren = folder.has_children;
        existing.hasShare = folder.has_share;

        return existing;
    });
    node.hasChildren = node === root || node.children.length > 0;

    return true;
}

async function toggle(node: TreeNode): Promise<void> {
    if (isDisabled(node)) {
        return;
    }

    if (node.expanded) {
        // The root stays open: there is nothing else to look at.
        if (node !== root) {
            node.expanded = false;
        }

        return;
    }

    node.expanded = true;

    if (node.children === null) {
        await load(node);
    }
}

function select(node: TreeNode): void {
    if (!isDisabled(node)) {
        selected.value = node;
    }
}

/**
 * Reloads the folders inside `parent`, opens it and selects the child with
 * the given id (used right after a folder was created there).
 */
async function reveal(parent: TreeNode, childId: string): Promise<void> {
    parent.expanded = true;

    if (!(await load(parent))) {
        return;
    }

    const child = parent.children?.find((node) => node.id === childId);

    if (child) {
        select(child);
    }
}

provide(folderTreeKey, {
    isSelected: (node) =>
        selected.value !== null && selected.value.id === node.id,
    isDisabled,
    isMarked: (node) =>
        props.markedId !== undefined && props.markedId === node.id,
    isRoot: (node) => node === root,
    disabledLabel: () => props.disabledLabel ?? t('transfer.beingMoved'),
    select,
    toggle: (node) => void toggle(node),
    retry: (node) => void load(node),
});

// Up and Down walk the visible rows; Right and Left are handled per row.
function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return;
    }

    const rows = Array.from(
        container.value?.querySelectorAll<HTMLElement>(
            '[data-tree-row]:not([disabled])',
        ) ?? [],
    );
    const index = rows.indexOf(document.activeElement as HTMLElement);

    if (index === -1) {
        return;
    }

    event.preventDefault();
    rows[index + (event.key === 'ArrowDown' ? 1 : -1)]?.focus();
}

onMounted(async () => {
    if (!(await load(root))) {
        return;
    }

    // Open the tree along the folder the user is looking at.
    let level = root;

    for (const id of props.expandPath) {
        const next = level.children?.find((node) => node.id === id);

        if (!next || isDisabled(next)) {
            break;
        }

        next.expanded = true;

        if (!(await load(next))) {
            break;
        }

        level = next;
    }
});

/** The loaded nodes from the root down to `target` (just `target` if unseen). */
function pathOf(target: TreeNode): TreeNode[] {
    const walk = (node: TreeNode, trail: TreeNode[]): TreeNode[] | null => {
        const here = [...trail, node];

        if (node.id === target.id) {
            return here;
        }

        for (const child of node.children ?? []) {
            const found = walk(child, here);

            if (found) {
                return found;
            }
        }

        return null;
    };

    return walk(root, []) ?? [target];
}

/**
 * Opens the tree along `ids` (a folder of the root first, the wanted
 * folder last) and selects the last one. False when a folder on the way
 * is gone, renamed away or cannot be chosen.
 */
async function openPath(ids: string[]): Promise<boolean> {
    if (root.children === null && !(await load(root))) {
        return false;
    }

    let level = root;

    for (const [index, id] of ids.entries()) {
        const next = level.children?.find((node) => node.id === id);

        if (!next || isDisabled(next)) {
            return false;
        }

        if (index < ids.length - 1) {
            next.expanded = true;

            if (next.children === null && !(await load(next))) {
                return false;
            }
        }

        level = next;
    }

    select(level);

    await nextTick();
    container.value
        ?.querySelector('[aria-selected="true"]')
        ?.scrollIntoView({ block: 'nearest' });

    return true;
}

defineExpose({ root, reveal, pathOf, openPath });
</script>

<template>
    <ul
        ref="container"
        role="tree"
        :aria-label="t('transfer.chooseDestination')"
        data-folder-tree
        @keydown="onKeydown"
    >
        <FolderTreeNode :node="root" :depth="0" />
        <li
            v-if="
                root.children !== null && !root.children.length && !root.failed
            "
            class="px-11 py-2 type-body-medium text-on-surface-variant"
            role="none"
        >
            {{ t('transfer.noFolders') }}
        </li>
    </ul>
</template>
